<?php

use App\Enums\LessonBlockType;
use App\Enums\QuizKind;
use App\Enums\ReportCategory;
use App\Enums\ReportContext;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Quiz;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->learner = User::factory()->apprentice()->create();
    $this->path = LearningPath::factory()->published()->verified()->assignedToAllGroups()->create();
    $this->lesson = Lesson::factory()->for($this->path)->create(['position' => 1]);
    $this->block = LessonBlock::factory()->for($this->lesson)->create(['position' => 1]);
    $this->sectionBreak = LessonBlock::factory()->for($this->lesson)->create([
        'type' => LessonBlockType::SectionBreak,
        'content' => ['title' => null],
        'position' => 0,
    ]);
    $this->check = Question::factory()->asLessonCheck($this->lesson)->create();
    QuestionOption::factory()->for($this->check)->create(['is_correct' => true, 'position' => 1]);
});

function lessonPage(User $user): Testable
{
    return Livewire::actingAs($user)->test('pages::learn.lessons.show', [
        'learningPath' => test()->path,
        'lesson' => test()->lesson,
    ]);
}

test('learners see the report icon on blocks and inline checks, not on section breaks', function () {
    lessonPage($this->learner)
        ->assertSeeHtml('data-test="report-block-'.$this->block->id.'"')
        ->assertDontSeeHtml('data-test="report-block-'.$this->sectionBreak->id.'"')
        ->assertSeeHtml('data-test="report-question-'.$this->check->id.'"')
        ->assertSeeLivewire('learn.report-problem');
});

test('admins see no report icon', function () {
    lessonPage(User::factory()->admin()->create())
        ->assertDontSeeHtml('data-test="report-block-')
        ->assertDontSeeHtml('data-test="report-question-')
        ->assertDontSeeLivewire('learn.report-problem');
});

test('a path with reports switched off shows no icon', function () {
    $this->path->update(['feedback_enabled' => false]);

    lessonPage($this->learner)->assertDontSeeHtml('data-test="report-block-');
});

test('the modal stores a block report and offers only block categories', function () {
    $modal = Livewire::actingAs($this->learner)
        ->test('learn.report-problem')
        ->dispatch('report-problem', type: 'block', id: $this->block->id);

    expect($modal->instance()->categories)->toBe(ReportCategory::forBlock());

    $modal->set('category', ReportCategory::DisplayBroken->value)
        ->set('message', 'Die Tabelle ist abgeschnitten.')
        ->call('submit')
        ->assertHasNoErrors();

    expect(ProblemReport::sole())
        ->lesson_block_id->toBe($this->block->id)
        ->category->toBe(ReportCategory::DisplayBroken);
});

test('the modal requires a category', function () {
    Livewire::actingAs($this->learner)
        ->test('learn.report-problem')
        ->dispatch('report-problem', type: 'block', id: $this->block->id)
        ->call('submit')
        ->assertHasErrors(['category' => 'required']);

    expect(ProblemReport::count())->toBe(0);
});

test('a question in the practice quiz is reported with the practice context', function () {
    $question = Question::factory()->create(['learning_path_id' => $this->path->id]);
    $quiz = Quiz::factory()->create(['kind' => QuizKind::Practice, 'created_by' => $this->learner->id]);
    $quiz->questions()->attach($question, ['position' => 1]);

    Livewire::actingAs($this->learner)
        ->test('learn.report-problem')
        ->dispatch('report-problem', type: 'question', id: $question->id, context: ReportContext::Practice->value, quiz: $quiz->id)
        ->set('category', ReportCategory::WrongSolution->value)
        ->call('submit')
        ->assertHasNoErrors();

    expect(ProblemReport::sole()->context)->toBe(ReportContext::Practice);
});

test('a running quiz offers the report icon unless the question path switched reports off', function () {
    $quiz = Quiz::factory()->pathFinal($this->path)->published()->create();
    $question = Question::factory()->create(['learning_path_id' => $this->path->id]);
    QuestionOption::factory()->for($question)->create(['is_correct' => true, 'position' => 1]);
    $quiz->questions()->attach($question, ['position' => 1]);

    $page = Livewire::actingAs($this->learner)->test('pages::learn.quizzes.show', ['quiz' => $quiz])->call('start');

    $page->assertSeeHtml('data-test="report-question-'.$question->id.'"')
        ->assertSeeLivewire('learn.report-problem');

    $this->path->update(['feedback_enabled' => false]);

    Livewire::actingAs($this->learner)->test('pages::learn.quizzes.show', ['quiz' => $quiz->fresh()])
        ->call('start')
        ->assertDontSeeHtml('data-test="report-question-'.$question->id.'"');
});

test('the path editor switches reports off without marking the content as changed', function () {
    $admin = User::factory()->admin()->create();
    $before = $this->path->fresh()->updated_at;

    $this->travel(5)->minutes();

    Livewire::actingAs($admin)
        ->test('pages::admin.learning-paths.edit', ['learningPath' => $this->path])
        ->set('feedbackEnabled', false);

    expect($this->path->fresh())
        ->feedback_enabled->toBeFalse()
        ->updated_at->toEqual($before);
});

test('learners cannot switch reports off', function () {
    Livewire::actingAs($this->learner)
        ->test('pages::admin.learning-paths.edit', ['learningPath' => $this->path])
        ->set('feedbackEnabled', false)
        ->assertForbidden();

    expect($this->path->fresh()->feedback_enabled)->toBeTrue();
});
