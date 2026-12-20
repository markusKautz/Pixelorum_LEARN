<?php

use App\Models\Team;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Die Gruppen eines Trainer-Kontos nachträglich ändern (#83).
 * Geöffnet über das Ereignis `edit-trainer-groups` mit der `userId`.
 */
new class extends Component {
    #[Locked]
    public ?int $trainerId = null;

    /** @var array<int, int|string> */
    public array $groupIds = [];

    #[On('edit-trainer-groups')]
    public function edit(int $userId): void
    {
        Gate::authorize('admin');

        $trainer = User::query()->where('is_trainer', true)->findOrFail($userId);

        $this->trainerId = $trainer->id;
        $this->groupIds = $trainer->trainedTeams()->pluck('teams.id')->map(strval(...))->all();

        unset($this->trainer);

        $this->modal('trainer-groups')->show();
    }

    public function save(): void
    {
        Gate::authorize('admin');

        $validated = $this->validate(['groupIds' => ['array'], 'groupIds.*' => ['integer']]);

        User::query()->where('is_trainer', true)->findOrFail($this->trainerId)
            ->trainedTeams()
            ->sync(Team::query()->groups()->whereKey($validated['groupIds'])->pluck('id')->all());

        Flux::toast(variant: 'success', text: __('Assignment updated.'));

        $this->modal('trainer-groups')->close();
        $this->dispatch('trainer-groups-updated');
    }

    #[Computed]
    public function trainer(): ?User
    {
        return $this->trainerId === null ? null : User::find($this->trainerId);
    }

    /**
     * Auch archivierte Gruppen, sonst nähme das Speichern sie stillschweigend weg.
     *
     * @return Collection<int, Team>
     */
    #[Computed]
    public function groups(): Collection
    {
        return Team::query()->groups()->orderBy('name')->get();
    }
}; ?>

<flux:modal name="trainer-groups" class="max-w-lg" data-test="trainer-groups-modal">
    @if ($this->trainer !== null)
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Groups of :name', ['name' => $this->trainer->name]) }}</flux:heading>
                <flux:subheading>{{ __('Changes apply at once.') }}</flux:subheading>
            </div>

            @if ($this->groups->isEmpty())
                <flux:text>{{ __('No groups yet.') }}</flux:text>
            @else
                <flux:checkbox.group wire:model="groupIds" :label="__('Groups')" class="max-h-80 overflow-y-auto">
                    @foreach ($this->groups as $group)
                        <flux:checkbox
                            wire:key="trainer-{{ $trainerId }}-group-{{ $group->id }}"
                            value="{{ $group->id }}"
                            :label="$group->isArchived() ? $group->name.' ('.__('archived').')' : $group->name"
                            data-test="trainer-groups-option"
                        />
                    @endforeach
                </flux:checkbox.group>
            @endif

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="trainer-groups-submit">{{ __('Save') }}</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
