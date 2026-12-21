<?php

use App\Actions\Analytics\GroupProgressReport;
use App\Data\Analytics\GroupSummary;
use App\Enums\PathStatus;
use App\Enums\ReviewStatus;
use App\Models\LearningPath;
use App\Models\ProblemReport;
use App\Models\Team;
use App\Models\TeamInvitation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public function mount(): void
    {
        Gate::authorize('manage-groups');
    }

    /**
     * Der Überblick über die **laufenden** Gruppen aus einer
     * Sammelabfrage (Entscheidung 9) — je Gruppe einzeln zu rechnen wäre N+1.
     *
     * `active()` ist hier nicht Kosmetik (S5.7.2): eine abgeschlossene Gruppe
     * bleibt für immer in der Datenbank und verfälschte jede gruppenübergreifende
     * Zahl. Die Auswertung *einer* Gruppe zeigt archivierte weiterhin.
     *
     * @return Collection<int, GroupSummary>
     */
    #[Computed]
    public function summaries(): Collection
    {
        return app(GroupProgressReport::class)->summarize($this->teams);
    }

    /**
     * Die laufenden Gruppen, die man betreut, nach Namen.
     *
     * @return EloquentCollection<int, Team>
     */
    #[Computed]
    public function teams(): EloquentCollection
    {
        return Team::query()->groups()->managedBy(Auth::user())->active()->orderBy('name')->get();
    }

    /**
     * Was gerade zu tun ist, jeweils mit dem Ort, an dem man es erledigt.
     * Alles wird aus vorhandenen Daten berechnet; das Dashboard erfasst nichts.
     *
     * @return list<array{key: string, icon: string, title: string, items: list<array{label: string, url: string}>, more: int, moreUrl: string|null}>
     */
    #[Computed]
    public function todos(): array
    {
        $todos = [];

        if (Gate::allows('admin')) {
            // Nur Meldungen zu Pfaden außerhalb des Papierkorbs: Nur die zeigt der
            // Filter der Pfadliste. Nach dem Wiederherstellen zählen sie wieder (#99).
            $openReports = ProblemReport::query()->open()
                ->whereHas('learningPath', fn (Builder $query) => $query->withoutTrashed())
                ->count();

            if ($openReports > 0) {
                $todos[] = $this->todo('reports', 'flag', trans_choice('{1} :count open report from apprentices|[2,*] :count open reports from apprentices', $openReports, ['count' => $openReports]), [
                    ['label' => __('Show the paths with open reports'), 'url' => route('admin.learning-paths.index', ['reports' => 1])],
                ]);
            }

            $this->addQuestionReportsTodo($todos);

            $published = fn (): Builder => LearningPath::query()->where('status', PathStatus::Published)->orderBy('position');

            $this->addPathTodo($todos, 'paths-unverified', 'shield-exclamation', __('Visible, but not verified, so apprentices do not see them yet'),
                $published()->where('review_status', '!=', ReviewStatus::Verified)->get(), fn (LearningPath $path): string => route('admin.learning-paths.review', ['learningPath' => $path]));

            $this->addPathTodo($todos, 'paths-changed', 'pencil-square', __('Changed since verification'),
                LearningPath::query()->where('review_status', ReviewStatus::Verified)->withContentTimestamps()->orderBy('position')->get()
                    ->filter(fn (LearningPath $path): bool => $path->changedSinceVerification())->values(),
                fn (LearningPath $path): string => route('admin.learning-paths.review', ['learningPath' => $path]));
        }

        $teamIds = $this->teams->modelKeys();

        $expiring = TeamInvitation::query()
            ->pending()
            ->whereIn('team_id', $teamIds)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays(self::EXPIRING_DAYS))
            ->get()
            ->countBy('team_id');

        if ($expiring->isNotEmpty()) {
            $todos[] = $this->todo('invitations-expiring', 'clock', __('Invitations that expire within :days days', ['days' => self::EXPIRING_DAYS]),
                $this->perTeam($expiring, fn (Team $team): string => route('admin.groups.show', $team)));
        }

        // Abgelaufen und nie angenommen, ohne dass die Person neu eingeladen wurde.
        $expired = TeamInvitation::query()
            ->whereIn('team_id', $teamIds)
            ->whereNull('accepted_at')
            ->whereBetween('expires_at', [now()->subDays(self::EXPIRED_DAYS), now()])
            ->whereNotExists(fn ($query) => $query->from('team_invitations as later')
                ->whereColumn('later.team_id', 'team_invitations.team_id')
                ->whereColumn('later.email', 'team_invitations.email')
                ->whereColumn('later.id', '!=', 'team_invitations.id')
                ->where(fn ($query) => $query->whereNotNull('later.accepted_at')->orWhere('later.expires_at', '>', now())->orWhereNull('later.expires_at')))
            ->get()
            ->countBy('team_id');

        if ($expired->isNotEmpty()) {
            $todos[] = $this->todo('invitations-expired', 'envelope', __('Invitations that expired in the last :days days without anyone joining', ['days' => self::EXPIRED_DAYS]),
                $this->perTeam($expired, fn (Team $team): string => route('admin.groups.show', $team)));
        }

        $inactive = $this->summaries->filter(fn (GroupSummary $summary): bool => $summary->inactiveCount > 0)
            ->mapWithKeys(fn (GroupSummary $summary): array => [$summary->teamId => $summary->inactiveCount]);

        if ($inactive->isNotEmpty()) {
            $todos[] = $this->todo('inactive', 'moon', __('Inactive apprentices, by the threshold of each group'),
                $this->perTeam($inactive, fn (Team $team): string => route('admin.groups.analytics', $team)));
        }

        return $todos;
    }

    /** Ab wann eine offene Einladung als „läuft bald ab“ gilt. */
    private const int EXPIRING_DAYS = 3;

    /** Wie lange eine abgelaufene Einladung als Aufgabe stehen bleibt. */
    private const int EXPIRED_DAYS = 14;

    /** So viele Einträge zeigt ein Punkt, der Rest steht als Zahl da. */
    private const int ITEMS_SHOWN = 5;

    /**
     * @param  list<array{label: string, url: string}>  $items
     * @return array{key: string, icon: string, title: string, items: list<array{label: string, url: string}>, more: int, moreUrl: string|null}
     */
    private function todo(string $key, string $icon, string $title, array $items, ?string $moreUrl = null): array
    {
        return [
            'key' => $key,
            'icon' => $icon,
            'title' => $title,
            'items' => array_slice($items, 0, self::ITEMS_SHOWN),
            'more' => max(0, count($items) - self::ITEMS_SHOWN),
            'moreUrl' => $moreUrl,
        ];
    }

    /**
     * Meldungen zu Fragen ohne Lernpfad, etwa aus freien Quizzen. Sie stehen in
     * keiner Pfadliste und werden an der Frage bearbeitet (#99).
     *
     * @param  list<array{key: string, icon: string, title: string, items: list<array{label: string, url: string}>, more: int, moreUrl: string|null}>  $todos
     */
    private function addQuestionReportsTodo(array &$todos): void
    {
        $reports = ProblemReport::query()->open()
            ->whereNull('learning_path_id')
            ->whereHas('question')
            ->with('question:id,prompt')
            ->orderBy('question_id')
            ->get();

        if ($reports->isEmpty()) {
            return;
        }

        $todos[] = $this->todo('question-reports', 'flag', trans_choice('{1} :count open report on questions without a path|[2,*] :count open reports on questions without a path', $reports->count(), ['count' => $reports->count()]),
            $reports->unique('question_id')->map(fn (ProblemReport $report): array => [
                'label' => Str::limit($report->question->prompt, 80),
                'url' => route('admin.questions.edit', ['question' => $report->question]),
            ])->values()->all(),
            // Die Fragenliste zeigt dann alle Fragen mit offenen Meldungen (#104).
            route('admin.questions.index', ['reports' => 1]));
    }

    /**
     * @param  list<array{key: string, icon: string, title: string, items: list<array{label: string, url: string}>, more: int, moreUrl: string|null}>  $todos
     * @param  Collection<int, LearningPath>  $paths
     * @param  Closure(LearningPath): string  $url
     */
    private function addPathTodo(array &$todos, string $key, string $icon, string $title, Collection $paths, Closure $url): void
    {
        if ($paths->isEmpty()) {
            return;
        }

        $todos[] = $this->todo($key, $icon, $title, $paths->map(fn (LearningPath $path): array => ['label' => $path->title, 'url' => $url($path)])->values()->all());
    }

    /**
     * Ein Eintrag je Gruppe: „Gruppenname: Anzahl“.
     *
     * @param  Collection<int, int>  $counts
     * @param  Closure(Team): string  $url
     * @return list<array{label: string, url: string}>
     */
    private function perTeam(Collection $counts, Closure $url): array
    {
        return $this->teams
            ->filter(fn (Team $team): bool => $counts->has($team->id))
            ->map(fn (Team $team): array => ['label' => $team->name.': '.$counts[$team->id], 'url' => $url($team)])
            ->values()
            ->all();
    }

    /**
     * Wie viele Teilnehmer_innen in den letzten
     * {@see GroupProgressReport::ACTIVE_WINDOW_DAYS} Tagen etwas getan haben.
     *
     * Eine **Flussgröße** und damit die einzige Form, die über mehrere
     * Gruppen trägt: eine fertige Gruppe trägt null bei statt 100 % (Ø) oder
     * lauter Karteileichen (Inaktive) und fällt von selbst heraus. Fällt die
     * Zahl deutlich, ist etwas los — Ferien, Prüfungswoche, kaputter Login.
     */
    #[Computed]
    public function activeCount(): int
    {
        return (int) $this->summaries->sum(fn (GroupSummary $summary): int => $summary->activeRecentlyCount);
    }

    /**
     * Der Anteil der aktiven Teilnehmer_innen, damit die Karte ohne Kopfrechnen
     * lesbar ist.
     */
    #[Computed]
    public function activePercent(): int
    {
        return $this->learnerCount === 0
            ? 0
            : intdiv($this->activeCount * 100, $this->learnerCount);
    }

    #[Computed]
    public function learnerCount(): int
    {
        return (int) $this->summaries->sum(fn (GroupSummary $summary): int => $summary->memberCount);
    }

    public function render(): mixed
    {
        return $this->view()->title(__('Dashboard'));
    }
}; ?>

<section class="w-full max-w-5xl space-y-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl">
                {{ __('Hi :name!', ['name' => auth()->user()->name]) }}
            </flux:heading>
            <flux:subheading>{{ __('This is where your cohort stands.') }}</flux:subheading>
        </div>

        {{-- Die einzige Zahl über alle Gruppen: eine Flussgröße, die über
             Gruppen hinweg trägt (S5.7.2). Alles andere steht je Gruppe unten. --}}
        <div class="min-w-56 space-y-1" data-test="cohort-active">
            <flux:text class="text-sm">{{ __('Active this week') }}</flux:text>
            <div class="flex items-baseline gap-2">
                <flux:heading size="xl">{{ $this->activeCount }}</flux:heading>
                <flux:text class="text-sm" data-test="cohort-active-share">
                    {{ __('of :total · :percent %', [
                        'total' => $this->learnerCount,
                        'percent' => $this->activePercent,
                    ]) }}
                </flux:text>
            </div>
            <flux:progress :value="$this->activePercent" />
        </div>
    </div>

    <div class="space-y-4" data-test="dashboard-todos">
        <flux:heading size="lg">{{ __('To do') }}</flux:heading>

        @forelse ($this->todos as $todo)
            <flux:card class="space-y-2" wire:key="todo-{{ $todo['key'] }}" data-test="todo-{{ $todo['key'] }}">
                <div class="flex items-center gap-2">
                    <flux:icon :name="$todo['icon']" variant="mini" class="text-amber-500" />
                    <flux:heading>{{ $todo['title'] }}</flux:heading>
                </div>

                <ul class="space-y-1 ps-7 text-sm">
                    @foreach ($todo['items'] as $item)
                        <li wire:key="todo-{{ $todo['key'] }}-{{ $loop->index }}">
                            <a href="{{ $item['url'] }}" wire:navigate class="text-zinc-700 underline decoration-zinc-300 underline-offset-2 hover:decoration-zinc-700 dark:text-zinc-200 dark:decoration-zinc-600 dark:hover:decoration-zinc-200">{{ $item['label'] }}</a>
                        </li>
                    @endforeach
                    @if ($todo['more'] > 0)
                        <li class="text-zinc-500 dark:text-zinc-400">
                            @if ($todo['moreUrl'] !== null)
                                <a href="{{ $todo['moreUrl'] }}" wire:navigate class="underline decoration-zinc-300 underline-offset-2 hover:decoration-zinc-700 dark:decoration-zinc-600 dark:hover:decoration-zinc-200">{{ __('and :count more', ['count' => $todo['more']]) }}</a>
                            @else
                                {{ __('and :count more', ['count' => $todo['more']]) }}
                            @endif
                        </li>
                    @endif
                </ul>
            </flux:card>
        @empty
            <flux:callout variant="success" icon="check-circle" data-test="todos-done">
                <flux:callout.text>{{ __('All done. Nothing needs your attention right now.') }}</flux:callout.text>
            </flux:callout>
        @endforelse
    </div>

    <div class="space-y-4">
        <flux:heading size="lg">{{ __('Your groups') }}</flux:heading>

        @php($summaries = $this->summaries->keyBy('teamId'))
        <flux:table data-test="dashboard-groups">
            <flux:table.columns>
                <flux:table.column>{{ __('Group') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Apprentices') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Active this week') }}</flux:table.column>
                <flux:table.column>{{ __('Average reading progress') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Inactive') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Paths completed') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->teams as $team)
                    @php($summary = $summaries->get($team->id))
                    <flux:table.row :key="'group-'.$team->id" data-test="dashboard-group-row">
                        <flux:table.cell variant="strong">
                            <a href="{{ route('admin.groups.analytics', $team) }}" wire:navigate class="hover:underline">{{ $team->name }}</a>
                        </flux:table.cell>
                        <flux:table.cell align="end">{{ $summary?->memberCount ?? 0 }}</flux:table.cell>
                        <flux:table.cell align="end">{{ $summary?->activeRecentlyCount ?? 0 }}</flux:table.cell>
                        <flux:table.cell>
                            <div class="flex items-center gap-3">
                                <flux:progress :value="$summary?->averagePercent ?? 0" class="w-24" />
                                <span class="text-sm tabular-nums">{{ $summary?->averagePercent ?? 0 }} %</span>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            @if (($summary?->inactiveCount ?? 0) > 0)
                                <flux:badge size="sm" color="amber">{{ $summary->inactiveCount }}</flux:badge>
                            @else
                                0
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">{{ __(':done of :total', ['done' => $summary?->completedPathCount ?? 0, 'total' => $summary?->pathSlotCount ?? 0]) }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="py-8 text-center text-zinc-500 dark:text-zinc-400">
                            {{ __('No running groups.') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>
</section>
