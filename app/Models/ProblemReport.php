<?php

namespace App\Models;

use App\Enums\ReportCategory;
use App\Enums\ReportContext;
use App\Enums\ReportStatus;
use Database\Factories\ProblemReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Eine Meldung zu einem Block oder einer Frage (#24).
 *
 * Immer anonym: Es gibt keine Spalte für Person oder Gruppe (Entscheidung
 * 2026-11-30). Genau eines von `lesson_block_id` und `question_id` ist gesetzt.
 * `learning_path_id` ist beim Anlegen aus dem Ziel abgeleitet und dient nur
 * dem Zählen und Filtern; eine Frage ohne Pfad hinterlässt `null`.
 *
 * @property int $id
 * @property string $content_key stabiler Schlüssel für Export und Import (#25)
 * @property int|null $lesson_block_id
 * @property int|null $question_id
 * @property int|null $learning_path_id
 * @property ReportCategory $category
 * @property ReportContext|null $context
 * @property string|null $message
 * @property ReportStatus $status
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property string|null $resolution_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read LessonBlock|null $block
 * @property-read Question|null $question
 * @property-read LearningPath|null $learningPath
 * @property-read User|null $resolver
 */
#[Fillable([
    'content_key',
    'lesson_block_id',
    'question_id',
    'learning_path_id',
    'category',
    'context',
    'message',
    'status',
    'resolved_at',
    'resolved_by',
    'resolution_note',
])]
class ProblemReport extends Model
{
    /** @use HasFactory<ProblemReportFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * Only `content_key` is a UUID; the primary key stays an integer.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['content_key'];
    }

    /**
     * Spiegelt den DB-Default, damit der Enum-Cast auch ohne refresh() greift.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => ReportStatus::Open->value,
    ];

    /**
     * Get the block this report is about.
     *
     * @return BelongsTo<LessonBlock, $this>
     */
    public function block(): BelongsTo
    {
        return $this->belongsTo(LessonBlock::class, 'lesson_block_id');
    }

    /**
     * Get the question this report is about.
     *
     * @return BelongsTo<Question, $this>
     */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    /**
     * Get the learning path the reported content belongs to.
     *
     * @return BelongsTo<LearningPath, $this>
     */
    public function learningPath(): BelongsTo
    {
        return $this->belongsTo(LearningPath::class)->withTrashed();
    }

    /**
     * Get the admin who closed the report.
     *
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * Scope a query to reports nobody has handled yet.
     *
     * @param  Builder<ProblemReport>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('status', ReportStatus::Open);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => ReportCategory::class,
            'context' => ReportContext::class,
            'status' => ReportStatus::class,
            'resolved_at' => 'datetime',
        ];
    }
}
