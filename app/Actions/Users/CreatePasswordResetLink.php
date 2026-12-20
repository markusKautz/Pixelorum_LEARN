<?php

namespace App\Actions\Users;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use InvalidArgumentException;
use LogicException;
use Throwable;

class CreatePasswordResetLink
{
    /**
     * Einen Link zum Zurücksetzen des Passworts erzeugen (#57).
     *
     * Der Admin bekommt den Link immer zum Weitergeben, denn ohne Mailserver
     * kommt keine Mail an. Ist ein echter Mailer eingerichtet, geht zusätzlich
     * die normale Reset-Mail mit demselben Token raus; scheitert sie, bleibt
     * der Link trotzdem gültig. Ein neuer Link entwertet den vorherigen, weil
     * der Broker je E-Mail-Adresse nur einen Token hält.
     *
     * `$admin` ist null, wenn die Kommandozeile den Link anfordert; dort gibt
     * es keinen angemeldeten Admin und damit kein eigenes Konto auszuschließen.
     *
     * @return array{url: string, expires_at: CarbonImmutable, mailed: bool}
     */
    public function handle(User $user, ?User $admin = null): array
    {
        if ($admin !== null && $admin->is($user)) {
            throw new InvalidArgumentException(__('Change your own password under Settings.'));
        }

        $broker = Password::broker();

        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('The password broker cannot create tokens.');
        }

        $token = $broker->createToken($user);

        return [
            'url' => route('password.reset', ['token' => $token, 'email' => $user->email]),
            'expires_at' => CarbonImmutable::now()->addMinutes($this->expiryMinutes()),
            'mailed' => $this->mail($user, $token),
        ];
    }

    private function mail(User $user, string $token): bool
    {
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            return false;
        }

        try {
            $user->sendPasswordResetNotification($token);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Reset-Mail konnte nicht zugestellt werden.', [
                'user_id' => $user->id,
                // Nicht den Fehlertext: Er kann die Adresse enthalten (#76).
                'exception' => $exception::class,
                'code' => $exception->getCode(),
            ]);

            return false;
        }
    }

    private function expiryMinutes(): int
    {
        $broker = config('auth.defaults.passwords');

        return (int) config("auth.passwords.{$broker}.expire");
    }
}
