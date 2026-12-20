<?php

use App\Models\Team;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public Team $team;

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

    /**
     * @return Collection<int, \App\Models\User>
     */
    #[Computed]
    public function members(): Collection
    {
        return $this->team->apprentices()->orderBy('name')->get();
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

<section class="w-full max-w-5xl space-y-8">
    <x-admin.group-header :team="$team" current="members" />

    <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <flux:heading size="lg">{{ __('Members') }}</flux:heading>
                <flux:subheading>{{ __('Who belongs to this group') }}</flux:subheading>
            </div>

            <div class="flex flex-wrap items-center gap-2">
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
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-test="member-row">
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
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-test="invitation-row">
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
</section>
