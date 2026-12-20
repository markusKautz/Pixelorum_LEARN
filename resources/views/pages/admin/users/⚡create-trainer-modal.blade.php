<?php

use App\Actions\Users\CreateTrainer;
use App\Concerns\ProfileValidationRules;
use App\Models\Team;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    use ProfileValidationRules;

    public string $name = '';

    public string $email = '';

    public string $password = '';

    /** @var array<int, int|string> */
    public array $groupIds = [];

    /**
     * Ein Trainer-Konto mit Startpasswort anlegen (#83), wie bei Admins nur
     * für Adressen ohne bestehendes Konto.
     */
    public function createTrainer(CreateTrainer $createTrainer): void
    {
        Gate::authorize('admin');

        $this->email = Str::lower(trim($this->email));

        $validated = $this->validate(
            [
                'name' => $this->nameRules(),
                'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
                'password' => ['required', 'string', Password::default()],
                'groupIds' => ['array'],
                'groupIds.*' => ['integer'],
            ],
            attributes: [
                'name' => __('Name'),
                'email' => __('Email'),
                'password' => __('Password'),
            ],
        );

        $createTrainer->handle($validated['name'], $validated['email'], $validated['password'], $validated['groupIds']);

        Flux::toast(variant: 'success', text: __('Group trainer created.'));

        $this->redirectRoute('admin.users.index', navigate: true);
    }

    /**
     * @return Collection<int, Team>
     */
    #[Computed]
    public function groups(): Collection
    {
        return Team::query()->groups()->active()->orderBy('name')->get();
    }
}; ?>

<flux:modal name="create-trainer" class="max-w-lg" data-test="create-trainer-modal">
    <form wire:submit="createTrainer" class="space-y-6">
        <div>
            <flux:heading size="lg">{{ __('Create group trainer') }}</flux:heading>
            <flux:subheading>
                {{ __('Group trainers look after the groups assigned to them. They sign in with this start password and should change it under Settings.') }}
            </flux:subheading>
        </div>

        <flux:input wire:model="name" :label="__('Name')" required autocomplete="off" data-test="create-trainer-name" />
        <flux:input wire:model="email" :label="__('Email')" type="email" required autocomplete="off" data-test="create-trainer-email" />
        <flux:input wire:model="password" :label="__('Start password')" type="password" required viewable autocomplete="new-password" data-test="create-trainer-password" />

        @if ($this->groups->isNotEmpty())
            <flux:checkbox.group wire:model="groupIds" :label="__('Groups')" class="max-h-60 overflow-y-auto">
                @foreach ($this->groups as $group)
                    <flux:checkbox wire:key="trainer-group-{{ $group->id }}" value="{{ $group->id }}" :label="$group->name" data-test="create-trainer-group" />
                @endforeach
            </flux:checkbox.group>
        @endif

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <flux:modal.close>
                <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
            </flux:modal.close>
            <flux:button variant="primary" type="submit" data-test="create-trainer-submit">
                {{ __('Create') }}
            </flux:button>
        </div>
    </form>
</flux:modal>
