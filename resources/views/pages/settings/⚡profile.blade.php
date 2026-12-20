<?php

use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    use ProfileValidationRules;

    public string $name = '';
    public string $email = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        // Das gesperrte Feld im Markup ist keine Zugriffskontrolle (#23).
        if (! $user->canChangeOwnName() && $this->name !== $user->name) {
            throw ValidationException::withMessages([
                'name' => [__('Your name was set by your course admin. Contact them if it needs changing.')],
            ]);
        }

        // Vor der Validierung normalisieren, damit Rule::unique gegen die
        // durchgängig kleingeschriebenen E-Mails exakt vergleicht.
        $this->email = Str::lower($this->email);

        $validated = $this->validate($this->profileRules($user->id));

        DB::transaction(function () use ($user, $validated): void {
            // Ein offener Reset-Token hängt an der Adresse, nicht am Konto, und
            // gälte sonst für das nächste Konto mit ihr (wie in DeleteUser, #66).
            // Vor dem Befüllen: Der Broker liest die Adresse vom Model.
            if ($validated['email'] !== Str::lower($user->email)) {
                Password::deleteToken($user);
            }

            $user->fill($validated);

            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }

            $user->save();
        });

        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    #[Computed]
    public function canChangeName(): bool
    {
        return Auth::user()->canChangeOwnName();
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! Auth::user() instanceof MustVerifyEmail
            || (Auth::user() instanceof MustVerifyEmail && Auth::user()->hasVerifiedEmail());
    }

    /**
     * Der letzte Admin sieht statt der Selbstlöschung einen Hinweis (#10).
     */
    #[Computed]
    public function isLastAdmin(): bool
    {
        return Auth::user()->isLastAdmin();
    }

    public function render(): mixed
    {
        return $this->view()->title(__('Profile settings'));
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')" :subheading="__('Update your name and email address')">
        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            @if ($this->canChangeName)
                <flux:input wire:model="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />
            @else
                <flux:input
                    wire:model="name"
                    :label="__('Name')"
                    :description="__('Your name was set by your course admin. Contact them if it needs changing.')"
                    type="text"
                    disabled
                    data-test="profile-name-locked"
                />
            @endif

            <div>
                <flux:input wire:model="email" :label="__('Email')" type="email" required autocomplete="email" />

                @if ($this->hasUnverifiedEmail)
                    <div>
                        <flux:text class="mt-4">
                            {{ __('Your email address is unverified.') }}

                            <flux:link class="text-sm cursor-pointer" wire:click.prevent="resendVerificationNotification">
                                {{ __('Click here to re-send the verification email.') }}
                            </flux:link>
                        </flux:text>

                        @if (session('status') === 'verification-link-sent')
                            <flux:text class="mt-2 font-medium !dark:text-green-400 !text-green-600">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </flux:text>
                        @endif
                    </div>
                @endif
            </div>

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" class="w-full" data-test="update-profile-button">
                        {{ __('Save') }}
                    </flux:button>
                </div>

            </div>
        </form>

        @if ($this->showDeleteUser && $this->isLastAdmin)
            <flux:callout class="mt-10" variant="warning" icon="shield-exclamation" data-test="last-admin-callout"
                :heading="__('You are the last administrator')"
                :text="__('Your account cannot be deleted while no other administrator exists.')" />
        @elseif ($this->showDeleteUser)
            <livewire:pages::settings.delete-user-form />
        @endif
    </x-pages::settings.layout>
</section>
