<?php

use App\Models\LearningPath;
use App\Models\Team;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    private const string PATHS_PAGE = 'paths';

    private const int PATHS_PER_PAGE = 10;

    /** So viele Treffer zeigt das Suchfeld beim Zuweisen. */
    private const int ASSIGNABLE_SHOWN = 20;

    public Team $team;

    /** Die Eingabe im Suchfeld „Lernpfad zuweisen“. */
    public string $assignSearch = '';

    /** Die Suche in den schon zugewiesenen Pfaden. */
    public string $pathSearch = '';

    public function mount(Team $team): void
    {
        // Persönliche Teams sind keine Gruppen
        abort_if($team->is_personal, 404);

        Gate::authorize('viewProgress', $team);

        $this->team = $team;
    }

    public function hydrate(): void
    {
        Gate::authorize('viewProgress', $this->team);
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

    public function render(): mixed
    {
        return $this->view()->title(__('Group :name', ['name' => $this->team->name]));
    }
}; ?>

<section class="w-full max-w-5xl space-y-8">
    <x-admin.group-header :team="$team" current="paths" />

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
                options() { return [...(this.$refs.options?.querySelectorAll('[role=option]') ?? [])] },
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
                        <a href="{{ route('admin.learning-paths.edit', $path) }}" wire:navigate class="block truncate font-medium hover:underline">{{ $path->title }}</a>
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
</section>
