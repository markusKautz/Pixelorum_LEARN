<?php

namespace App\Actions\Content;

use App\Enums\LessonBlockType;
use App\Enums\PathStatus;
use App\Enums\QuizKind;
use App\Enums\ReportCategory;
use App\Enums\ReportStatus;
use App\Enums\ReviewStatus;
use App\Exceptions\LearningPathUpdateChangedException;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionResponse;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Aktualisiert einen bestehenden Pfad aus einer geprüften Content-JSON (#25, Schritt 2).
 *
 * Die Zuordnung läuft über die Schlüssel (`key`, #8), nicht über Positionen:
 * Ein umsortierter Block behält so seine Meldungen, eine umsortierte Frage
 * ihre Antworten. Einträge ohne Schlüssel sind neu, Einträge des Pfades, die
 * in der Datei fehlen, werden entfernt (R2, nur nach Bestätigung, wenn Daten
 * daran hängen).
 *
 * `plan()` schreibt nichts und liefert die Vorschau. `handle()` rechnet den
 * Abgleich unter Riegel und Transaktion neu; weicht er von der gezeigten
 * Vorschau ab, bricht es ab, statt etwas anderes zu schreiben als angekündigt.
 *
 * Geschrieben werden nur geänderte Attribute, damit `updated_at` nur bei
 * echten Änderungen springt: „Seit der Meldung geändert“ und „seit Freigabe
 * geändert“ lesen genau diesen Zeitstempel.
 */
class UpdateLearningPath
{
    /**
     * Abstand, auf den verschobene Fragen vor dem Schreiben ausweichen.
     *
     * Fragen haben eindeutige Positionen je Lektion bzw. Pool. Tauschen zwei
     * Fragen ihre Plätze, kollidierte das erste Speichern mit der zweiten.
     */
    private const QUESTION_POSITION_OFFSET = 1_000_000;

    /** Felder des Pfades, die eine Aktualisierung übernimmt (R5: Slug und Position nicht). */
    private const PATH_FIELDS = ['title', 'summary', 'objectives', 'difficulty', 'estimated_minutes', 'pass_threshold'];

    private bool $write = false;

    /** @var array{lessons: Collection<string, Lesson>, blocks: Collection<string, LessonBlock>, questions: Collection<string, Question>, options: Collection<string, QuestionOption>, reports: Collection<string, ProblemReport>, quiz: Quiz|null} */
    private array $state;

    /** @var array{lessons: list<string>, blocks: list<string>, questions: list<string>, options: list<string>} */
    private array $seen;

    /** @var list<string> */
    private array $pathChanges;

    /** @var list<array{kind: string, change: string, label: string, location: string, details: list<string>}> */
    private array $entries;

    /** @var list<array{label: string, status: string, note: string|null}> */
    private array $reportLabels;

    /** @var list<array{report: ProblemReport, status: ReportStatus, note: string|null}> */
    private array $reportChanges;

    /** @var list<array{label: string, reason: string}> */
    private array $skippedReports;

    /** @var list<Question> */
    private array $movedQuestions;

    /** @var array<int, Question> geänderte Fragen nach Index ihres Eintrags */
    private array $changedQuestions;

    /** @var array<int, string|null> Schlüssel der Pool-Fragen nach Position in der Datei */
    private array $poolKeys;

    /** @var array<int, Question> geschriebene Pool-Fragen nach Position in der Datei */
    private array $poolQuestions;

    public function __construct(private readonly SyncContentSources $syncSources = new SyncContentSources) {}

    /**
     * What the file would change, without writing anything.
     *
     * @param  array<string, mixed>  $daten
     *
     * @throws RuntimeException wenn die Datei nicht zu diesem Pfad passt
     */
    public function plan(LearningPath $path, array $daten): LearningPathUpdatePlan
    {
        $this->assertFileBelongsTo($path, $daten);

        return $this->compare($path, $daten);
    }

    /**
     * Apply the file to the path, exactly as the preview with this fingerprint showed.
     *
     * @param  array<string, mixed>  $daten
     *
     * @throws LearningPathUpdateChangedException wenn der Abgleich nicht mehr der Vorschau entspricht
     * @throws LockTimeoutException wenn eine andere Aktualisierung des Pfades noch läuft
     * @throws RuntimeException wenn die Datei nicht passt oder Entfernungen unbestätigt sind
     */
    public function handle(LearningPath $path, array $daten, User $admin, string $fingerprint, bool $confirmRemovals): LearningPath
    {
        return Cache::lock("learning-path-update:{$path->id}", 10)->block(5, fn (): LearningPath => DB::transaction(
            function () use ($path, $daten, $admin, $fingerprint, $confirmRemovals): LearningPath {
                // Der Pfad kann bearbeitet worden sein, während der Riegel besetzt war.
                $path->refresh();

                $this->assertFileBelongsTo($path, $daten);

                $plan = $this->compare($path, $daten);

                if ($plan->fingerprint() !== $fingerprint) {
                    throw new LearningPathUpdateChangedException($plan);
                }

                if ($plan->removesData && ! $confirmRemovals) {
                    throw new RuntimeException(__('Confirm the removals first.'));
                }

                $this->apply($path, $daten, $admin);

                return $path->refresh();
            },
        ));
    }

    /**
     * Refuse a file that is not an export of this path (decision 7, R9).
     *
     * @param  array<string, mixed>  $daten
     */
    protected function assertFileBelongsTo(LearningPath $path, array $daten): void
    {
        if ((string) $daten['slug'] !== $path->slug) {
            throw new RuntimeException(__('The file belongs to the learning path ":slug", not to this one. Nothing was changed.', ['slug' => (string) $daten['slug']]));
        }

        if ((int) ($daten['schema_version'] ?? 1) < 4) {
            throw new RuntimeException(__('The file carries no keys. Only an export of this learning path can update it. Nothing was changed.'));
        }

        $keys = $this->keysIn($daten);
        $lessonIds = Lesson::where('learning_path_id', $path->id)->pluck('id');
        $blockIds = LessonBlock::whereIn('lesson_id', $lessonIds)->pluck('id');
        $questionIds = Question::where('learning_path_id', $path->id)->orWhereIn('lesson_id', $lessonIds)->pluck('id');
        $optionIds = QuestionOption::whereIn('question_id', $questionIds)->pluck('id');

        $foreign = Lesson::whereIn('content_key', $keys['lessons'])->whereNotIn('id', $lessonIds)->exists()
            || LessonBlock::whereIn('content_key', $keys['blocks'])->whereNotIn('id', $blockIds)->exists()
            || Question::whereIn('content_key', $keys['questions'])->whereNotIn('id', $questionIds)->exists()
            || QuestionOption::whereIn('content_key', $keys['options'])->whereNotIn('id', $optionIds)->exists()
            || ProblemReport::whereIn('content_key', $keys['reports'])->get(['lesson_block_id', 'question_id'])->contains(
                fn (ProblemReport $report): bool => ! $blockIds->contains($report->lesson_block_id) && ! $questionIds->contains($report->question_id),
            );

        if ($foreign) {
            throw new RuntimeException(__('The file contains entries of another learning path. Nothing was changed.'));
        }

        $own = Lesson::whereIn('content_key', $keys['lessons'])->whereIn('id', $lessonIds)->exists()
            || LessonBlock::whereIn('content_key', $keys['blocks'])->whereIn('id', $blockIds)->exists()
            || Question::whereIn('content_key', $keys['questions'])->whereIn('id', $questionIds)->exists();

        if (! $own) {
            throw new RuntimeException(__('The file contains no entry of this learning path. Only an export of this learning path can update it. Nothing was changed.'));
        }
    }

    /**
     * All keys in the file by kind.
     *
     * @param  array<string, mixed>  $daten
     * @return array{lessons: list<string>, blocks: list<string>, questions: list<string>, options: list<string>, reports: list<string>}
     */
    protected function keysIn(array $daten): array
    {
        $keys = ['lessons' => [], 'blocks' => [], 'questions' => [], 'options' => [], 'reports' => []];

        $collectQuestion = static function (array $frage) use (&$keys): void {
            $keys['questions'][] = $frage['key'] ?? null;

            foreach ($frage['options'] ?? [] as $option) {
                $keys['options'][] = $option['key'] ?? null;
            }

            foreach ($frage['feedback'] ?? [] as $meldung) {
                $keys['reports'][] = $meldung['key'] ?? null;
            }
        };

        foreach ($daten['lessons'] ?? [] as $lektion) {
            $keys['lessons'][] = $lektion['key'] ?? null;

            foreach ($lektion['blocks'] ?? [] as $block) {
                $keys['blocks'][] = $block['key'] ?? null;

                foreach ($block['feedback'] ?? [] as $meldung) {
                    $keys['reports'][] = $meldung['key'] ?? null;
                }
            }

            foreach ($lektion['questions'] ?? [] as $frage) {
                $collectQuestion($frage);
            }
        }

        foreach ($daten['questions'] ?? [] as $frage) {
            $collectQuestion($frage);
        }

        return array_map(
            static fn (array $list): array => array_values(array_filter($list, is_string(...))),
            $keys,
        );
    }

    /**
     * Load the path as it is now and compare it with the file.
     *
     * @param  array<string, mixed>  $daten
     */
    protected function compare(LearningPath $path, array $daten): LearningPathUpdatePlan
    {
        $this->loadState($path);
        $this->walk($path, $daten, write: false);

        $removesData = false;
        $entries = [];

        foreach ($this->entries as $index => $entry) {
            $question = $this->changedQuestions[$index] ?? null;
            $responses = $question !== null ? QuestionResponse::where('question_id', $question->id)->count() : 0;

            if ($responses > 0) {
                $entry['details'] = [...$entry['details'], trans_choice('{1} :count answer stays saved.|[2,*] :count answers stay saved.', $responses, ['count' => $responses])];
            }

            $entries[] = $entry;
        }

        foreach ($this->removed('lessons') as $lesson) {
            /** @var Lesson $lesson */
            $completions = (int) $lesson->getAttribute('completions_count');
            $removesData = $removesData || $completions > 0;
            $entries[] = $this->entry('lesson', 'removed', $lesson->title, '', array_filter([
                $completions > 0 ? trans_choice('{1} :count completion is removed.|[2,*] :count completions are removed.', $completions, ['count' => $completions]) : null,
            ]));
        }

        foreach ($this->removed('blocks') as $block) {
            /** @var LessonBlock $block */
            $details = $this->reportDetails('lesson_block_id', $block->id);
            $removesData = $removesData || $details !== [];
            $entries[] = $this->entry('block', 'removed', $this->blockLabel($block->position, $block->type), $this->lessonTitle($block->lesson_id), $details);
        }

        foreach ($this->removed('questions') as $question) {
            /** @var Question $question */
            $responses = QuestionResponse::where('question_id', $question->id)->count();
            $details = [
                ...($responses > 0 ? [trans_choice('{1} :count answer is removed.|[2,*] :count answers are removed.', $responses, ['count' => $responses])] : []),
                ...$this->reportDetails('question_id', $question->id),
            ];
            $removesData = $removesData || $details !== [];
            $entries[] = $this->entry('question', 'removed', $this->questionLabel($question->prompt), $this->questionLocation($question->lesson_id), $details);
        }

        return new LearningPathUpdatePlan(
            pathChanges: $this->pathChanges,
            entries: $entries,
            reports: $this->reportLabels,
            skippedReports: $this->skippedReports,
            removesData: $removesData,
            basis: $this->basis($path, $daten),
        );
    }

    /**
     * Woran die Vorschau hängt: der Inhalt der Datei und der Stand des Pfades (#64).
     *
     * Ohne Zeitstempel und IDs, nur mit den Feldern, die eine Aktualisierung
     * überschreibt: Ein Speichern ohne Änderung soll keine neue Vorschau
     * erzwingen, jede inhaltliche Bearbeitung schon.
     *
     * @param  array<string, mixed>  $daten
     */
    protected function basis(LearningPath $path, array $daten): string
    {
        $fields = [
            'lessons' => ['title', 'source_reference', 'position'],
            'blocks' => ['lesson_id', 'type', 'content', 'position'],
            'questions' => ['lesson_id', 'type', 'prompt', 'explanation', 'source_reference', 'position'],
            'options' => ['question_id', 'label', 'is_correct', 'position'],
            'reports' => ['lesson_block_id', 'question_id', 'status', 'resolution_note'],
        ];

        $state = ['path' => Arr::only($path->getAttributes(), self::PATH_FIELDS)];

        foreach ($fields as $kind => $names) {
            $state[$kind] = $this->state[$kind]
                ->toBase()
                ->map(fn (Model $model): array => Arr::only($model->getAttributes(), $names))
                ->sortKeys()
                ->all();
        }

        $quiz = $this->state['quiz'];
        $state['quiz'] = $quiz === null ? null : [
            Arr::only($quiz->getAttributes(), ['title', 'description', 'pass_threshold']),
            $quiz->questions->pluck('content_key')->all(),
        ];

        return hash('sha256', json_encode([$daten, $state], JSON_THROW_ON_ERROR));
    }

    /**
     * Write the file into the path; the comparison ran right before.
     *
     * @param  array<string, mixed>  $daten
     */
    protected function apply(LearningPath $path, array $daten, User $admin): void
    {
        $removed = [
            'lessons' => $this->removed('lessons'),
            'blocks' => $this->removed('blocks'),
            'questions' => $this->removed('questions'),
            'options' => $this->removed('options'),
        ];
        $movedQuestions = $this->movedQuestions;
        $reportChanges = $this->reportChanges;

        $this->syncSources->handle($daten['sources'] ?? []);

        // Zuerst weg, was weg soll: Das gibt Fragenpositionen frei.
        $removed['questions']->each(fn (Model $question): ?bool => $question->delete());
        $removed['blocks']->each(fn (Model $block): ?bool => $block->delete());
        $removed['options']->each(fn (Model $option): ?bool => $option->delete());

        foreach ($movedQuestions as $question) {
            $question->forceFill(['position' => $question->position + self::QUESTION_POSITION_OFFSET])->save();
        }

        $this->walk($path, $daten, write: true);

        // Erst jetzt: Blöcke und Fragen, die die Datei an anderer Stelle führt,
        // hängen schon an ihrer neuen Lektion und gehen nicht mit.
        $removed['lessons']->each(fn (Model $lesson): ?bool => $lesson->delete());

        foreach ($reportChanges as $change) {
            $change['report']->update([
                'status' => $change['status'],
                'resolution_note' => $change['note'],
                'resolved_at' => now(),
                'resolved_by' => $admin->id,
            ]);
        }

        // Status und Freigabe ohne Zeitstempel, wie SetPathStatus: Ein
        // unveränderter Inhalt soll nicht als geändert gelten.
        LearningPath::withoutTimestamps(fn () => $path->forceFill([
            'status' => PathStatus::Draft,
            'review_status' => ReviewStatus::Unreviewed,
            'verified_at' => null,
            'verified_by' => null,
        ])->save());
    }

    protected function loadState(LearningPath $path): void
    {
        $lessons = Lesson::where('learning_path_id', $path->id)->withCount('completions')->with('blocks')->get();
        $questions = Question::where('learning_path_id', $path->id)
            ->orWhereIn('lesson_id', $lessons->modelKeys())
            ->with('options')
            ->get();
        $blocks = new Collection($lessons->flatMap(fn (Lesson $lesson) => $lesson->blocks)->all());
        $options = new Collection($questions->flatMap(fn (Question $question) => $question->options)->all());

        $reports = ProblemReport::query()
            ->whereIn('lesson_block_id', $blocks->modelKeys())
            ->orWhereIn('question_id', $questions->modelKeys())
            ->get();

        $this->state = [
            'lessons' => $lessons->keyBy('content_key'),
            'blocks' => $blocks->keyBy('content_key'),
            'questions' => $questions->keyBy('content_key'),
            'options' => $options->keyBy('content_key'),
            'reports' => $reports->keyBy('content_key'),
            'quiz' => Quiz::where('learning_path_id', $path->id)->where('kind', QuizKind::PathFinal)->with('questions')->first(),
        ];
    }

    /**
     * Go through the file once: compare (write false) or write (write true).
     *
     * @param  array<string, mixed>  $daten
     */
    protected function walk(LearningPath $path, array $daten, bool $write): void
    {
        $this->write = $write;
        $this->seen = ['lessons' => [], 'blocks' => [], 'questions' => [], 'options' => []];
        $this->pathChanges = [];
        $this->entries = [];
        $this->reportLabels = [];
        $this->reportChanges = [];
        $this->skippedReports = [];
        $this->movedQuestions = [];
        $this->changedQuestions = [];
        $this->poolKeys = [];
        $this->poolQuestions = [];

        $this->walkPath($path, $daten);

        foreach ($daten['lessons'] ?? [] as $lektionsDaten) {
            $this->walkLesson($path, $lektionsDaten);
        }

        foreach ($daten['questions'] ?? [] as $frageDaten) {
            $this->walkQuestion($path, null, $frageDaten, __('Question pool'), isPool: true);
        }

        if (isset($daten['quiz'])) {
            $this->walkQuiz($path, $daten['quiz']);
        }
    }

    /**
     * @param  array<string, mixed>  $daten
     */
    protected function walkPath(LearningPath $path, array $daten): void
    {
        $attributes = [
            'title' => $daten['title'],
            'summary' => $daten['summary'] ?? null,
            'objectives' => $daten['objectives'] ?? [],
            'difficulty' => $daten['difficulty'] ?? null,
            'estimated_minutes' => $daten['estimated_minutes'] ?? null,
            'pass_threshold' => $daten['pass_threshold'] ?? 80,
        ];

        $labels = [
            'title' => __('Title'),
            'summary' => __('Summary'),
            'objectives' => __('Objectives'),
            'difficulty' => __('Difficulty'),
            'estimated_minutes' => __('Estimated minutes'),
            'pass_threshold' => __('Pass threshold (%)'),
        ];

        $probe = $this->write ? $path : clone $path;
        $probe->fill($attributes);

        foreach (array_intersect(self::PATH_FIELDS, array_keys($probe->getDirty())) as $field) {
            $this->pathChanges[] = $labels[$field];
        }

        if ($this->write && $probe->isDirty()) {
            $probe->save();
        }
    }

    /**
     * @param  array<string, mixed>  $daten
     */
    protected function walkLesson(LearningPath $path, array $daten): void
    {
        [$lesson, $change] = $this->put('lessons', Lesson::class, $daten, [
            'learning_path_id' => $path->id,
            'title' => $daten['title'],
            'source_reference' => $daten['source_reference'] ?? null,
            'position' => (int) $daten['position'],
        ], ['title', 'source_reference']);

        if ($change !== null) {
            $this->entries[] = $this->entry('lesson', $change, (string) $daten['title'], '');
        }

        foreach ($daten['blocks'] ?? [] as $blockDaten) {
            [$block, $change] = $this->put('blocks', LessonBlock::class, $blockDaten, [
                'lesson_id' => $lesson?->id,
                'type' => $blockDaten['type'],
                'content' => $blockDaten['content'],
                'position' => (int) $blockDaten['position'],
            ], ['type', 'content']);

            $label = $this->blockLabel((int) $blockDaten['position'], LessonBlockType::from($blockDaten['type']));

            if ($change !== null) {
                $this->entries[] = $this->entry('block', $change, $label, (string) $daten['title']);
            }

            $this->compareReports($blockDaten['feedback'] ?? [], $block, 'lesson_block_id', $label);
        }

        foreach ($daten['questions'] ?? [] as $frageDaten) {
            $this->walkQuestion($path, $lesson, $frageDaten, (string) $daten['title'], isPool: false);
        }
    }

    /**
     * @param  array<string, mixed>  $daten
     */
    protected function walkQuestion(LearningPath $path, ?Lesson $lesson, array $daten, string $location, bool $isPool): void
    {
        [$question, $change] = $this->put('questions', Question::class, $daten, [
            'learning_path_id' => $path->id,
            'lesson_id' => $isPool ? null : $lesson?->id,
            'type' => $daten['type'],
            'prompt' => $daten['prompt'],
            'explanation' => $daten['explanation'],
            'source_reference' => $daten['source_reference'] ?? null,
            'position' => (int) $daten['position'],
        ], ['type', 'prompt', 'explanation', 'source_reference']);

        $optionsChanged = false;

        foreach ($daten['options'] ?? [] as $optionsDaten) {
            [, $optionChange] = $this->put('options', QuestionOption::class, $optionsDaten, [
                'question_id' => $question?->id,
                'label' => $optionsDaten['label'],
                'is_correct' => $optionsDaten['is_correct'] ?? false,
                'position' => (int) $optionsDaten['position'],
            ], ['label', 'is_correct', 'position']);

            $optionsChanged = $optionsChanged || $optionChange !== null;
        }

        // Eine entfernte Option ändert die Frage; die Option selbst taucht
        // in der Vorschau nicht einzeln auf.
        if ($question !== null && $question->exists && $change !== 'new') {
            $fileOptionKeys = array_filter(array_column($daten['options'] ?? [], 'key'), is_string(...));
            $optionsChanged = $optionsChanged || $this->state['options']
                ->filter(fn (QuestionOption $option): bool => $option->question_id === $question->id && ! in_array($option->content_key, $fileOptionKeys, true))
                ->isNotEmpty();
        }

        if ($optionsChanged && $change !== 'new') {
            $change = 'changed';
        }

        $label = $this->questionLabel((string) $daten['prompt']);

        if ($change !== null) {
            if ($change === 'changed' && $question !== null && ! $this->write) {
                $this->changedQuestions[count($this->entries)] = $question;
            }

            $this->entries[] = $this->entry('question', $change, $label, $location);
        }

        if ($isPool) {
            $this->poolKeys[(int) $daten['position']] = $daten['key'] ?? null;

            if ($question !== null && $this->write) {
                $this->poolQuestions[(int) $daten['position']] = $question;
            }
        }

        $this->compareReports($daten['feedback'] ?? [], $question, 'question_id', $label);
    }

    /**
     * @param  array<string, mixed>  $daten
     */
    protected function walkQuiz(LearningPath $path, array $daten): void
    {
        $quiz = $this->state['quiz'];
        $attributes = [
            'title' => $daten['title'],
            'description' => $daten['description'] ?? null,
            'pass_threshold' => $daten['pass_threshold'] ?? 80,
        ];

        if ($quiz === null) {
            $this->pathChanges[] = __('Final quiz');

            if (! $this->write) {
                return;
            }

            $quiz = new Quiz(['learning_path_id' => $path->id, 'kind' => QuizKind::PathFinal]);
            $quiz->status = PathStatus::Draft;
        }

        $probe = $this->write ? $quiz : clone $quiz;
        $probe->fill($attributes);

        $currentKeys = $quiz->exists ? $quiz->questions->pluck('content_key')->all() : [];
        $targetKeys = array_map(fn (mixed $position): ?string => $this->poolKeys[(int) $position] ?? null, $daten['question_positions'] ?? []);

        if ($quiz->exists && ($probe->isDirty() || $currentKeys !== $targetKeys)) {
            $this->pathChanges[] = __('Final quiz');
        }

        if (! $this->write) {
            return;
        }

        $quiz->save();

        $pivot = [];

        foreach ($daten['question_positions'] ?? [] as $index => $position) {
            $question = $this->poolQuestions[(int) $position] ?? null;

            if ($question === null) {
                throw new RuntimeException(
                    "Abschluss-Quiz von '{$path->slug}': question_position {$position} "
                    .'verweist auf keine Pool-Frage dieses Pfades.'
                );
            }

            $pivot[$question->id] = ['position' => $index + 1];
        }

        $quiz->questions()->sync($pivot);
    }

    /**
     * Match an entry by key, compare or write it.
     *
     * Im Vergleich wird eine Kopie befüllt, damit die geladenen Modelle für
     * das Schreiben unverändert bleiben. Eine Änderung nur an Position oder
     * Eltern heißt „verschoben“, eine an `$contentFields` „geändert“.
     *
     * @template TModel of Model
     *
     * @param  'lessons'|'blocks'|'questions'|'options'  $kind
     * @param  class-string<TModel>  $class
     * @param  array<string, mixed>  $daten
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $contentFields
     * @return array{0: TModel|null, 1: 'new'|'changed'|'moved'|null}
     */
    protected function put(string $kind, string $class, array $daten, array $attributes, array $contentFields): array
    {
        $key = isset($daten['key']) ? (string) $daten['key'] : null;

        /** @var TModel|null $model */
        $model = $key !== null ? $this->state[$kind]->get($key) : null;

        if ($model === null) {
            if (! $this->write) {
                return [null, 'new'];
            }

            /** @var TModel $created */
            $created = $class::create([...$attributes, ...($key !== null ? ['content_key' => $key] : [])]);

            return [$created, 'new'];
        }

        $this->seen[$kind][] = (string) $key;

        $probe = $this->write ? $model : clone $model;
        $probe->fill($attributes);
        $dirty = array_keys($probe->getDirty());

        $change = match (true) {
            array_intersect($dirty, $contentFields) !== [] => 'changed',
            $dirty !== [] => 'moved',
            default => null,
        };

        if ($model instanceof Question && ! $this->write && array_intersect($dirty, ['lesson_id', 'position']) !== []) {
            $this->movedQuestions[] = $model;
        }

        if ($this->write && $dirty !== []) {
            $probe->save();
        }

        return [$model, $change];
    }

    /**
     * Status changes for the reports at one entry (decision 8).
     *
     * @param  list<array<string, mixed>>  $feedback
     * @param  'lesson_block_id'|'question_id'  $owner
     */
    protected function compareReports(array $feedback, ?Model $entry, string $owner, string $entryLabel): void
    {
        if ($this->write) {
            return;
        }

        foreach ($feedback as $meldung) {
            $report = $this->state['reports']->get((string) $meldung['key']);
            $status = ReportStatus::from((string) $meldung['status']);
            $note = isset($meldung['resolution_note']) ? (string) $meldung['resolution_note'] : null;
            $label = __(':category at :entry', ['category' => ReportCategory::from((string) $meldung['category'])->label(), 'entry' => $entryLabel]);

            if ($report === null) {
                if ($status !== ReportStatus::Open) {
                    $this->skippedReports[] = ['label' => $label, 'reason' => __('The report is unknown.')];
                }

                continue;
            }

            if ($status === $report->status && ($status === ReportStatus::Open || $note === $report->resolution_note)) {
                continue;
            }

            if ($entry === null || $report->getAttribute($owner) !== $entry->getKey()) {
                $this->skippedReports[] = ['label' => $label, 'reason' => __('The report belongs to another entry.')];

                continue;
            }

            if ($report->status !== ReportStatus::Open) {
                $this->skippedReports[] = ['label' => $label, 'reason' => $status === ReportStatus::Open
                    ? __('A closed report is not reopened.')
                    : __('The report is already closed.')];

                continue;
            }

            $this->reportChanges[] = ['report' => $report, 'status' => $status, 'note' => $note];
            $this->reportLabels[] = ['label' => $label, 'status' => $status->label(), 'note' => $note];
        }
    }

    /**
     * Entries of the path that the file no longer lists.
     *
     * @param  'lessons'|'blocks'|'questions'|'options'  $kind
     * @return Collection<string, Lesson>|Collection<string, LessonBlock>|Collection<string, Question>|Collection<string, QuestionOption>
     */
    protected function removed(string $kind): Collection
    {
        // Nicht `except()`: Die Eloquent-Collection filtert dort nach der ID.
        return $this->state[$kind]->filter(fn (Model $model): bool => ! in_array($model->getAttribute('content_key'), $this->seen[$kind], true));
    }

    /**
     * @return list<string>
     */
    protected function reportDetails(string $owner, int $id): array
    {
        $reports = $this->state['reports']->where($owner, $id);

        if ($reports->isEmpty()) {
            return [];
        }

        $open = $reports->where('status', ReportStatus::Open)->count();

        return [trans_choice('{1} :count report is removed (:open open).|[2,*] :count reports are removed (:open open).', $reports->count(), ['count' => $reports->count(), 'open' => $open])];
    }

    /**
     * @param  array<int, string>  $details
     * @return array{kind: string, change: string, label: string, location: string, details: list<string>}
     */
    protected function entry(string $kind, string $change, string $label, string $location, array $details = []): array
    {
        return ['kind' => $kind, 'change' => $change, 'label' => $label, 'location' => $location, 'details' => array_values($details)];
    }

    protected function blockLabel(int $position, LessonBlockType $type): string
    {
        return __('Block :position (:type)', ['position' => $position, 'type' => $type->label()]);
    }

    protected function questionLabel(string $prompt): string
    {
        return Str::limit($prompt, 80);
    }

    protected function lessonTitle(?int $lessonId): string
    {
        return (string) $this->state['lessons']->firstWhere('id', $lessonId)?->title;
    }

    protected function questionLocation(?int $lessonId): string
    {
        return $lessonId === null ? __('Question pool') : $this->lessonTitle($lessonId);
    }
}
