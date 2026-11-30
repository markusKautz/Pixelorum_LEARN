<?php

namespace Database\Factories;

use App\Enums\ReportCategory;
use App\Enums\ReportContext;
use App\Enums\ReportStatus;
use App\Models\LessonBlock;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Standardmäßig eine offene Meldung zu einem Block. Der Lernpfad wird wie in
 * `SubmitProblemReport` aus dem Ziel abgeleitet.
 *
 * @extends Factory<ProblemReport>
 */
class ProblemReportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lesson_block_id' => LessonBlock::factory(),
            'question_id' => null,
            'learning_path_id' => fn (array $attributes) => $this->pathIdFor($attributes),
            'category' => ReportCategory::Unclear,
            'context' => null,
            'message' => fake()->sentence(),
            'status' => ReportStatus::Open,
        ];
    }

    /**
     * Indicate that the report is about the given block.
     */
    public function forBlock(LessonBlock $block): static
    {
        return $this->state(fn (array $attributes) => [
            'lesson_block_id' => $block->id,
            'question_id' => null,
        ]);
    }

    /**
     * Indicate that the report is about a question.
     */
    public function forQuestion(?Question $question = null): static
    {
        return $this->state(fn (array $attributes) => [
            'lesson_block_id' => null,
            'question_id' => $question === null ? Question::factory() : $question->id,
            'context' => ReportContext::Quiz,
        ]);
    }

    /**
     * Indicate that an admin has closed the report.
     */
    public function resolved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ReportStatus::Resolved,
            'resolved_at' => now(),
            'resolved_by' => User::factory()->admin(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function pathIdFor(array $attributes): ?int
    {
        if ($attributes['lesson_block_id'] !== null) {
            return LessonBlock::query()->with('lesson')->whereKey($attributes['lesson_block_id'])->first()?->lesson->learning_path_id;
        }

        return Question::query()->whereKey($attributes['question_id'])->first()?->learning_path_id;
    }
}
