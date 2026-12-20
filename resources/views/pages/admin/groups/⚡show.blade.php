<?php

use App\Actions\Teams\DeleteTeam;
use App\Exceptions\GroupMembersChangedException;
use App\Models\LearningPath;
use App\Models\Team;
use App\Models\User;
use App\Rules\TeamName;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    private const string PATHS_PAGE = 'paths';

    private const int PATHS_PER_PAGE = 10;

    /** So viele Treffer zeigt das Suchfeld beim Zuweisen. */
    private const int ASSIGNABLE_SHOWN = 20;

    public Team $team;

    public string $name = '';

    /** Ab wie vielen Tagen ohne Aktivität die Auswertung „inaktiv" meldet. */
    public int $inactivityThresholdDays = 14;

    /** Das Konto in der Auswahl „Trainer_in zuweisen“. */
    public int|string|null $trainerToAssign = null;

    /** Die Eingabe im Suchfeld „Lernpfad zuweisen“. */
    public string $assignSearch = '';

    /** Die Suche in den schon zugewiesenen Pfaden. */
    public string $pathSearch = '';

    /** Die Namenseingabe, mit der die Gruppenlöschung bestätigt wird. */
    public string $deleteConfirmation = '';

    /**
     * Ob die Konten der Teilnehmer_innen mitgelöscht werden.
     *
     * Standard **aus** (Entscheidung 4): die zerstörungsfreie Variante ist die
     * Vorauswahl. Wer die Konten mitnehmen will, sagt es ausdrücklich.
     */
    public bool $deleteApprentices = false;

    /**
     * Die Teilnehmer_innen, die der Löschdialog beim Öffnen genannt hat (#65).
     *
     * Nur diese Konten gelten als bestätigt. Kommt danach jemand dazu oder
     * geht, lehnt DeleteTeam ab, und der Dialog zeigt den neuen Stand.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $confirmedApprenticeIds = [];

    public function mount(Team $team): void
    {
        // Persönliche Teams sind keine Gruppen — Detailseite nur für Gruppen
        abort_if($team->is_personal, 404);

        Gate::authorize('viewProgress', $team);

        $this->team = $team;
        $this->name = $team->name;
        $this->inactivityThresholdDays = $team->inactivity_threshold_days;
    }

    public function hydrate(): void
    {
        Gate::authorize('viewProgress', $this->team);
    }

    public function renameGroup(): void
    {
        Gate::authorize('update', $this->team);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255', new TeamName],
        ]);

        $this->team->update(['name' => $validated['name']]);

        Flux::toast(variant: 'success', text: __('Group renamed.'));

        // Der updating-Hook erneuert den Slug bei Namensänderung
        $this->redirectRoute('admin.groups.show', ['team' => $this->team->fresh()->slug], navigate: true);
    }

    /**
     * Die Schwelle, ab der die Gruppen-Auswertung eine_n Teilnehmer_in als inaktiv
     * markiert (Entscheidung 5). Gesetzt wird sie hier, gelesen von
     * `admin.groups.analytics` — pro Gruppe, weil eine Gruppe im
     * Blockunterricht andere Rhythmen hat als eine ohne.
     */
    public function saveThreshold(): void
    {
        Gate::authorize('update', $this->team);

        $validated = $this->validate([
            'inactivityThresholdDays' => ['required', 'integer', 'min:1', 'max:365'],
        ]);

        $this->team->update(['inactivity_threshold_days' => $validated['inactivityThresholdDays']]);

        Flux::toast(variant: 'success', text: __('Inactivity threshold saved.'));
    }

    /**
     * Eine Gruppe abschließen bzw. wieder aufnehmen (S5.7.1).
     *
     * Umkehrbar und ohne Bestätigungsdialog: archivieren löscht nichts, es nimmt
     * die Gruppe nur aus den kohortenweiten Kennzahlen des Dashboards. Die
     * Gruppe bleibt in der Liste, ihre Auswertung bleibt erreichbar — eine
     * abgeschlossene Gruppe ist Historie, keine Sperrzone.
     */
    public function toggleArchived(): void
    {
        Gate::authorize('update', $this->team);

        // Direkt zugewiesen statt per update(): `archived_at` steht bewusst
        // **nicht** in der Fillable-Liste des Models — der Zeitstempel kommt nie
        // aus einer Eingabe, sondern immer aus dieser einen Aktion.
        $this->team->archived_at = $this->team->isArchived() ? null : now();
        $this->team->save();

        Flux::toast(
            variant: 'success',
            text: $this->team->isArchived() ? __('Group archived.') : __('Group reactivated.'),
        );
    }

    /**
     * Den Löschdialog frisch öffnen (Review H1).
     *
     * Der Reset gehört ans **Öffnen**, nicht ans Schließen: `modal.trigger` und
     * `modal.close` sind reine Alpine-Interaktionen, bei denen kein PHP läuft.
     * Bestätigungstext und Häkchen leben aber im Livewire-Snapshot und
     * überlebten so „Abbrechen" — der nächste Klick auf „Endgültig löschen"
     * träfe ohne weiteres Zutun. Am Öffnen hängt nur *ein* Pfad, am Schließen
     * vier (Abbrechen, ESC, Hintergrund, Weg-Navigieren). Muster:
     * `admin/users/⚡index.blade.php`.
     */
    public function confirmDeleteGroup(): void
    {
        Gate::authorize('admin');

        $this->resetDeleteDialog();

        $this->modal('delete-group')->show();
    }

    private function resetDeleteDialog(): void
    {
        $this->deleteConfirmation = '';
        $this->deleteApprentices = false;
        $this->resetErrorBag('deleteConfirmation');

        unset($this->members, $this->confirmedApprentices);

        $this->confirmedApprenticeIds = $this->members->modelKeys();
    }

    /**
     * Die ersten zehn genannten Konten; mehr Namen trägt der Dialog nicht.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function confirmedApprentices(): Collection
    {
        return User::query()->whereKey($this->confirmedApprenticeIds)->orderBy('name')->limit(10)->get();
    }

    /**
     * Die Gruppe endgültig löschen (S5.7.5).
     *
     * Autorisiert über `admin` und nicht über `TeamPolicy::delete()`: die Policy
     * verlangt `TeamPermission::DeleteTeam`, also eine Team-Rolle, die der
     * globale Admin gerade nicht hat — seine Autorität kommt aus `Gate::before`
     * (siehe Kopf von `routes/admin.php`).
     */
    public function deleteGroup(): void
    {
        Gate::authorize('admin');

        $this->resetErrorBag('deleteConfirmation');

        if ($this->deleteConfirmation !== $this->team->name) {
            $this->addError('deleteConfirmation', __('The team name does not match.'));

            return;
        }

        try {
            $deletedCount = app(DeleteTeam::class)->handle(
                $this->team,
                $this->deleteApprentices ? $this->confirmedApprenticeIds : null,
            );
        } catch (GroupMembersChangedException) {
            $this->resetDeleteDialog();
            $this->addError('deleteConfirmation', __('The group has changed since you opened this dialog. Nothing was deleted. Please check the accounts again.'));

            return;
        }

        Flux::toast(variant: 'success', text: $deletedCount > 0
            ? __('Group and :count apprentice accounts deleted.', ['count' => $deletedCount])
            : __('Group deleted.'));

        $this->redirectRoute('admin.groups.index', navigate: true);
    }

    /**
     * Das Label der Bestätigungseingabe.
     *
     * Als Computed und nicht inline im Attribut: der Übersetzungsschlüssel
     * enthält selbst doppelte Anführungszeichen (`Type ":name" to confirm`), und
     * die brechen ein `:label="__(…)"` beim Blade-Parsen. Dasselbe Muster nutzt
     * `pages/teams/⚡delete-team-modal.blade.php`.
     */
    #[Computed]
    public function deleteConfirmLabel(): string
    {
        return __('Type ":name" to confirm', ['name' => $this->team->name]);
    }

    /**
     * @return Collection<int, \App\Models\User>
     */
    #[Computed]
    public function members(): Collection
    {
        return $this->team->apprentices()->orderBy('name')->get();
    }

    public function updatedPathSearch(): void
    {
        $this->resetPage(self::PATHS_PAGE);
    }

    /**
     * Die freigegebenen Pfade, die diese Gruppe sieht (#9, E12): die ihr
     * zugewiesenen, nach der Reihenfolge der Pfadliste, seitenweise.
     *
     * @return LengthAwarePaginator<int, LearningPath>
     */
    #[Computed]
    public function visiblePaths(): LengthAwarePaginator
    {
        return $this->team->learningPaths()
            ->visibleToLearners()
            ->search($this->pathSearch)
            ->orderBy('position')
            ->orderBy('learning_paths.id')
            ->paginate(self::PATHS_PER_PAGE, pageName: self::PATHS_PAGE);
    }

    /**
     * Wie viele Pfade die Gruppe ohne Suche sieht.
     */
    #[Computed]
    public function visiblePathCount(): int
    {
        return $this->team->learningPaths()->visibleToLearners()->count();
    }

    /**
     * Die freigegebenen Pfade, die der Gruppe noch fehlen, nach der Eingabe im
     * Suchfeld. Einer mehr als angezeigt, damit die Liste weiß, ob es weitergeht.
     *
     * @return Collection<int, LearningPath>
     */
    #[Computed]
    public function assignablePaths(): Collection
    {
        return LearningPath::query()
            ->visibleToLearners()
            ->whereDoesntHave('teams', fn (Builder $teams) => $teams->whereKey($this->team->id))
            ->search($this->assignSearch)
            ->orderBy('position')
            ->orderBy('id')
            ->limit(self::ASSIGNABLE_SHOWN + 1)
            ->get();
    }

    /**
     * Der Gruppe einen freigegebenen Pfad zuweisen (#83).
     */
    public function assignPath(int $pathId): void
    {
        Gate::authorize('assignLearningPaths', $this->team);

        $path = LearningPath::query()->visibleToLearners()->findOrFail($pathId);

        $this->team->learningPaths()->syncWithoutDetaching([$path->id]);

        $this->forgetPaths();

        Flux::toast(variant: 'success', text: __('":title" assigned.', ['title' => $path->title]));
    }

    /**
     * Der Gruppe einen Pfad entziehen; gespeicherter Fortschritt bleibt.
     */
    public function unassignPath(int $pathId): void
    {
        Gate::authorize('assignLearningPaths', $this->team);

        $path = $this->team->learningPaths()->visibleToLearners()->findOrFail($pathId);

        $this->team->learningPaths()->detach($path->id);

        $this->forgetPaths();

        // War es der letzte Pfad der Seite, stünde sie sonst leer da.
        if ($this->visiblePaths->isEmpty() && $this->visiblePaths->currentPage() > 1) {
            $this->setPage($this->visiblePaths->lastPage(), self::PATHS_PAGE);
            $this->forgetPaths();
        }

        Flux::toast(variant: 'success', text: __('":title" removed.', ['title' => $path->title]));
    }

    private function forgetPaths(): void
    {
        unset($this->visiblePaths, $this->visiblePathCount, $this->assignablePaths);
    }

    /**
     * Alle Trainer_innen; `trains_group` sagt, ob sie diese Gruppe betreuen.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function trainers(): Collection
    {
        return User::query()
            ->where('is_trainer', true)
            ->withExists(['trainedTeams as trains_group' => fn (Builder $teams) => $teams->whereKey($this->team->id)])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * Der Gruppe eine Trainer_in zuweisen (#83).
     */
    public function assignTrainer(): void
    {
        Gate::authorize('admin');

        $trainer = User::query()->where('is_trainer', true)->find((int) $this->trainerToAssign);

        if ($trainer === null) {
            $this->addError('trainerToAssign', __('Please choose a group trainer.'));

            return;
        }

        $this->team->trainers()->syncWithoutDetaching([$trainer->id]);

        $this->reset('trainerToAssign');
        $this->resetErrorBag('trainerToAssign');
        unset($this->trainers);

        Flux::toast(variant: 'success', text: __('Assignment updated.'));
    }

    /**
     * Einer Trainer_in die Gruppe entziehen; der Zugriff endet sofort.
     */
    public function unassignTrainer(int $userId): void
    {
        Gate::authorize('admin');

        $this->team->trainers()->detach($userId);

        unset($this->trainers);

        Flux::toast(variant: 'success', text: __('Assignment updated.'));
    }

    /**
     * @return Collection<int, \App\Models\TeamInvitation>
     */
    #[Computed]
    public function pendingInvitations(): Collection
    {
        return $this->team->invitations()
            ->pending()
            ->latest()
            ->get();
    }

    public function render(): mixed
    {
        return $this->view()->title(__('Group :name', ['name' => $this->team->name]));
    }
}; ?>

<section class="w-full max-w-3xl space-y-8">
    <div>
        <flux:button
            variant="ghost"
            size="sm"
            icon="arrow-left"
            :href="route('admin.groups.index')"
            wire:navigate
            data-test="back-to-groups-button"
        >
            {{ __('Groups') }}
        </flux:button>
    </div>

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex items-center gap-2">
                <flux:heading size="xl">{{ $team->name }}</flux:heading>

                @if ($team->isArchived())
                    <flux:badge color="zinc" data-test="group-archived-badge">{{ __('Archived') }}</flux:badge>
                @endif
            </div>
            <flux:subheading>{{ __('Manage members and invitations of this group.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @can('update', $team)
            <flux:button
                variant="ghost"
                :icon="$team->isArchived() ? 'arrow-uturn-left' : 'archive-box'"
                wire:click="toggleArchived"
                data-test="group-archive-button"
            >
                {{ $team->isArchived() ? __('Reactivate year') : __('Archive year') }}
            </flux:button>
            @endcan

            <flux:button
                variant="ghost"
                icon="chart-bar"
                :href="route('admin.groups.analytics', $team)"
                wire:navigate
                data-test="group-analytics-link"
            >
                {{ __('Analytics') }}
            </flux:button>
        </div>
    </div>

    @if ($team->isArchived())
        <flux:callout icon="archive-box" data-test="group-archived-callout">
            <flux:callout.heading>{{ __('This year is archived') }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('It no longer counts towards the dashboard figures. Nothing was deleted: members, progress and analytics stay available.') }}
            </flux:callout.text>
        </flux:callout>
    @endif

    @can('admin')
        <div class="space-y-3" data-test="group-trainers-section">
            <div>
                <flux:heading size="lg">{{ __('Group trainers') }}</flux:heading>
                <flux:subheading>{{ __('They look after this group: invite, remove, password links, progress and learning paths.') }}</flux:subheading>
            </div>

            @php([$assignedTrainers, $otherTrainers] = $this->trainers->partition('trains_group'))

            @if ($this->trainers->isEmpty())
                <flux:text class="text-zinc-500 dark:text-zinc-400">{{ __('No group trainers yet. You create them under Users.') }}</flux:text>
            @endif

            @if ($otherTrainers->isNotEmpty())
                <form wire:submit="assignTrainer" class="flex items-end gap-2">
                    <div class="flex-1">
                        <flux:select wire:model="trainerToAssign" :label="__('Assign a group trainer')" data-test="group-trainer-select">
                            <flux:select.option value="">{{ __('Please choose') }}</flux:select.option>
                            @foreach ($otherTrainers as $trainer)
                                <flux:select.option value="{{ $trainer->id }}">{{ $trainer->name }} ({{ $trainer->email }})</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    <flux:button variant="filled" type="submit" data-test="group-trainer-assign">{{ __('Assign') }}</flux:button>
                </form>
            @endif

            @if ($assignedTrainers->isNotEmpty())
                <div class="flex flex-wrap gap-2">
                    @foreach ($assignedTrainers as $trainer)
                        <flux:badge wire:key="group-trainer-{{ $trainer->id }}" color="sky" title="{{ $trainer->email }}" data-test="group-trainer-badge">
                            {{ $trainer->name }}
                            <flux:badge.close
                                wire:click="unassignTrainer({{ $trainer->id }})"
                                :aria-label="__('Remove :name', ['name' => $trainer->name])"
                                data-test="group-trainer-remove"
                            />
                        </flux:badge>
                    @endforeach
                </div>
            @endif
        </div>
    @endcan

    <div class="space-y-4" data-test="group-paths-section">
        <div>
            <flux:heading size="lg">{{ __('Learning paths') }}</flux:heading>
            <flux:subheading>{{ __('Released paths assigned to this group. Removing a path keeps the progress.') }}</flux:subheading>
        </div>

        {{-- Suchfeld mit Trefferliste. Der Fokus bleibt im Feld (mousedown.prevent),
             damit sich mehrere Pfade nacheinander zuweisen lassen. --}}
        <div
            class="relative"
            x-data="{
                open: false,
                active: -1,
                options() { return [...this.$refs.options.querySelectorAll('[role=option]')] },
                move(step) {
                    this.open = true
                    this.$nextTick(() => {
                        const count = this.options().length
                        if (count === 0) { this.active = -1; return }
                        this.active = this.active < 0 ? (step > 0 ? 0 : count - 1) : (this.active + step + count) % count
                        this.options()[this.active].scrollIntoView({ block: 'nearest' })
                    })
                },
                choose() { if (this.open) this.options()[this.active]?.click() },
            }"
            data-test="group-path-picker"
        >
            <flux:input
                wire:model.live.debounce.300ms="assignSearch"
                icon="magnifying-glass"
                autocomplete="off"
                role="combobox"
                aria-autocomplete="list"
                aria-controls="group-path-options"
                x-bind:aria-expanded="open.toString()"
                x-bind:aria-activedescendant="open && active >= 0 ? (options()[active]?.id ?? null) : null"
                x-on:focus="open = true"
                x-on:click="open = true"
                x-on:input="open = true; active = -1"
                x-on:blur="open = false; active = -1"
                x-on:keydown.down.prevent="move(1)"
                x-on:keydown.up.prevent="move(-1)"
                x-on:keydown.enter.prevent="choose()"
                x-on:keydown.escape="open = false; active = -1"
                :label="__('Assign a learning path')"
                :placeholder="__('Search learning paths …')"
                data-test="group-path-assign-search"
            />

            <div
                x-ref="options"
                x-show="open"
                x-cloak
                x-on:mousedown.prevent
                id="group-path-options"
                role="listbox"
                aria-label="{{ __('Learning paths') }}"
                class="absolute inset-x-0 top-full z-20 mt-1 max-h-72 overflow-y-auto rounded-lg border border-zinc-200 bg-white p-1 shadow-lg dark:border-zinc-600 dark:bg-zinc-700"
            >
                @forelse ($this->assignablePaths->take(self::ASSIGNABLE_SHOWN) as $path)
                    <button
                        type="button"
                        role="option"
                        tabindex="-1"
                        id="group-path-option-{{ $path->id }}"
                        wire:key="group-path-option-{{ $path->id }}"
                        wire:click="assignPath({{ $path->id }})"
                        x-bind:aria-selected="(active === {{ $loop->index }}).toString()"
                        x-bind:class="active === {{ $loop->index }} && 'bg-zinc-100 dark:bg-zinc-600'"
                        class="flex w-full cursor-pointer items-center justify-between gap-3 rounded-md px-3 py-2 text-start text-sm hover:bg-zinc-100 dark:hover:bg-zinc-600"
                        data-test="group-path-option"
                    >
                        <span class="truncate">{{ $path->title }}</span>
                        <flux:icon name="plus" variant="micro" class="shrink-0 text-zinc-500 dark:text-zinc-400" />
                    </button>
                @empty
                    <flux:text class="px-3 py-2 text-sm">
                        {{ trim($assignSearch) === '' ? __('All released paths are assigned.') : __('No learning paths found.') }}
                    </flux:text>
                @endforelse

                @if ($this->assignablePaths->count() > self::ASSIGNABLE_SHOWN)
                    <flux:text class="px-3 py-2 text-sm" data-test="group-path-more">{{ __('There are more. Type to narrow down the list.') }}</flux:text>
                @endif
            </div>
        </div>

        @if ($this->visiblePathCount > self::PATHS_PER_PAGE || trim($pathSearch) !== '')
            <flux:input
                wire:model.live.debounce.300ms="pathSearch"
                icon="magnifying-glass"
                clearable
                :label="__('Assigned paths (:count)', ['count' => $this->visiblePathCount])"
                :placeholder="__('Search assigned paths …')"
                data-test="group-path-search"
            />
        @endif

        <div class="space-y-2">
            @forelse ($this->visiblePaths as $path)
                <div wire:key="group-path-{{ $path->id }}" class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700" data-test="group-path-row">
                    <div class="min-w-0">
                        @can('admin')
                            <a href="{{ route('admin.learning-paths.edit', $path) }}" wire:navigate class="block truncate font-medium hover:underline">{{ $path->title }}</a>
                        @else
                            <div class="truncate font-medium">{{ $path->title }}</div>
                        @endcan
                        @if (filled($path->summary))
                            <flux:text class="line-clamp-2 text-sm">{{ $path->summary }}</flux:text>
                        @endif
                    </div>

                    <flux:button variant="ghost" size="sm" icon="x-mark" wire:click="unassignPath({{ $path->id }})" data-test="group-path-remove">
                        {{ __('Remove') }}
                    </flux:button>
                </div>
            @empty
                <flux:text class="py-4 text-center text-zinc-500 dark:text-zinc-400">{{ trim($pathSearch) === '' ? __('No released paths for this group yet.') : __('No learning paths found.') }}</flux:text>
            @endforelse
        </div>

        @if ($this->visiblePaths->hasPages())
            <flux:pagination :paginator="$this->visiblePaths" />
        @endif
    </div>

    @can('update', $team)
    <form wire:submit="renameGroup" class="flex items-end gap-2">
        <div class="flex-1">
            <flux:input wire:model="name" :label="__('Name')" data-test="group-name-input" />
        </div>
        <flux:button variant="primary" type="submit" data-test="group-rename-button">{{ __('Save') }}</flux:button>
    </form>

    <form wire:submit="saveThreshold" class="flex items-end gap-2">
        <div class="flex-1">
            <flux:input
                type="number"
                min="1"
                max="365"
                wire:model="inactivityThresholdDays"
                :label="__('Inactivity threshold (days)')"
                :description="__('From this many days without activity an apprentice is flagged in the analytics.')"
                data-test="inactivity-threshold-input"
            />
        </div>
        <flux:button variant="filled" type="submit" data-test="inactivity-threshold-button">{{ __('Save') }}</flux:button>
    </form>
    @endcan

    <div class="space-y-4">
        <div class="flex items-center justify-between">
            <div>
                <flux:heading size="lg">{{ __('Members') }}</flux:heading>
                <flux:subheading>{{ __('Who belongs to this group') }}</flux:subheading>
            </div>

            <div class="flex items-center gap-2">
                {{-- Kein wire:navigate: das Ziel ist ein Dateidownload, keine Seite. --}}
                <flux:button
                    variant="filled"
                    icon="arrow-down-tray"
                    :href="route('admin.groups.invitations', ['team' => $team->slug])"
                    data-test="download-invitations-button"
                >
                    {{ __('Activation links') }}
                </flux:button>

                <flux:modal.trigger name="import-invitations">
                    <flux:button variant="filled" icon="arrow-up-tray" data-test="import-invitations-button">
                        {{ __('Import list') }}
                    </flux:button>
                </flux:modal.trigger>

                <flux:modal.trigger name="invite-member">
                    <flux:button variant="primary" icon="user-plus" data-test="invite-member-button">
                        {{ __('Invite apprentice') }}
                    </flux:button>
                </flux:modal.trigger>
            </div>
        </div>

        <div class="space-y-3">
            @forelse ($this->members as $member)
                <div class="flex items-center justify-between rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-test="member-row">
                    <div class="flex items-center gap-4">
                        <flux:avatar :name="$member->name" :initials="$member->initials()" />
                        <div>
                            <div class="font-medium">{{ $member->name }}</div>
                            <flux:text class="text-sm text-zinc-500 dark:text-zinc-400">{{ $member->email }}</flux:text>
                        </div>
                    </div>

                    <div class="flex items-center gap-2">
                        <flux:badge color="zinc">{{ $member->pivot->role->label() }}</flux:badge>

                        <flux:text class="text-sm text-zinc-500 dark:text-zinc-400">
                            {{ __('Joined :date', ['date' => $member->pivot->created_at?->format('d.m.Y')]) }}
                        </flux:text>

                        @if (! $member->is(auth()->user()))
                            <flux:tooltip :content="__('Password link')">
                                <flux:button
                                    variant="ghost"
                                    size="sm"
                                    icon="key"
                                    wire:click="$dispatch('open-password-link', { userId: {{ $member->id }} })"
                                    data-test="member-password-link-button"
                                />
                            </flux:tooltip>
                        @endif

                        <flux:modal.trigger name="remove-member-{{ $member->id }}">
                            <flux:tooltip :content="__('Remove member')">
                                <flux:button variant="ghost" size="sm" icon="x-mark" data-test="member-remove-button" />
                            </flux:tooltip>
                        </flux:modal.trigger>
                    </div>
                </div>

                <livewire:pages::teams.remove-member-modal
                    :team="$team"
                    :member-id="$member->id"
                    :member-name="$member->name"
                    :modal-name="'remove-member-'.$member->id"
                    redirect-route="admin.groups.show"
                    :key="'remove-member-modal-'.$member->id"
                />
            @empty
                <flux:text class="py-4 text-center text-zinc-500 dark:text-zinc-400">
                    {{ __('No members yet. Invite the first apprentice.') }}
                </flux:text>
            @endforelse
        </div>
    </div>

    @if ($this->pendingInvitations->isNotEmpty())
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">{{ __('Pending invitations') }}</flux:heading>
                <flux:subheading>{{ __('Invitations that have not been accepted yet') }}</flux:subheading>
            </div>

            <div class="space-y-3">
                @foreach ($this->pendingInvitations as $invitation)
                    <div class="flex items-center justify-between rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-test="invitation-row">
                        <div class="flex items-center gap-4">
                            <div class="flex size-10 items-center justify-center rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <flux:icon name="envelope" class="text-zinc-500" />
                            </div>
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="font-medium">{{ $invitation->email }}</span>

                                    @if ($invitation->name !== null)
                                        <span class="text-sm text-zinc-500 dark:text-zinc-400" data-test="invitation-name">{{ $invitation->name }}</span>
                                    @endif
                                </div>
                                <flux:text class="text-sm text-zinc-500 dark:text-zinc-400">
                                    {{-- Abgelaufene Einladungen filtert `pendingInvitations()` heraus (#32),
                                         `expires_at` liegt hier also nie in der Vergangenheit. --}}
                                    @if ($invitation->expires_at)
                                        {{ __('Expires :time', ['time' => $invitation->expires_at->diffForHumans()]) }}
                                    @else
                                        {{ $invitation->role->label() }}
                                    @endif
                                </flux:text>
                            </div>
                        </div>

                        <flux:modal.trigger name="cancel-invitation-{{ $invitation->code }}">
                            <flux:tooltip :content="__('Cancel invitation')">
                                <flux:button variant="ghost" size="sm" icon="x-mark" data-test="invitation-cancel-button" />
                            </flux:tooltip>
                        </flux:modal.trigger>
                    </div>

                    <livewire:pages::teams.cancel-invitation-modal
                        :team="$team"
                        :invitation-code="$invitation->code"
                        :invitation-email="$invitation->email"
                        :modal-name="'cancel-invitation-'.$invitation->code"
                        redirect-route="admin.groups.show"
                        :key="'cancel-invitation-modal-'.$invitation->code"
                    />
                @endforeach
            </div>
        </div>
    @endif

    <livewire:pages::admin.users.password-link-modal />

    <livewire:pages::teams.invite-member-modal :team="$team" redirect-route="admin.groups.show" :role-selectable="false" />

    <livewire:pages::admin.groups.import-invitations-modal :team="$team" />

    @can('admin')
    <flux:separator />

    <div class="space-y-4">
        <div>
            <flux:heading size="lg">{{ __('Delete this group') }}</flux:heading>
            <flux:subheading>
                {{ __('Archiving is the usual way to close a year: it keeps everything. Deleting cannot be undone.') }}
            </flux:subheading>
        </div>

        {{-- Serverseitig geöffnet statt per `modal.trigger`: nur so wird der
             Dialog bei jedem Öffnen frisch (Review H1). --}}
        <flux:button
            variant="danger"
            icon="trash"
            wire:click="confirmDeleteGroup"
            data-test="group-delete-button"
        >
            {{ __('Delete group') }}
        </flux:button>
    </div>

    <flux:modal name="delete-group" class="max-w-lg" data-test="delete-group-modal">
        <form wire:submit="deleteGroup" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete :name for good?', ['name' => $team->name]) }}</flux:heading>
                <flux:subheading>
                    {{ __('The group, its memberships, invitations and quiz assignments are removed.') }}
                </flux:subheading>
            </div>

            @if ($confirmedApprenticeIds !== [])
                {{-- Zahl und Namen stehen im Dialog, damit das Häkchen keine
                     abstrakte Option ist und ein Wechsel bei gleicher Anzahl
                     auffällt. Admins sind nie betroffen (Entscheidung 4). --}}
                <flux:checkbox
                    wire:model="deleteApprentices"
                    :label="__('Also delete the :count apprentice accounts for good', ['count' => count($confirmedApprenticeIds)])"
                    :description="__('Their progress, quiz attempts and logins are deleted with them. Trainers are never affected.')"
                    data-test="delete-group-with-apprentices"
                />

                <ul class="list-inside list-disc text-sm" data-test="delete-group-names">
                    @foreach ($this->confirmedApprentices as $apprentice)
                        <li wire:key="delete-name-{{ $apprentice->id }}">{{ $apprentice->name }}</li>
                    @endforeach
                    @if (count($confirmedApprenticeIds) > 10)
                        <li class="list-none text-zinc-500 dark:text-zinc-400">{{ __('and :count more', ['count' => count($confirmedApprenticeIds) - 10]) }}</li>
                    @endif
                </ul>
            @endif

            <flux:input
                wire:model="deleteConfirmation"
                :label="$this->deleteConfirmLabel"
                data-test="delete-group-confirmation"
            />

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" type="submit" data-test="delete-group-submit">
                    {{ __('Delete permanently') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
    @endcan
</section>
