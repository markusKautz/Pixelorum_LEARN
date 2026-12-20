<?php

use App\Actions\Content\ExportLearningPath;
use App\Actions\Content\ReorderToPosition;
use App\Actions\Content\SetPathStatus;
use App\Enums\FeedbackScope;
use App\Enums\PathStatus;
use App\Enums\ReviewStatus;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\Team;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    public LearningPath $learningPath;

    public string $newLessonTitle = '';

    public ?int $editingLessonId = null;

    public string $editingLessonTitle = '';

    public string $title = '';

    public string $summary = '';

    /** @var array<int, string> */
    public array $objectives = [];

    public string $difficulty = '';

    /** @var int|string|null */
    public $estimated_minutes = null;

    /** @var int|string */
    public $pass_threshold = 80;

    /** Meldungen erlaubt (#24); wirkt sofort, nicht erst mit „Speichern“. */
    public bool $feedbackEnabled = true;

    /**
     * Was einen erneuten Upload der exportierten Datei verhindern würde.
     *
     * @var list<string>
     */
    public array $exportWarnings = [];

    /** Ob der Pfad Meldungen hat (#25); gesetzt beim Öffnen des Exports. */
    public bool $exportHasReports = false;

    /** Welche Meldungen der Export mitnimmt (#25), siehe FeedbackScope. */
    public string $exportFeedback = 'open';

    /**
     * Der offene Reiter für Admins; die Route lässt nur lessons, groups und
     * settings zu. Trainer_innen sehen keine Reiter, nur ihre Gruppen.
     */
    #[Locked]
    public string $tab = 'lessons';

    public function mount(LearningPath $learningPath, string $tab = 'lessons'): void
    {
        $this->learningPath = $learningPath;
        $this->tab = $tab;
        $this->title = $learningPath->title;
        $this->summary = $learningPath->summary ?? '';
        $this->objectives = $learningPath->objectives;
        $this->difficulty = $learningPath->difficulty ?? '';
        $this->estimated_minutes = $learningPath->estimated_minutes;
        $this->pass_threshold = $learningPath->pass_threshold;
        $this->feedbackEnabled = $learningPath->feedback_enabled;
    }

    public function save(): void
    {
        Gate::authorize('update', $this->learningPath);

        $validated = $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'summary' => ['nullable', 'string', 'max:2000'],
            'objectives' => ['array'],
            'objectives.*' => ['nullable', 'string', 'max:500'],
            'difficulty' => ['nullable', 'string', Rule::in($this->difficultyOptions)],
            'estimated_minutes' => ['nullable', 'integer', 'min:1'],
            'pass_threshold' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $objectives = collect($validated['objectives'])
            ->map(fn (?string $objective) => trim($objective ?? ''))
            ->filter(fn (string $objective) => $objective !== '')
            ->values()
            ->all();

        $this->learningPath->update([
            'title' => $validated['title'],
            'summary' => $validated['summary'] === '' ? null : $validated['summary'],
            'objectives' => $objectives,
            'difficulty' => $validated['difficulty'] === '' ? null : $validated['difficulty'],
            'estimated_minutes' => $validated['estimated_minutes'] === null || $validated['estimated_minutes'] === ''
                ? null
                : (int) $validated['estimated_minutes'],
            'pass_threshold' => (int) $validated['pass_threshold'],
        ]);

        $this->objectives = $objectives;

        Flux::toast(variant: 'success', text: __('Learning path updated.'));
    }

    public function addObjective(): void
    {
        $this->objectives[] = '';
    }

    public function removeObjective(int $index): void
    {
        unset($this->objectives[$index]);

        $this->objectives = array_values($this->objectives);
    }

    public function sortObjectives(int $index, int $position): void
    {
        if (! array_key_exists($index, $this->objectives)) {
            return;
        }

        $moved = array_splice($this->objectives, $index, 1);

        array_splice($this->objectives, $position, 0, $moved);
    }

    public function publish(SetPathStatus $setPathStatus): void
    {
        Gate::authorize('publish', $this->learningPath);

        $setPathStatus->handle($this->learningPath, PathStatus::Published);

        $this->modal('publish-path')->close();

        Flux::toast(variant: 'success', text: __('Learning path published.'));
    }

    public function unpublish(SetPathStatus $setPathStatus): void
    {
        Gate::authorize('publish', $this->learningPath);

        $setPathStatus->handle($this->learningPath, PathStatus::Draft);

        $this->modal('unpublish-path')->close();

        Flux::toast(variant: 'success', text: __('Learning path unpublished.'));
    }

    public function deletePath(): void
    {
        Gate::authorize('delete', $this->learningPath);

        $this->learningPath->delete();

        $this->modal('delete-path')->close();

        Flux::toast(variant: 'success', text: __('Learning path deleted.'));

        $this->redirectRoute('admin.learning-paths.index', navigate: true);
    }

    public function createLesson(): void
    {
        Gate::authorize('update', $this->learningPath);

        $validated = $this->validate([
            'newLessonTitle' => ['required', 'string', 'max:255'],
        ]);

        $this->learningPath->lessons()->create([
            'title' => $validated['newLessonTitle'],
            'position' => ((int) $this->learningPath->lessons()->max('position')) + 1,
        ]);

        $this->reset('newLessonTitle');

        unset($this->lessons);

        Flux::toast(variant: 'success', text: __('Lesson created.'));
    }

    public function startRenamingLesson(int $lessonId): void
    {
        $lesson = $this->learningPath->lessons()->findOrFail($lessonId);

        $this->editingLessonId = $lesson->id;
        $this->editingLessonTitle = $lesson->title;
    }

    public function renameLesson(): void
    {
        Gate::authorize('update', $this->learningPath);

        $lesson = $this->learningPath->lessons()->findOrFail($this->editingLessonId);

        $validated = $this->validate([
            'editingLessonTitle' => ['required', 'string', 'max:255'],
        ]);

        $lesson->update(['title' => $validated['editingLessonTitle']]);

        $this->reset('editingLessonId', 'editingLessonTitle');

        unset($this->lessons);

        Flux::toast(variant: 'success', text: __('Lesson renamed.'));
    }

    public function cancelRenamingLesson(): void
    {
        $this->reset('editingLessonId', 'editingLessonTitle');
    }

    public function sortLessons(ReorderToPosition $reorderToPosition, int $lessonId, int $position): void
    {
        Gate::authorize('update', $this->learningPath);

        $lesson = $this->learningPath->lessons()->findOrFail($lessonId);

        $reorderToPosition->handle($this->learningPath->lessons(), $lesson, $position);

        unset($this->lessons);
    }

    /**
     * Löscht eine Lektion und setzt ihre Zwischen-Checks in den Fragen-Pool
     * um (Konzept d): `lesson_id` nullen und kollisionsfrei ans Pool-Ende
     * setzen — das bloße `SET NULL` der DB ließe die lektionsbezogene
     * Position im Pool kollidieren und machte den S6.1-Match-Schlüssel
     * (`learning_path_id` + `position` bei `lesson_id = null`) mehrdeutig.
     */
    public function deleteLesson(int $lessonId): void
    {
        Gate::authorize('update', $this->learningPath);

        $lesson = $this->learningPath->lessons()->findOrFail($lessonId);

        DB::transaction(function () use ($lesson) {
            $poolPosition = (int) Question::query()
                ->where('learning_path_id', $this->learningPath->id)
                ->whereNull('lesson_id')
                ->max('position');

            $lesson->questions()
                ->orderBy('position')
                ->get()
                ->each(function (Question $question) use (&$poolPosition) {
                    $question->update([
                        'lesson_id' => null,
                        'position' => ++$poolPosition,
                    ]);
                });

            $lesson->delete();
        });

        $this->modal("delete-lesson-{$lessonId}")->close();

        unset($this->lessons);

        Flux::toast(variant: 'success', text: __('Lesson deleted.'));
    }

    /**
     * Den Export anstoßen: ohne Warnungen und Meldungen direkt herunterladen (DEV-1, E3).
     *
     * Sonst öffnet sich erst ein Modal mit der Auswahl der Meldungen (#25)
     * und der Liste der Warnungen. Die Datei kommt dort trotzdem, weil sie
     * zuerst eine Sicherung ist; der Admin soll nur wissen, dass sie so nicht
     * wieder hochladbar wäre.
     */
    public function export(): void
    {
        Gate::authorize('view', $this->learningPath);

        unset($this->importProblems);

        $this->exportWarnings = $this->importProblems;
        $this->exportHasReports = ProblemReport::where('learning_path_id', $this->learningPath->id)->exists();
        $this->exportFeedback = FeedbackScope::Open->value;

        if ($this->exportWarnings === [] && ! $this->exportHasReports) {
            $this->redirectRoute('admin.learning-paths.export', ['learningPath' => $this->learningPath->slug]);

            return;
        }

        $this->modal('export-path')->show();
    }

    /**
     * Was ein erneutes Hochladen des exportierten Pfades verhindern würde (DEV-16).
     *
     * Dieselbe Liste wie die Export-Warnungen, aber dauerhaft sichtbar: Der
     * Admin sieht eine fehlende Quellenangabe beim Bearbeiten, nicht erst
     * beim Download. Ein Export je Request, für einen Pfad unkritisch.
     *
     * Eine frische Instanz, weil der Export Lektionen, Blöcke und Fragen
     * eager lädt: an der Property hingen die Relationen sonst im Snapshot und
     * würden bei jedem Request neu geladen.
     *
     * @return list<string>
     */
    #[Computed]
    public function importProblems(): array
    {
        $path = LearningPath::withTrashed()->findOrFail($this->learningPath->id);

        return app(ExportLearningPath::class)->handle($path)['warnings'];
    }

    /**
     * @return Collection<int, Lesson>
     */
    /**
     * Den Pfad einer Gruppe zuweisen oder die Zuweisung zurücknehmen (#9).
     *
     * Sofort wirksam wie „An Gruppen ausgeben“ im Quiz-Editor: die Zuweisung
     * ist keine Eigenschaft des Formulars, ein Validierungsfehler im Titel
     * soll sie nicht mit verwerfen.
     */
    public function toggleGroup(int $teamId): void
    {
        Gate::authorize('assign', $this->learningPath);

        $team = Team::query()
            ->groups()
            ->managedBy(Auth::user())
            ->findOrFail($teamId);

        $this->learningPath->teams()->toggle($team->id);

        unset($this->assignedTeamIds);

        Flux::toast(variant: 'success', text: __('Assignment updated.'));
    }

    /**
     * Meldungen der Teilnehmer_innen für diesen Pfad an- oder abschalten (#24).
     *
     * Sofort wirksam wie die Gruppen. Ohne Zeitstempel, weil der Schalter den
     * Ablauf steuert und nicht den Inhalt (`LearningPath::WORKFLOW_ATTRIBUTES`):
     * Er soll kein „seit Freigabe geändert“ auslösen.
     */
    public function updatedFeedbackEnabled(bool $value): void
    {
        Gate::authorize('update', $this->learningPath);

        LearningPath::withoutTimestamps(fn () => $this->learningPath->update([
            'feedback_enabled' => $value,
        ]));

        Flux::toast(variant: 'success', text: $value
            ? __('Learners can report problems again.')
            : __('Problem reports are switched off for this path.'));
    }

    /**
     * Den Pfad allen laufenden Gruppen zuweisen, die man betreut (E14).
     *
     * Archivierte Gruppen bekommen nichts Neues; bestehende Zuweisungen,
     * auch an archivierte, bleiben stehen.
     */
    public function assignAllGroups(): void
    {
        Gate::authorize('assign', $this->learningPath);

        $this->learningPath->teams()->syncWithoutDetaching(
            Team::query()->groups()->managedBy(Auth::user())->active()->pluck('id')->all(),
        );

        unset($this->assignedTeamIds);

        Flux::toast(variant: 'success', text: __('Assigned to all groups.'));
    }

    /**
     * Die Gruppen, denen dieser Pfad zugewiesen ist.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function assignedTeamIds(): array
    {
        return $this->learningPath->teams()->managedBy(Auth::user())->pluck('teams.id')->all();
    }

    /**
     * Die Gruppen, denen zugewiesen werden kann.
     *
     * @return Collection<int, Team>
     */
    #[Computed]
    public function assignableTeams(): Collection
    {
        return Team::query()
            ->groups()
            ->managedBy(Auth::user())
            ->withCount('apprentices')
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function lessons(): Collection
    {
        return $this->learningPath->lessons()
            ->withCount([
                'questions',
                // Meldungen zu Blöcken und Zwischen-Checks, zusammen das Badge (#24).
                'blockReports as open_block_reports_count' => fn ($query) => $query->open(),
                'questionReports as open_question_reports_count' => fn ($query) => $query->open(),
            ])
            ->get();
    }

    /**
     * Festes Werteset (Sprint-2-Entscheidung 4: Spalte bleibt freier String).
     * Es folgt bewusst dem Vokabular der Seed-Daten und der Factory, weil die
     * Seeds die Content-Quelle sind; ein abweichender Altwert bleibt wählbar,
     * damit der Formular-Roundtrip ihn nicht stillschweigend verwirft.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function difficultyOptions(): array
    {
        $options = ['einsteiger', 'fortgeschritten', 'experte'];

        $current = $this->learningPath->difficulty;

        if ($current !== null && ! in_array($current, $options, true)) {
            array_unshift($options, $current);
        }

        return $options;
    }

    public function render(): mixed
    {
        return $this->view()->title(Gate::allows('update', $this->learningPath) ? __('Edit :name', ['name' => $this->learningPath->title]) : $this->learningPath->title);
    }
}; ?>

<section class="w-full max-w-3xl space-y-8">
    <div>
        <flux:button
            variant="ghost"
            size="sm"
            icon="arrow-left"
            :href="route('admin.learning-paths.index')"
            wire:navigate
            data-test="back-to-paths-button"
        >
            {{ __('Learning paths') }}
        </flux:button>
    </div>

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ $learningPath->title }}</flux:heading>
            <div class="mt-2 flex items-center gap-2">
                <flux:badge size="sm" :color="$learningPath->status === PathStatus::Published ? 'green' : 'zinc'" data-test="path-status-badge">
                    {{ $learningPath->status->label() }}
                </flux:badge>
                <flux:badge
                    size="sm"
                    :color="$learningPath->review_status === ReviewStatus::Verified ? 'green' : ($learningPath->status === PathStatus::Published ? 'amber' : 'zinc')"
                >
                    {{ $learningPath->review_status->label() }}
                </flux:badge>
            </div>
        </div>

        @can('update', $learningPath)
        <div class="flex flex-wrap items-center gap-2">
            <flux:button
                variant="outline"
                icon="shield-check"
                :href="route('admin.learning-paths.review', $learningPath)"
                wire:navigate
                data-test="path-review-link"
            >
                {{ __('Verification') }}
            </flux:button>

            @if ($learningPath->status === PathStatus::Published)
                <flux:modal.trigger name="unpublish-path">
                    <flux:button variant="outline" icon="eye-slash" data-test="unpublish-button">{{ __('Unpublish') }}</flux:button>
                </flux:modal.trigger>
            @else
                <flux:modal.trigger name="publish-path">
                    <flux:button variant="primary" icon="eye" data-test="publish-button">{{ __('Publish') }}</flux:button>
                </flux:modal.trigger>
            @endif

            <flux:tooltip :content="__('Export')">
                <flux:button variant="ghost" icon="arrow-down-tray" wire:click="export" data-test="export-path-button" />
            </flux:tooltip>

            <flux:modal.trigger name="update-learning-path">
                <flux:tooltip :content="__('Upload an update')">
                    <flux:button variant="ghost" icon="arrow-up-tray" data-test="update-path-button" />
                </flux:tooltip>
            </flux:modal.trigger>
        </div>
        @endcan
    </div>

    @can('update', $learningPath)
        @if ($this->importProblems !== [])
            {{-- Kurz gehalten: die Einzelheiten klappen auf, damit eine lange
                 Liste nicht die ganze Seite nach unten schiebt. --}}
            <flux:callout variant="warning" icon="exclamation-triangle" data-test="import-problems">
                <flux:callout.heading>{{ __('This learning path cannot be uploaded again as it is') }}</flux:callout.heading>
                <flux:callout.text>
                    <details>
                        <summary class="cursor-pointer" data-test="import-problems-toggle">
                            {{ trans_choice('{1} Show :count problem|[2,*] Show :count problems', count($this->importProblems), ['count' => count($this->importProblems)]) }}
                        </summary>
                        <ul class="mt-2 list-disc space-y-1 ps-5">
                            @foreach ($this->importProblems as $problem)
                                <li wire:key="import-problem-{{ $loop->index }}" class="break-words">{{ $problem }}</li>
                            @endforeach
                        </ul>
                    </details>
                </flux:callout.text>
            </flux:callout>
        @endif

        @if ($learningPath->status === PathStatus::Published && $this->assignedTeamIds === [])
            {{-- E17: sichtbar geschaltet, aber ohne Gruppe sieht ihn niemand. --}}
            <flux:callout color="amber" icon="exclamation-triangle" data-test="path-no-group-hint">
                <flux:callout.text>
                    {{ __('This path is visible but not assigned to any group, so nobody sees it.') }}
                </flux:callout.text>
            </flux:callout>
        @endif

        {{-- Dieselben Reiter wie bei Quizzen und Gruppen, jeder mit eigener Adresse. --}}
        <div class="overflow-x-auto border-b border-zinc-200 dark:border-zinc-700">
            <flux:navbar aria-label="{{ __('Learning path') }}" data-test="path-tabs">
                <flux:navbar.item icon="book-open" :href="route('admin.learning-paths.edit', ['learningPath' => $learningPath])" :current="$tab === 'lessons'" :badge="$this->lessons->count()" wire:navigate>{{ __('Lessons') }}</flux:navbar.item>
                <flux:navbar.item icon="user-group" :href="route('admin.learning-paths.edit', ['learningPath' => $learningPath, 'tab' => 'groups'])" :current="$tab === 'groups'" :badge="count($this->assignedTeamIds)" wire:navigate>{{ __('Groups') }}</flux:navbar.item>
                <flux:navbar.item icon="cog-6-tooth" :href="route('admin.learning-paths.edit', ['learningPath' => $learningPath, 'tab' => 'settings'])" :current="$tab === 'settings'" wire:navigate>{{ __('Settings') }}</flux:navbar.item>
            </flux:navbar>
        </div>
    @else
        @if (filled($learningPath->summary))
            <flux:text data-test="path-summary">{{ $learningPath->summary }}</flux:text>
        @endif

        @if ($learningPath->objectives !== [])
            <div class="space-y-2">
                <flux:heading size="lg">{{ __('Objectives') }}</flux:heading>
                <ul class="list-disc space-y-1 ps-5 text-sm text-zinc-600 dark:text-zinc-300">
                    @foreach ($learningPath->objectives as $objective)
                        <li wire:key="objective-text-{{ $loop->index }}">{{ $objective }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endcan

    {{-- Gruppen (#9): sichtbar ist der Pfad nur für zugewiesene Gruppen (E12).
         Trainer_innen sehen nur diesen Teil, mit ihren Gruppen. --}}
    @if ($tab === 'groups' || ! auth()->user()->can('update', $learningPath))
        <div class="space-y-3" data-test="path-groups-section">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading size="lg">{{ __('Groups') }}</flux:heading>
                    <flux:subheading>
                        {{ auth()->user()->can('admin') ? __('Only the groups assigned here see this path once it is visible. Progress of a removed group is kept and returns when you assign it again.') : __('Your groups. Progress of a removed group is kept and returns when you assign it again.') }}
                    </flux:subheading>
                </div>

                <flux:button size="sm" icon="user-group" wire:click="assignAllGroups" data-test="path-assign-all-groups">
                    {{ auth()->user()->can('admin') ? __('Assign to all groups') : __('Assign to all my groups') }}
                </flux:button>
            </div>

            <div class="space-y-2">
                <flux:text class="text-sm" data-test="path-groups-count">
                    {{ __(':assigned of :total groups assigned', ['assigned' => count($this->assignedTeamIds), 'total' => $this->assignableTeams->count()]) }}
                </flux:text>

                @forelse ($this->assignableTeams as $team)
                    @php($isAssigned = in_array($team->id, $this->assignedTeamIds, true))

                    <div
                        wire:key="path-team-{{ $team->id }}"
                        class="flex items-center gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700"
                        data-test="path-group-row"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium text-zinc-800 dark:text-white">{{ $team->name }}</p>
                            <div class="mt-1 flex flex-wrap items-center gap-1">
                                <flux:badge size="sm" color="zinc">
                                    {{ trans_choice('{1} :count apprentice|[2,*] :count apprentices', $team->apprentices_count, ['count' => $team->apprentices_count]) }}
                                </flux:badge>
                                @if ($team->isArchived())
                                    <flux:badge size="sm" color="zinc">{{ __('archived') }}</flux:badge>
                                @endif
                                @if ($isAssigned)
                                    <flux:badge size="sm" color="green" icon="check">{{ __('Assigned') }}</flux:badge>
                                @endif
                            </div>
                        </div>

                        <flux:button
                            :variant="$isAssigned ? 'ghost' : 'filled'"
                            size="sm"
                            :icon="$isAssigned ? 'x-mark' : 'plus'"
                            wire:click="toggleGroup({{ $team->id }})"
                            data-test="path-group-toggle"
                        >
                            {{ $isAssigned ? __('Remove') : __('Assign') }}
                        </flux:button>
                    </div>
                @empty
                    <flux:text class="py-4 text-center text-zinc-500 dark:text-zinc-400">
                        {{ __('No groups yet.') }}
                    </flux:text>
                @endforelse
            </div>
        </div>
    @endif

    @can('update', $learningPath)
        @if ($tab === 'settings')
            <form id="path-form" wire:submit="save" class="space-y-6" data-test="path-form">
                <flux:input wire:model="title" :label="__('Title')" required data-test="path-title-input" />

                {{-- Nur lesbar (#44): Der Slug steht in jedem geteilten Link und in der
                     Content-JSON. Er entsteht beim Anlegen oder Import und bleibt danach fest. --}}
                <flux:input
                    :value="$learningPath->slug"
                    :label="__('Slug')"
                    :description="__('Part of the link and of the content file. It is set when the path is created and cannot be changed.')"
                    readonly
                    data-test="path-slug"
                />

                <flux:textarea wire:model="summary" :label="__('Summary')" rows="3" data-test="path-summary-input" />

                <flux:field>
                    <flux:label>{{ __('Objectives') }}</flux:label>

                    <div class="space-y-2" wire:sort="sortObjectives">
                        @foreach ($objectives as $index => $objective)
                            <div
                                class="flex items-center gap-3 rounded-lg border border-zinc-200 bg-white p-3 dark:border-zinc-700 dark:bg-zinc-900"
                                wire:key="objective-{{ $index }}"
                                wire:sort:item="{{ $index }}"
                                data-test="objective-row"
                            >
                                <div wire:sort:handle class="cursor-grab">
                                    <flux:icon name="bars-3" variant="mini" class="text-zinc-400" />
                                </div>
                                <div class="flex-1">
                                    {{-- class:input trifft das Input-Element selbst (class ginge an den Wrapper);
                                         randlos + transparent, damit es in die Karte übergeht statt einen zweiten
                                         Rahmen zu ziehen. ! nötig, weil Tailwind v4 nach CSS-Reihenfolge sortiert. --}}
                                    <flux:input
                                        wire:model="objectives.{{ $index }}"
                                        class:input="border-transparent! bg-transparent! shadow-none! dark:bg-transparent!"
                                        data-test="objective-input"
                                    />
                                </div>
                                <flux:button variant="ghost" size="sm" icon="x-mark" wire:click="removeObjective({{ $index }})" data-test="objective-remove" />
                            </div>
                        @endforeach
                    </div>

                    <flux:error name="objectives.*" />

                    <flux:button variant="subtle" size="sm" icon="plus" wire:click="addObjective" data-test="objective-add">
                        {{ __('Add objective') }}
                    </flux:button>
                </flux:field>

                <div class="grid gap-6 sm:grid-cols-3">
                    <flux:select wire:model="difficulty" :label="__('Difficulty')" data-test="path-difficulty-select">
                        <flux:select.option value="">{{ __('Not specified') }}</flux:select.option>
                        @foreach ($this->difficultyOptions as $option)
                            <flux:select.option value="{{ $option }}">{{ ucfirst($option) }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input wire:model="estimated_minutes" type="number" min="1" :label="__('Estimated minutes')" data-test="path-minutes-input" />

                    <flux:input wire:model="pass_threshold" type="number" min="1" max="100" :label="__('Pass threshold (%)')" required data-test="path-threshold-input" />
                </div>

                <flux:button variant="primary" icon="save" type="submit" data-test="path-save-button">{{ __('Save') }}</flux:button>
            </form>

            <flux:separator />

            <flux:switch
                wire:model.live="feedbackEnabled"
                :label="__('Learners can report problems')"
                :description="__('An icon next to every block and question lets learners report errors. Reports are anonymous.')"
                data-test="path-feedback-switch"
            />

            <flux:separator />

            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <flux:heading size="lg">{{ __('Delete learning path') }}</flux:heading>
                    <flux:subheading>{{ __('The path moves to the trash of the list, where you can restore it.') }}</flux:subheading>
                </div>

                <flux:modal.trigger name="delete-path">
                    <flux:button variant="danger" icon="trash" data-test="delete-path-button">{{ __('Delete learning path') }}</flux:button>
                </flux:modal.trigger>
            </div>
        @elseif ($tab === 'lessons')
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Lessons') }}</flux:heading>
                    <flux:subheading>{{ __('The lessons of this path in reading order.') }}</flux:subheading>
                </div>

                <div class="space-y-2" wire:sort="sortLessons">
                    @forelse ($this->lessons as $lesson)
                        <div
                            wire:key="lesson-{{ $lesson->id }}"
                            wire:sort:item="{{ $lesson->id }}"
                            class="flex items-center gap-3 rounded-lg border border-zinc-200 bg-white p-3 dark:border-zinc-700 dark:bg-zinc-900"
                            data-test="lesson-row"
                        >
                            <div wire:sort:handle class="cursor-grab">
                                <flux:icon name="bars-3" variant="mini" class="text-zinc-400" />
                            </div>

                            @if ($editingLessonId === $lesson->id)
                                <form wire:submit="renameLesson" class="flex flex-1 items-center gap-2">
                                    <div class="flex-1">
                                        <flux:input wire:model="editingLessonTitle" size="sm" autofocus data-test="lesson-rename-input" />
                                    </div>
                                    <flux:button variant="primary" size="sm" type="submit" data-test="lesson-rename-save">{{ __('Save') }}</flux:button>
                                    <flux:button variant="ghost" size="sm" wire:click="cancelRenamingLesson">{{ __('Cancel') }}</flux:button>
                                </form>
                            @else
                                <div class="flex flex-1 items-center gap-2">
                                    <span class="font-medium">{{ $lesson->title }}</span>
                                    @if ($lesson->questions_count > 0)
                                        <flux:badge size="sm" color="zinc">
                                            {{ trans_choice('{1} :count check question|[2,*] :count check questions', $lesson->questions_count, ['count' => $lesson->questions_count]) }}
                                        </flux:badge>
                                    @endif
                                    @php($lessonReports = $lesson->open_block_reports_count + $lesson->open_question_reports_count)
                                    @if ($lessonReports > 0)
                                        <flux:badge size="sm" color="red" icon="flag" data-test="lesson-reports-badge">
                                            {{ trans_choice('{1} :count report|[2,*] :count reports', $lessonReports, ['count' => $lessonReports]) }}
                                        </flux:badge>
                                    @endif
                                </div>

                                <div class="flex items-center gap-1">
                                    <flux:tooltip :content="__('Rename lesson')">
                                        <flux:button
                                            variant="ghost"
                                            size="sm"
                                            icon="pencil"
                                            wire:click="startRenamingLesson({{ $lesson->id }})"
                                            data-test="lesson-rename-button"
                                        />
                                    </flux:tooltip>

                                    <flux:tooltip :content="__('Edit blocks')">
                                        <flux:button
                                            variant="ghost"
                                            size="sm"
                                            icon="rectangle-stack"
                                            :href="route('admin.lessons.edit', ['learningPath' => $learningPath, 'lesson' => $lesson])"
                                            wire:navigate
                                            data-test="lesson-blocks-button"
                                        />
                                    </flux:tooltip>

                                    <flux:modal.trigger :name="'delete-lesson-'.$lesson->id">
                                        <flux:tooltip :content="__('Delete lesson')">
                                            <flux:button
                                                variant="ghost"
                                                size="sm"
                                                icon="trash"
                                                data-test="lesson-delete-button"
                                            />
                                        </flux:tooltip>
                                    </flux:modal.trigger>
                                </div>
                            @endif
                        </div>
                    @empty
                        <flux:text class="py-4 text-center text-zinc-500 dark:text-zinc-400">
                            {{ __('No lessons yet.') }}
                        </flux:text>
                    @endforelse
                </div>

                <form wire:submit="createLesson" class="flex items-start gap-2">
                    <div class="flex-1">
                        <flux:input wire:model="newLessonTitle" :placeholder="__('Title of the new lesson')" data-test="new-lesson-title" />
                    </div>
                    <flux:button variant="primary" type="submit" icon="plus" data-test="create-lesson-button">
                        {{ __('Add lesson') }}
                    </flux:button>
                </form>
            </div>

            @foreach ($this->lessons as $lesson)
                <flux:modal wire:key="delete-lesson-modal-{{ $lesson->id }}" :name="'delete-lesson-'.$lesson->id" focusable class="max-w-lg">
                    <form wire:submit="deleteLesson({{ $lesson->id }})" class="space-y-6">
                        <div>
                            <flux:heading size="lg">{{ __('Delete lesson') }}</flux:heading>
                            <flux:subheading>
                                {{ __('Are you sure you want to delete the lesson ":title"? Its content blocks are deleted permanently.', ['title' => $lesson->title]) }}
                                @if ($lesson->questions_count > 0)
                                    {{ trans_choice('{1} Its :count check question moves to the question pool.|[2,*] Its :count check questions move to the question pool.', $lesson->questions_count, ['count' => $lesson->questions_count]) }}
                                @endif
                            </flux:subheading>
                        </div>

                        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                            <flux:modal.close>
                                <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                            </flux:modal.close>
                            <flux:button variant="danger" type="submit" data-test="delete-lesson-confirm">
                                {{ __('Delete lesson') }}
                            </flux:button>
                        </div>
                    </form>
                </flux:modal>
            @endforeach
        @endif

        <flux:modal name="publish-path" focusable class="max-w-lg">
            <form wire:submit="publish" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Publish learning path') }}</flux:heading>
                    <flux:subheading>{{ __('Do you want to publish ":title"?', ['title' => $learningPath->title]) }}</flux:subheading>
                </div>

                @if ($learningPath->review_status !== ReviewStatus::Verified)
                    <flux:callout variant="warning" icon="exclamation-triangle" data-test="publish-unverified-warning">
                        <flux:callout.text>
                            {{ __('This path has not been verified against its sources yet. It stays hidden from apprentices until it is verified.') }}
                        </flux:callout.text>
                    </flux:callout>
                @endif

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" type="submit" data-test="publish-confirm">{{ __('Publish') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="unpublish-path" focusable class="max-w-lg">
            <form wire:submit="unpublish" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Unpublish learning path') }}</flux:heading>
                    <flux:subheading>
                        {{ __('The path disappears from the apprentice view until it is published again.') }}
                    </flux:subheading>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" type="submit" data-test="unpublish-confirm">{{ __('Unpublish') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <livewire:pages::admin.learning-paths.update-path-modal :learning-path="$learningPath" />

        <x-admin.export-path-modal
            :slug="$learningPath->slug"
            :warnings="$exportWarnings"
            :has-reports="$exportHasReports"
            :feedback="$exportFeedback"
        />

        <flux:modal name="delete-path" focusable class="max-w-lg">
            <form wire:submit="deletePath" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Delete learning path') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Are you sure you want to delete ":title"? The path disappears from the apprentice view; its lessons and quizzes remain attached to it.', ['title' => $learningPath->title]) }}
                    </flux:subheading>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" type="submit" data-test="delete-path-confirm">
                        {{ __('Delete learning path') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>
    @endcan
</section>
