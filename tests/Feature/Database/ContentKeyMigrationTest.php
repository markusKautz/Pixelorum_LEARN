<?php

use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\QuestionOption;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Die Migration aus #8, einmal zurück und wieder vor.
 */
function rerunContentKeyMigration(): void
{
    $migration = require database_path('migrations/2026_12_09_135523_add_content_key_to_content_tables.php');
    $migration->down();
    $migration->up();
}

it('gibt bestehenden Lektionen, Blöcken, Fragen und Optionen je einen eigenen Schlüssel', function () {
    $lesson = Lesson::factory()->create();
    LessonBlock::factory()->for($lesson)->count(2)->sequence(['position' => 1], ['position' => 2])->create();
    Question::factory()->asLessonCheck($lesson)->singleChoice()->create(['position' => 1]);
    Question::factory()->for($lesson->learningPath, 'learningPath')->boolean()->create(['position' => 1]);

    rerunContentKeyMigration();

    foreach (['lessons', 'lesson_blocks', 'questions', 'question_options'] as $table) {
        $keys = DB::table($table)->pluck('content_key');

        expect($keys)->not->toBeEmpty()
            ->and($keys->all())->each->toBeUuid()
            ->and($keys->unique())->toHaveCount($keys->count());
    }
});

it('lässt Blöcke und Zwischen-Checks einer Lektion beim Migrieren unangetastet', function () {
    $lesson = Lesson::factory()->create();
    LessonBlock::factory()->for($lesson)->count(2)->sequence(['position' => 1], ['position' => 2])->create();
    $check = Question::factory()->asLessonCheck($lesson)->singleChoice()->create(['position' => 1]);
    $optionCount = $check->options()->count();

    rerunContentKeyMigration();

    expect(LessonBlock::where('lesson_id', $lesson->id)->count())->toBe(2)
        ->and($check->fresh()->lesson_id)->toBe($lesson->id)
        ->and(QuestionOption::where('question_id', $check->id)->count())->toBe($optionCount)
        ->and($optionCount)->toBeGreaterThan(0);
});

it('lässt die partiellen Positions-Indizes der Fragen bestehen', function () {
    $lesson = Lesson::factory()->create();

    rerunContentKeyMigration();

    Question::factory()->asLessonCheck($lesson)->create(['position' => 1]);
    Question::factory()->for($lesson->learningPath, 'learningPath')->create(['position' => 1]);

    expect(fn () => Question::factory()->for($lesson->learningPath, 'learningPath')->create(['position' => 1]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('verbietet denselben Schlüssel an zwei Lektionen', function () {
    $lesson = Lesson::factory()->create();

    expect(fn () => Lesson::factory()->create(['content_key' => $lesson->content_key]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('gibt bestehenden Meldungen je einen eigenen Schlüssel und lässt sie sonst unverändert', function () {
    $offen = ProblemReport::factory()->create();
    $erledigt = ProblemReport::factory()->forQuestion()->resolved()->create(['resolution_note' => 'Option umformuliert.']);

    $migration = require database_path('migrations/2026_12_14_122345_add_content_key_to_problem_reports_table.php');
    $migration->down();
    $migration->up();

    $keys = DB::table('problem_reports')->pluck('content_key');

    expect($keys->all())->each->toBeUuid()
        ->and($keys->unique())->toHaveCount(2)
        ->and($offen->fresh()->only(['lesson_block_id', 'status', 'message']))->toBe($offen->only(['lesson_block_id', 'status', 'message']))
        ->and($erledigt->fresh()->resolution_note)->toBe('Option umformuliert.');
});
