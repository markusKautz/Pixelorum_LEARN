<?php

use App\Actions\Learning\BuildPracticeQuiz;
use App\Enums\QuestionType;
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
        ->call('startPractice', true)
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
        ->assertSee("practiseAgain({$weak->id}, true)");

    expect($open->fresh())->not->toBeNull();

    $page->call('practiseAgain', $weak->id, true)
        ->assertRedirect(route('learn.quizzes.show', $open->quiz_id));

    expect($open->fresh())->toBeNull()
        ->and($open->quiz->questions()->pluck('questions.id'))->toContain($weak->id);
});
