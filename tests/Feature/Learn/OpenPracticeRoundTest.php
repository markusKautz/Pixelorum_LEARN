<?php

use App\Actions\Learning\BuildPracticeQuiz;
use App\Enums\QuestionType;
use App\Exceptions\OpenPracticeRoundChangedException;
use App\Models\LearningPath;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionResponse;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\Team;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * #67: Eine offene Übungsrunde hält ihre Fragenliste fest. Eine neue Auswahl
 * ersetzt sie deshalb nur nach Rückfrage.
 */

beforeEach(function () {
    $group = Team::factory()->create();
    $this->learner = User::factory()->apprentice($group)->create();
    $this->colleague = User::factory()->apprentice($group)->create();
    $this->first = roundPath();
    $this->second = roundPath();
});

function roundPath(): LearningPath
{
    $path = LearningPath::factory()->published()->verified()->assignedToAllGroups()->create();

    foreach (range(1, 3) as $ignored) {
        $question = Question::factory()->for($path)->create(['type' => QuestionType::Single]);
        QuestionOption::factory()->for($question)->create(['is_correct' => true, 'position' => 1]);
        QuestionOption::factory()->for($question)->create(['is_correct' => false, 'position' => 2]);
    }

    return $path;
}

/**
 * Eine Runde aus diesem Pfad mit einer beantworteten Frage offen lassen.
 */
function leaveRoundOpen(User $learner, LearningPath $path): QuizAttempt
{
    $quiz = app(BuildPracticeQuiz::class)->handle($learner, [$path->id], 3);
    $page = Livewire::actingAs($learner)->test('pages::learn.quizzes.show', ['quiz' => $quiz])->call('start');

    $page->set('selection', [$page->instance()->currentQuestion->options->first()->id])->call('submitAnswer');

    return QuizAttempt::whereNull('completed_at')->where('user_id', $learner->id)->sole();
}

function chooseRound(User $learner, LearningPath $path): Testable
{
    return Livewire::actingAs($learner)
        ->test('pages::learn.practice.create')
        ->set('selectedPathIds', [$path->id]);
}

/**
 * Der Pfad der Frage, mit der die Übungsseite jetzt beginnt.
 */
function roundStartsWithPath(User $learner, Quiz $quiz): ?int
{
    return Livewire::actingAs($learner)
        ->test('pages::learn.quizzes.show', ['quiz' => $quiz])
        ->call('start')
        ->instance()->currentQuestion?->learning_path_id;
}

test('a new selection asks before it replaces an open round', function () {
    $open = leaveRoundOpen($this->learner, $this->first);

    chooseRound($this->learner, $this->second)
        ->assertDontSee('Du hast noch eine offene Übungsrunde')
        ->call('startPractice')
        ->assertNoRedirect()
        ->assertSee('Du hast noch eine offene Übungsrunde')
        ->assertSee('1 von 3')
        ->assertSee(route('learn.quizzes.show', $open->quiz_id));

    expect($open->fresh())->not->toBeNull()
        ->and(roundStartsWithPath($this->learner, $open->quiz))->toBe($this->first->id);
});

test('discarding removes the open round and starts the new selection', function () {
    $open = leaveRoundOpen($this->learner, $this->first);

    chooseRound($this->learner, $this->second)
        ->call('startPractice')
        ->call('startPractice', $open->id)
        ->assertRedirect(route('learn.quizzes.show', $open->quiz_id));

    expect(QuizAttempt::count())->toBe(0)
        ->and(QuestionResponse::count())->toBe(0)
        ->and(roundStartsWithPath($this->learner, $open->quiz))->toBe($this->second->id);
});

test('an open round without remaining questions does not block practising', function () {
    $open = leaveRoundOpen($this->learner, $this->first);
    Question::where('learning_path_id', $this->first->id)->get()->each->delete();

    chooseRound($this->learner, $this->second)
        ->call('startPractice')
        ->assertRedirect(route('learn.quizzes.show', $open->quiz_id));

    expect(roundStartsWithPath($this->learner, $open->quiz))->toBe($this->second->id);
});

test('finished rounds and open rounds of others stay untouched', function () {
    $finished = leaveRoundOpen($this->learner, $this->first);
    $finished->update(['completed_at' => now()]);
    $foreign = leaveRoundOpen($this->colleague, $this->first);

    chooseRound($this->learner, $this->second)
        ->call('startPractice')
        ->assertRedirect(route('learn.quizzes.show', $finished->quiz_id));

    expect($finished->fresh())->not->toBeNull()
        ->and($foreign->fresh())->not->toBeNull()
        ->and($foreign->responses()->count())->toBe(1);
});

test('an open round can be finished after its path was withdrawn', function () {
    $open = leaveRoundOpen($this->learner, $this->first);
    $this->first->teams()->detach();

    expect(roundStartsWithPath($this->learner, $open->quiz))->toBe($this->first->id);
});

test('practising a weak spot asks as well', function () {
    $open = leaveRoundOpen($this->learner, $this->first);

    $weak = $this->second->questions()->first();
    $attempt = QuizAttempt::factory()->for($this->learner)->for(Quiz::factory()->pathFinal($this->second)->published())->create(['completed_at' => now()]);
    QuestionResponse::factory()->create(['quiz_attempt_id' => $attempt->id, 'question_id' => $weak->id, 'is_correct' => false]);

    $page = Livewire::actingAs($this->learner)
        ->test('pages::learn.progress')
        ->call('practiseAgain', $weak->id)
        ->assertNoRedirect()
        ->assertSee("practiseAgain({$weak->id}, {$open->id})");

    expect($open->fresh())->not->toBeNull();

    $page->call('practiseAgain', $weak->id, $open->id)
        ->assertRedirect(route('learn.quizzes.show', $open->quiz_id));

    expect($open->fresh())->toBeNull()
        ->and($open->quiz->questions()->pluck('questions.id'))->toContain($weak->id);
});

/*
 * #98: Die Bestätigung gilt der Runde, die in der Rückfrage stand. Ist in
 * einem anderen Tab inzwischen eine neue offen, bleibt diese erhalten.
 */

/**
 * Im anderen Tab: die Runde abschließen und eine neue mit einer Antwort beginnen.
 *
 * @return array{0: QuizAttempt, 1: array<int, int>} die neue Runde und ihre Fragen
 */
function replaceRoundElsewhere(User $learner, QuizAttempt $round, LearningPath $path): array
{
    $round->update(['completed_at' => now()]);
    $next = leaveRoundOpen($learner, $path);

    return [$next, $next->quiz->questions()->pluck('questions.id')->all()];
}

test('a stale confirmation in the practice planner keeps a newer round', function () {
    $open = leaveRoundOpen($this->learner, $this->first);
    $page = chooseRound($this->learner, $this->second)->call('startPractice');

    [$next, $questions] = replaceRoundElsewhere($this->learner, $open, $this->first);

    $page->call('startPractice', $open->id)
        ->assertNoRedirect()
        ->assertSee("startPractice({$next->id})");

    expect($next->fresh())->not->toBeNull()
        ->and($next->responses()->count())->toBe(1)
        ->and($next->quiz->questions()->pluck('questions.id')->all())->toBe($questions)
        ->and($open->fresh())->not->toBeNull();
});

test('a stale confirmation for a weak spot keeps a newer round', function () {
    $open = leaveRoundOpen($this->learner, $this->first);

    $weak = $this->second->questions()->first();
    $attempt = QuizAttempt::factory()->for($this->learner)->for(Quiz::factory()->pathFinal($this->second)->published())->create(['completed_at' => now()]);
    QuestionResponse::factory()->create(['quiz_attempt_id' => $attempt->id, 'question_id' => $weak->id, 'is_correct' => false]);

    $page = Livewire::actingAs($this->learner)->test('pages::learn.progress')->call('practiseAgain', $weak->id);

    [$next, $questions] = replaceRoundElsewhere($this->learner, $open, $this->first);

    $page->call('practiseAgain', $weak->id, $open->id)
        ->assertNoRedirect()
        ->assertSee("practiseAgain({$weak->id}, {$next->id})");

    expect($next->fresh())->not->toBeNull()
        ->and($next->responses()->count())->toBe(1)
        ->and($next->quiz->questions()->pluck('questions.id')->all())->toBe($questions);
});

test('starting without a confirmation never discards a round', function () {
    $open = leaveRoundOpen($this->learner, $this->first);
    $questions = $open->quiz->questions()->pluck('questions.id')->all();

    expect(fn () => app(BuildPracticeQuiz::class)->handle($this->learner, [$this->second->id], 3))
        ->toThrow(OpenPracticeRoundChangedException::class);

    expect($open->fresh())->not->toBeNull()
        ->and($open->responses()->count())->toBe(1)
        ->and($open->quiz->questions()->pluck('questions.id')->all())->toBe($questions);
});

/*
 * #103: Zwischen neuer Auswahl und erster Antwort gibt es keinen offenen
 * Versuch. Eine Antwort aus einer alten Ansicht darf die verworfene Runde
 * dann nicht wieder anlegen.
 */

test('a late answer from a discarded round does not bring it back', function () {
    $quiz = app(BuildPracticeQuiz::class)->handle($this->learner, [$this->first->id], 3);
    $stale = Livewire::actingAs($this->learner)->test('pages::learn.quizzes.show', ['quiz' => $quiz])->call('start');
    $answer = fn () => $stale->set('selection', [$stale->instance()->currentQuestion->options->firstWhere('is_correct', true)->id])->call('submitAnswer');

    $answer();
    $stale->call('next');

    $open = QuizAttempt::whereNull('completed_at')->sole();
    app(BuildPracticeQuiz::class)->handle($this->learner, [$this->second->id], 3, discardAttemptId: $open->id);

    $answer();

    expect(QuizAttempt::count())->toBe(0)
        ->and(QuestionResponse::count())->toBe(0)
        ->and($stale->instance()->currentQuestion->learning_path_id)->toBe($this->second->id)
        ->and(roundStartsWithPath($this->learner, $quiz))->toBe($this->second->id);
});

test('a running round with its own list can still be resumed', function () {
    $open = leaveRoundOpen($this->learner, $this->first);

    $page = Livewire::actingAs($this->learner)->test('pages::learn.quizzes.show', ['quiz' => $open->quiz])->call('start');
    $page->set('selection', [$page->instance()->currentQuestion->options->first()->id])->call('submitAnswer');

    expect($open->responses()->count())->toBe(2);
});

/*
 * #107: Eine neue Runde mit denselben Fragen ist trotzdem eine andere Runde.
 * Die alte Ansicht speichert nichts mehr hinein.
 */

/**
 * Eine Ansicht der Runde aus diesem Pfad, mit beantworteter erster Frage.
 *
 * @return array{0: Testable, 1: Closure(): Testable} die Ansicht und „richtig antworten“
 */
function staleRoundView(User $learner, LearningPath $path): array
{
    $quiz = app(BuildPracticeQuiz::class)->handle($learner, [$path->id], 3);
    $view = Livewire::actingAs($learner)->test('pages::learn.quizzes.show', ['quiz' => $quiz])->call('start');
    $answer = fn (): Testable => $view->set('selection', [$view->instance()->currentQuestion->options->firstWhere('is_correct', true)->id])->call('submitAnswer');

    $answer();
    $view->call('next');

    return [$view, $answer];
}

test('a late answer does not count for a new round with the same questions', function () {
    [$stale, $answer] = staleRoundView($this->learner, $this->first);
    $open = QuizAttempt::whereNull('completed_at')->sole();

    chooseRound($this->learner, $this->first)
        ->call('startPractice')
        ->call('startPractice', $open->id);

    $answer();

    expect(QuizAttempt::count())->toBe(0)
        ->and(QuestionResponse::count())->toBe(0)
        ->and($stale->get('attemptId'))->toBeNull()
        ->and($stale->get('index'))->toBe(0);
});

test('a late answer adds nothing to a new round that is already answered', function () {
    [$stale, $answer] = staleRoundView($this->learner, $this->first);
    $open = QuizAttempt::whereNull('completed_at')->sole();

    app(BuildPracticeQuiz::class)->handle($this->learner, [$this->first->id], 3, discardAttemptId: $open->id);
    $next = leaveRoundOpen($this->learner, $this->first);

    $answer();

    expect(QuizAttempt::sole()->id)->toBe($next->id)
        ->and($next->responses()->count())->toBe(1)
        ->and($stale->get('attemptId'))->toBe($next->id)
        ->and($stale->get('questionOrder'))->toBe($next->question_order);
});
