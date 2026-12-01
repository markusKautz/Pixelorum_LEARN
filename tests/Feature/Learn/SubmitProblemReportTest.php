<?php

use App\Actions\Learning\SubmitProblemReport;
use App\Enums\LessonBlockType;
use App\Enums\QuizKind;
use App\Enums\ReportCategory;
use App\Enums\ReportContext;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->group = Team::factory()->create();
    $this->learner = User::factory()->apprentice($this->group)->create();
    $this->path = LearningPath::factory()->published()->verified()->assignedToAllGroups()->create();
    $this->lesson = Lesson::factory()->create(['learning_path_id' => $this->path->id]);
    $this->block = LessonBlock::factory()->create(['lesson_id' => $this->lesson->id]);
    $this->submit = app(SubmitProblemReport::class);
});

test('a report about a block is stored without the reporter or the group', function () {
    $report = $this->submit->handle($this->learner, $this->block, ReportCategory::Unclear, '  Satz zwei ist unklar.  ');

    expect($report->lesson_block_id)->toBe($this->block->id)
        ->and($report->learning_path_id)->toBe($this->path->id)
        ->and($report->message)->toBe('Satz zwei ist unklar.')
        ->and($report->context)->toBeNull()
        ->and(array_keys($report->getAttributes()))->not->toContain('user_id', 'team_id');
});

test('an empty message is stored as null', function () {
    $report = $this->submit->handle($this->learner, $this->block, ReportCategory::DisplayBroken, '   ');

    expect($report->message)->toBeNull();
});

test('a question-only category is rejected for a block', function () {
    $this->submit->handle($this->learner, $this->block, ReportCategory::WrongSolution, null);
})->throws(ValidationException::class);

test('a section break cannot be reported', function () {
    $break = LessonBlock::factory()->create(['lesson_id' => $this->lesson->id, 'type' => LessonBlockType::SectionBreak, 'content' => ['title' => 'Teil 2']]);

    $this->submit->handle($this->learner, $break, ReportCategory::Unclear, null);
})->throws(AuthorizationException::class);

test('a path with reports switched off rejects them', function () {
    $this->path->update(['feedback_enabled' => false]);

    $this->submit->handle($this->learner, $this->block->fresh(), ReportCategory::Unclear, null);
})->throws(AuthorizationException::class);

test('a path the learner cannot see rejects the report', function () {
    $stranger = User::factory()->apprentice(Team::factory()->create())->create();

    $this->submit->handle($stranger, $this->block, ReportCategory::Unclear, null);
})->throws(AuthorizationException::class);

test('an admin cannot report', function () {
    $this->submit->handle(User::factory()->admin()->create(), $this->block, ReportCategory::Unclear, null);
})->throws(AuthorizationException::class);

test('a message longer than the limit is rejected', function () {
    $this->submit->handle($this->learner, $this->block, ReportCategory::Unclear, str_repeat('a', SubmitProblemReport::MAX_MESSAGE_LENGTH + 1));
})->throws(ValidationException::class);

test('the eleventh report within an hour is rejected', function () {
    RateLimiter::clear("problem-report:{$this->learner->id}");

    foreach (range(1, SubmitProblemReport::MAX_REPORTS_PER_HOUR) as $ignored) {
        $this->submit->handle($this->learner, $this->block, ReportCategory::Unclear, null);
    }

    expect(fn () => $this->submit->handle($this->learner, $this->block, ReportCategory::Unclear, null))
        ->toThrow(ValidationException::class)
        ->and(ProblemReport::count())->toBe(SubmitProblemReport::MAX_REPORTS_PER_HOUR);
});

test('an inline check is reported in the lesson context', function () {
    $question = Question::factory()->asLessonCheck($this->lesson)->create();

    $report = $this->submit->handle($this->learner, $question, ReportCategory::WrongSolution, null, ReportContext::Lesson);

    expect($report->question_id)->toBe($question->id)
        ->and($report->learning_path_id)->toBe($this->path->id)
        ->and($report->context)->toBe(ReportContext::Lesson);
});

test('a question in a handed out quiz is reported with the quiz context', function () {
    $question = Question::factory()->create(['learning_path_id' => null]);
    $quiz = Quiz::factory()->published()->create(['kind' => QuizKind::Custom]);
    $quiz->questions()->attach($question, ['position' => 1]);
    $quiz->teams()->attach($this->group);

    $report = $this->submit->handle($this->learner, $question, ReportCategory::Ambiguous, null, ReportContext::Quiz, $quiz);

    expect($report->context)->toBe(ReportContext::Quiz)
        ->and($report->learning_path_id)->toBeNull();
});

test('a question outside the given quiz is rejected', function () {
    $question = Question::factory()->create();
    $quiz = Quiz::factory()->published()->create(['kind' => QuizKind::Custom]);
    $quiz->teams()->attach($this->group);

    $this->submit->handle($this->learner, $question, ReportCategory::Ambiguous, null, ReportContext::Quiz, $quiz);
})->throws(AuthorizationException::class);
