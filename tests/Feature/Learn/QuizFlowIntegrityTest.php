<?php

use App\Actions\Learning\RecordAnswer;
use App\Enums\QuestionType;
use App\Exceptions\QuestionNotInAttemptException;
use App\Models\LearningPath;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionResponse;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\User;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * #63: Fragenfolge, Position und Ergebnis eines Durchgangs bestimmt der
 * Server; vom Browser kommt nur die Auswahl.
 */

beforeEach(function () {
    $this->learner = User::factory()->apprentice()->create();
    $this->path = LearningPath::factory()->published()->verified()->assignedToAllGroups()->create();
});

function flowQuiz(LearningPath $path, int $count, bool $shuffle = false): Quiz
{
    $quiz = Quiz::factory()->pathFinal($path)->published()->create([
        'pass_threshold' => 50,
        'shuffle_questions' => $shuffle,
    ]);

    foreach (range(1, $count) as $position) {
        flowQuestion($quiz, $position);
    }

    return $quiz;
}

function flowQuestion(Quiz $quiz, int $position): Question
{
    $question = Question::factory()->create(['type' => QuestionType::Single, 'prompt' => "Frage {$position}?"]);

    QuestionOption::factory()->for($question)->create(['is_correct' => true, 'position' => 1]);
    QuestionOption::factory()->for($question)->create(['is_correct' => false, 'position' => 2]);

    $quiz->questions()->attach($question->id, ['position' => $position]);

    return $question;
}

function flowPage(User $learner, Quiz $quiz): Testable
{
    return Livewire::actingAs($learner)->test('pages::learn.quizzes.show', ['quiz' => $quiz]);
}

/**
 * Die gerade angezeigte Frage richtig beantworten.
 */
function answerCurrent(Testable $page): Testable
{
    $question = $page->instance()->currentQuestion;

    return $page
        ->set('selection', [$question->options->firstWhere('is_correct', true)->id])
        ->call('submitAnswer');
}

test('the browser cannot change the state of a run', function (string $property, mixed $value) {
    $page = flowPage($this->learner, flowQuiz($this->path, 2, shuffle: true))->call('start');

    expect(fn () => $page->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'order' => ['questionOrder', [1]],
    'position' => ['index', 1],
    'started' => ['started', false],
    'result' => ['resultAttemptId', 1],
]);

test('the result view never shows a running attempt or one of another quiz', function (Closure $attempt) {
    $quiz = flowQuiz($this->path, 2);
    $component = flowPage($this->learner, $quiz)->instance();

    $component->resultAttemptId = $attempt($this->learner, $quiz)->id;

    expect($component->resultAttempt)->toBeNull();
})->with([
    'running' => [fn (User $learner, Quiz $quiz) => QuizAttempt::factory()->for($learner)->for($quiz)->create(['completed_at' => null])],
    'other quiz' => [fn (User $learner) => QuizAttempt::factory()->for($learner)->for(Quiz::factory())->create(['completed_at' => now()])],
]);

test('next does nothing while the current question is unanswered', function () {
    $page = flowPage($this->learner, flowQuiz($this->path, 2))->call('start')
        ->call('next')
        ->assertSet('index', 0);

    answerCurrent($page)
        ->call('next')
        ->assertSet('index', 1)
        ->call('next')
        ->assertSet('resultAttemptId', null);

    expect(QuizAttempt::sole()->completed_at)->toBeNull();
});

test('a question added during the run is asked before the result', function () {
    $quiz = flowQuiz($this->path, 1);
    $page = answerCurrent(flowPage($this->learner, $quiz)->call('start'));

    $added = flowQuestion($quiz, 0);

    $page->call('next')->assertSet('resultAttemptId', null);

    expect($page->instance()->currentQuestion->id)->toBe($added->id);

    answerCurrent($page)->call('next')->call('next');

    expect(QuizAttempt::sole())
        ->max_score->toBe(2)
        ->score->toBe(2);
});

test('two tabs of a shuffled quiz end in one complete attempt', function () {
    $quiz = flowQuiz($this->path, 8, shuffle: true);

    $first = flowPage($this->learner, $quiz)->call('start');

    // So lange neu mischen, bis der zweite Tab mit einer anderen Frage beginnt.
    do {
        $second = flowPage($this->learner, $quiz)->call('start');
    } while ($second->get('questionOrder')[0] === $first->get('questionOrder')[0]);

    answerCurrent($first);

    // Die Auswahl im zweiten Tab galt einer Frage aus seiner eigenen Reihenfolge.
    answerCurrent($second)
        ->assertSet('questionOrder', $first->get('questionOrder'))
        ->assertSet('index', 1)
        ->assertSet('selection', []);

    expect(QuestionResponse::count())->toBe(1);

    foreach (range(2, 8) as $number) {
        answerCurrent($second)->call('next');
    }

    expect(QuizAttempt::sole())
        ->completed_at->not->toBeNull()
        ->max_score->toBe(8)
        ->score->toBe(8);
});

test('a tab opened earlier starts with the order of the running attempt', function () {
    $quiz = flowQuiz($this->path, 8, shuffle: true);

    $waiting = flowPage($this->learner, $quiz);
    $running = answerCurrent(flowPage($this->learner, $quiz)->call('start'));

    $waiting->call('start')
        ->assertSet('questionOrder', $running->get('questionOrder'))
        ->assertSet('index', 1);
});

test('an answer to a question outside the attempt is refused', function (bool $shuffle) {
    $quiz = flowQuiz($this->path, 2, shuffle: $shuffle);
    $foreign = Question::factory()->create();

    expect(fn () => app(RecordAnswer::class)->handle($this->learner, $quiz, $foreign, []))
        ->toThrow(QuestionNotInAttemptException::class);

    expect(QuizAttempt::count())->toBe(0);
})->with(['shuffled' => true, 'curated' => false]);

/*
 * #97: Ein laufender Versuch behält seine Regel. Ohne gespeicherte Liste gilt
 * die aktuelle Quizzuordnung, auch wenn inzwischen gemischt wird.
 */

test('a resumed attempt without a list keeps following the quiz after shuffling is switched on', function () {
    $quiz = flowQuiz($this->path, 2);
    answerCurrent(flowPage($this->learner, $quiz)->call('start'));

    $quiz->update(['shuffle_questions' => true]);

    $page = flowPage($this->learner, $quiz)->call('start')->assertSet('questionOrder', []);

    $added = flowQuestion($quiz, 3);

    answerCurrent($page)->call('next')->assertSet('resultAttemptId', null);

    expect($page->instance()->currentQuestion->id)->toBe($added->id);

    answerCurrent($page)->call('next');

    expect(QuizAttempt::sole())
        ->max_score->toBe(3)
        ->score->toBe(3);
});

test('a resumed attempt keeps its list after shuffling is switched off', function () {
    $quiz = flowQuiz($this->path, 3, shuffle: true);
    answerCurrent(flowPage($this->learner, $quiz)->call('start'));

    $quiz->update(['shuffle_questions' => false]);

    flowPage($this->learner, $quiz)->call('start')
        ->assertSet('questionOrder', QuizAttempt::sole()->question_order)
        ->assertSet('index', 1);
});

test('a tab with a shuffled order switches to an attempt without a list', function () {
    $quiz = flowQuiz($this->path, 3, shuffle: true);
    $shuffled = flowPage($this->learner, $quiz)->call('start');

    $quiz->update(['shuffle_questions' => false]);
    answerCurrent(flowPage($this->learner, $quiz)->call('start'));

    answerCurrent($shuffled)
        ->assertSet('questionOrder', [])
        ->assertSet('index', 1);

    expect(QuizAttempt::sole()->responses()->count())->toBe(1);
});
