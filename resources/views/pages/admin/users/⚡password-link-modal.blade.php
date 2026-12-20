<?php

use App\Actions\Users\CreatePasswordResetLink;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Der Dialog „Passwort-Link“ (#57) für Nutzerliste und Gruppenseite (#83).
 * Geöffnet über das Ereignis `open-password-link` mit der `userId`.
 */
new class extends Component {
    /** Für wen der Dialog „Passwort-Link“ gerade offen ist (#57). */
    #[Locked]
    public ?int $passwordLinkUserId = null;

    /**
     * Der erzeugte Link; leer, solange der Dialog noch um Bestätigung fragt.
     *
     * Er lebt nur, solange der Dialog offen ist, und wird beim Schließen
     * geleert. Gespeichert ist er nirgends außer als Hash beim Broker.
     */
    #[Locked]
    public string $passwordLinkUrl = '';

    #[Locked]
    public string $passwordLinkExpiresAt = '';

    #[Locked]
    public bool $passwordLinkMailed = false;

    /**
     * Den Dialog „Passwort-Link“ für ein Konto öffnen; erzeugt wird erst nach
     * der Bestätigung, damit ein Fehlklick keinen gültigen Link hinterlässt.
     */
    #[On('open-password-link')]
    public function confirmPasswordLink(int $userId): void
    {
        $user = User::query()->findOrFail($userId);

        Gate::authorize('createPasswordLink', $user);

        abort_if($user->is(Auth::user()), 403);

        $this->resetPasswordLink();
        $this->passwordLinkUserId = $user->id;

        $this->modal('password-link')->show();
    }

    #[Computed]
    public function passwordLinkUser(): ?User
    {
        return $this->passwordLinkUserId === null ? null : User::find($this->passwordLinkUserId);
    }

    public function createPasswordLink(CreatePasswordResetLink $createPasswordResetLink): void
    {
        $user = $this->passwordLinkUser;

        abort_if($user === null, 404);

        Gate::authorize('createPasswordLink', $user);

        try {
            $link = $createPasswordResetLink->handle($user, Auth::user());
        } catch (\InvalidArgumentException) {
            abort(403);
        }

        $this->passwordLinkUrl = $link['url'];
        $this->passwordLinkExpiresAt = $link['expires_at']->format('d.m.Y H:i');
        $this->passwordLinkMailed = $link['mailed'];
    }

    public function resetPasswordLink(): void
    {
        $this->reset('passwordLinkUserId', 'passwordLinkUrl', 'passwordLinkExpiresAt', 'passwordLinkMailed');

        unset($this->passwordLinkUser);
    }
}; ?>

<flux:modal name="password-link" class="max-w-lg" @close="resetPasswordLink" data-test="password-link-modal">
    @if ($this->passwordLinkUser !== null)
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Password link for :name', ['name' => $this->passwordLinkUser->name]) }}</flux:heading>
                <flux:subheading>{{ $this->passwordLinkUser->email }}</flux:subheading>
            </div>

            @if ($passwordLinkUrl === '')
                <flux:text>
                    {{ __('With this link the person chooses a new password. The current password stays valid until the link is used, and an earlier link stops working. When the new password is set, all other sessions of the account are signed out; passkeys and two-factor authentication stay.') }}
                </flux:text>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="createPasswordLink" data-test="password-link-create">
                        {{ __('Create link') }}
                    </flux:button>
                </div>
            @else
                <flux:input :value="$passwordLinkUrl" readonly copyable :label="__('Link')" data-test="password-link-url" />

                <flux:text data-test="password-link-expiry">
                    {{ __('Valid until :date. The link is shown only now; pass it on only to this person.', ['date' => $passwordLinkExpiresAt]) }}
                </flux:text>

                <flux:callout icon="envelope" :variant="$passwordLinkMailed ? 'success' : 'secondary'" data-test="password-link-mail">
                    <flux:callout.text>
                        {{ $passwordLinkMailed ? __('The reset email was sent as well.') : __('No email was sent. Pass the link on yourself.') }}
                    </flux:callout.text>
                </flux:callout>

                <div class="flex justify-end">
                    <flux:modal.close>
                        <flux:button variant="primary">{{ __('Done') }}</flux:button>
                    </flux:modal.close>
                </div>
            @endif
        </div>
    @endif
</flux:modal>
