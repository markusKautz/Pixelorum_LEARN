<?php

use App\Actions\Users\DeleteUser;
use App\Enums\QuizKind;
use App\Enums\ReportStatus;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->path = LearningPath::factory()->create();
    $this->lesson = Lesson::factory()->for($this->path)->create();
    $this->block = LessonBlock::factory()->for($this->lesson)->create(['position' => 1]);
    $this->otherBlock = LessonBlock::factory()->for($this->lesson)->create(['position' => 2]);
});

test('the lesson editor shows a badge with the open reports per block', function () {
    ProblemReport::factory()->count(2)->forBlock($this->block)->create();
    ProblemReport::factory()->forBlock($this->block)->resolved()->create();

    $editor = Livewire::actingAs($this->admin)
        ->test('pages::admin.lessons.edit', ['learningPath' => $this->path, 'lesson' => $this->lesson]);

    $counts = $editor->instance()->blocks->pluck('open_reports_count', 'id');

    expect($counts[$this->block->id])->toBe(2)
        ->and($counts[$this->otherBlock->id])->toBe(0);

    $editor->assertSeeHtml('data-test="block-reports-badge"')
        ->assertSee(__('Reports (:count)', ['count' => 2]))
        ->assertSeeLivewire('admin.problem-reports');
});

test('the flyout narrows to one block or shows the whole lesson', function () {
    $first = ProblemReport::factory()->forBlock($this->block)->create(['message' => 'Erster Block']);
    $second = ProblemReport::factory()->forBlock($this->otherBlock)->create(['message' => 'Zweiter Block']);

    $flyout = Livewire::actingAs($this->admin)->test('admin.problem-reports', ['lesson' => $this->lesson]);

    $flyout->dispatch('show-problem-reports', block: $this->block->id);
    expect($flyout->instance()->reports->pluck('id')->all())->toBe([$first->id]);

    $flyout->dispatch('show-problem-reports');
    expect($flyout->instance()->reports->pluck('id')->all())->toContain($first->id, $second->id);
});

test('the flyout shows the date but never the time', function () {
    ProblemReport::factory()->forBlock($this->block)->create(['created_at' => now()->setDate(2026, 11, 3)->setTime(14, 37)]);

    Livewire::actingAs($this->admin)
        ->test('admin.problem-reports', ['lesson' => $this->lesson])
        ->dispatch('show-problem-reports')
        ->assertSee('03.11.2026')
        ->assertDontSee('14:37');
});

test('setting a status records when and by whom, with the note', function () {
    $report = ProblemReport::factory()->forBlock($this->block)->create();

    Livewire::actingAs($this->admin)
        ->test('admin.problem-reports', ['lesson' => $this->lesson])
        ->dispatch('show-problem-reports')
        ->set("notes.{$report->id}", ' Tippfehler korrigiert ')
        ->call('setStatus', $report->id, ReportStatus::Resolved->value)
        ->assertDispatched('problem-reports-updated');

    expect($report->fresh())
        ->status->toBe(ReportStatus::Resolved)
        ->resolved_by->toBe($this->admin->id)
        ->resolution_note->toBe('Tippfehler korrigiert')
        ->resolved_at->not->toBeNull();
});

test('reopening clears the resolution', function () {
    $report = ProblemReport::factory()->forBlock($this->block)->resolved()->create();

    Livewire::actingAs($this->admin)
        ->test('admin.problem-reports', ['lesson' => $this->lesson])
        ->call('setStatus', $report->id, ReportStatus::Open->value);

    expect($report->fresh())
        ->status->toBe(ReportStatus::Open)
        ->resolved_at->toBeNull()
        ->resolved_by->toBeNull();
});

test('a report of another lesson cannot be changed through this flyout', function () {
    $foreign = ProblemReport::factory()->create();

    Livewire::actingAs($this->admin)
        ->test('admin.problem-reports', ['lesson' => $this->lesson])
        ->call('setStatus', $foreign->id, ReportStatus::Resolved->value)
        ->assertNotFound();

    expect($foreign->fresh()->status)->toBe(ReportStatus::Open);
});

test('learners cannot open the flyout', function () {
    $learner = User::factory()->apprentice()->create();

    $report = ProblemReport::factory()->forBlock($this->block)->create(['message' => 'Geheimer Hinweis']);

    $flyout = Livewire::actingAs($learner)
        ->test('admin.problem-reports', ['lesson' => $this->lesson])
        ->assertDontSee('Geheimer Hinweis');

    $flyout->dispatch('show-problem-reports')->assertForbidden();

    Livewire::actingAs($learner)
        ->test('admin.problem-reports', ['lesson' => $this->lesson])
        ->call('setStatus', $report->id, ReportStatus::Resolved->value)
        ->assertForbidden();

    expect($report->fresh()->status)->toBe(ReportStatus::Open);
});

test('a block edited after the report is marked as changed', function () {
    $report = ProblemReport::factory()->forBlock($this->block)->create(['created_at' => now()->subDay()]);
    $untouched = ProblemReport::factory()->forBlock($this->otherBlock)->create();

    $this->block->update(['content' => ['body' => 'Korrigiert']]);

    $flyout = Livewire::actingAs($this->admin)->test('admin.problem-reports', ['lesson' => $this->lesson]);

    expect($flyout->instance()->changedSince($report->fresh(['block'])))->toBeTrue()
        ->and($flyout->instance()->changedSince($untouched->fresh(['block'])))->toBeFalse();
});

test('a question counts as changed when only an option was edited', function () {
    $question = Question::factory()->create(['updated_at' => now()->subDays(2)]);
    $option = QuestionOption::factory()->for($question)->create(['updated_at' => now()->subDays(2)]);
    $report = ProblemReport::factory()->forQuestion($question)->create(['created_at' => now()->subDay()]);

    $flyout = Livewire::actingAs($this->admin)->test('admin.problem-reports', ['question' => $question]);

    expect($flyout->instance()->changedSince($report->fresh(['question.options'])))->toBeFalse();

    $option->update(['label' => 'Neue Antwort']);

    expect($flyout->instance()->changedSince($report->fresh(['question.options'])))->toBeTrue();
});

test('the question form offers the reports of its question', function () {
    $question = Question::factory()->create(['learning_path_id' => $this->path->id]);
    $report = ProblemReport::factory()->forQuestion($question)->create();
    ProblemReport::factory()->forQuestion()->create();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.questions.form', ['question' => $question])
        ->assertSeeHtml('data-test="question-reports-badge"')
        ->assertSeeLivewire('admin.problem-reports');

    $flyout = Livewire::actingAs($this->admin)->test('admin.problem-reports', ['question' => $question]);

    expect($flyout->instance()->reports->pluck('id')->all())->toBe([$report->id]);
});

test('the question list shows a badge and filters by open reports', function () {
    $reported = Question::factory()->create(['prompt' => 'Gemeldete Frage']);
    $quiet = Question::factory()->create(['prompt' => 'Ruhige Frage']);
    $closed = Question::factory()->create(['prompt' => 'Erledigte Frage']);
    ProblemReport::factory()->forQuestion($reported)->create();
    ProblemReport::factory()->forQuestion($closed)->resolved()->create();

    $list = Livewire::actingAs($this->admin)->test('pages::admin.questions.index');

    $list->assertSeeHtml('data-test="question-reports-badge"');

    $ids = $list->set('withOpenReports', true)->instance()->questions->pluck('id')->all();

    expect($ids)->toBe([$reported->id]);
});

test('the path editor sums block and inline check reports per lesson', function () {
    $check = Question::factory()->asLessonCheck($this->lesson)->create();
    ProblemReport::factory()->forBlock($this->block)->create();
    ProblemReport::factory()->forQuestion($check)->create();
    ProblemReport::factory()->forBlock($this->otherBlock)->resolved()->create();

    $lesson = Livewire::actingAs($this->admin)
        ->test('pages::admin.learning-paths.edit', ['learningPath' => $this->path])
        ->assertSeeHtml('data-test="lesson-reports-badge"')
        ->instance()->lessons->firstWhere('id', $this->lesson->id);

    expect($lesson->open_block_reports_count + $lesson->open_question_reports_count)->toBe(2);
});

test('the quiz list counts open reports about its questions', function () {
    $quiz = Quiz::factory()->create(['kind' => QuizKind::Custom]);
    $question = Question::factory()->create();
    $quiz->questions()->attach($question, ['position' => 1]);
    ProblemReport::factory()->count(2)->forQuestion($question)->create();
    ProblemReport::factory()->forQuestion()->create();

    $row = Livewire::actingAs($this->admin)
        ->test('pages::admin.quizzes.index')
        ->assertSeeHtml('data-test="quiz-reports-badge"')
        ->instance()->quizzes->firstWhere('id', $quiz->id);

    expect($row->open_reports_count)->toBe(2);
});

test('the path list shows a badge, filters by open reports and locks sorting meanwhile', function () {
    $quietPath = LearningPath::factory()->create(['position' => 5]);
    ProblemReport::factory()->forBlock($this->block)->create();

    $list = Livewire::actingAs($this->admin)->test('pages::admin.learning-paths.index');

    expect($list->instance()->paths->firstWhere('id', $this->path->id)->open_reports_count)->toBe(1);
    $list->assertSeeHtml('data-test="path-reports-badge"');

    $list->set('withOpenReports', true)
        ->assertDontSeeHtml('wire:sort="sortPaths"')
        ->call('sortPaths', $this->path->id, 5);

    expect($list->instance()->paths->pluck('id')->all())->toBe([$this->path->id])
        ->and($quietPath->fresh()->position)->toBe(5);
});

test('the path list counts reports without one query per path', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($this->admin)->test('pages::admin.learning-paths.index');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $baseline = $count();

    foreach (range(1, 3) as $ignored) {
        $path = LearningPath::factory()->create();
        $block = LessonBlock::factory()->for(Lesson::factory()->for($path))->create();
        ProblemReport::factory()->forBlock($block)->create();
    }

    expect($count())->toBe($baseline);
});

test('deleting a path for good names and removes its reports', function () {
    ProblemReport::factory()->forBlock($this->block)->create();
    $this->path->delete();

    $list = Livewire::actingAs($this->admin)->test('pages::admin.learning-paths.index')
        ->assertSeeHtml('data-test="force-delete-reports"');

    $list->call('forceDeletePath', $this->path->id);

    expect(ProblemReport::count())->toBe(0);
});

test('deleting a block or a question removes its reports, deleting an admin keeps them', function () {
    $question = Question::factory()->create();
    ProblemReport::factory()->forBlock($this->block)->create();
    $kept = ProblemReport::factory()->forQuestion($question)->create(['status' => ReportStatus::Resolved, 'resolved_by' => $this->admin->id]);

    $this->block->delete();
    expect(ProblemReport::pluck('id')->all())->toBe([$kept->id]);

    User::factory()->admin()->create();
    app(DeleteUser::class)->handle($this->admin);
    expect($kept->fresh()->resolved_by)->toBeNull();

    $question->delete();
    expect(ProblemReport::count())->toBe(0);
});

test('closed reports stay hidden until the admin shows them', function () {
    ProblemReport::factory()->forBlock($this->block)->create(['message' => 'Noch offen']);
    ProblemReport::factory()->forBlock($this->block)->resolved()->create(['message' => 'Schon erledigt']);

    $flyout = Livewire::actingAs($this->admin)
        ->test('admin.problem-reports', ['lesson' => $this->lesson])
        ->dispatch('show-problem-reports')
        ->assertSee('Noch offen')
        ->assertDontSee('Schon erledigt')
        ->assertSeeHtml('data-test="problem-reports-toggle-closed"');

    $flyout->toggle('showClosed')
        ->assertSee('Schon erledigt');

    $flyout->dispatch('show-problem-reports')
        ->assertDontSee('Schon erledigt');
});

test('resolving the last open report empties the list but keeps the toggle', function () {
    $report = ProblemReport::factory()->forBlock($this->block)->create(['message' => 'Einzige Meldung']);

    Livewire::actingAs($this->admin)
        ->test('admin.problem-reports', ['lesson' => $this->lesson])
        ->dispatch('show-problem-reports')
        ->call('setStatus', $report->id, ReportStatus::Resolved->value)
        ->assertDontSee('Einzige Meldung')
        ->assertSee(__('No open reports.'))
        ->assertSeeHtml('data-test="problem-reports-toggle-closed"');
});
