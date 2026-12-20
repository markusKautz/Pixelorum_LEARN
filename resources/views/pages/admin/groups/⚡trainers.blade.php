<?php

use App\Models\Team;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public Team $team;

    /** Das Konto in der Auswahl „Trainer_in zuweisen“. */
    public int|string|null $trainerToAssign = null;

    public function mount(Team $team): void
    {
        // Persönliche Teams sind keine Gruppen
        abort_if($team->is_personal, 404);

        Gate::authorize('admin');

        $this->team = $team;
    }

    public function hydrate(): void
    {
        Gate::authorize('admin');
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

    public function render(): mixed
    {
        return $this->view()->title(__('Group :name', ['name' => $this->team->name]));
    }
}; ?>

<section class="w-full max-w-5xl space-y-8">
    <x-admin.group-header :team="$team" current="trainers" />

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
</section>
