<?php

namespace App\Console\Commands;

use App\Actions\Users\CreatePasswordResetLink;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('lapp:password-link {email : E-Mail-Adresse des Kontos}')]
#[Description('Gibt einen Link zum Zurücksetzen des Passworts aus, als Notweg ohne Oberfläche')]
class PasswordLink extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(CreatePasswordResetLink $createPasswordResetLink): int
    {
        $email = Str::lower((string) $this->argument('email'));

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->components->error("Kein Konto mit der Adresse {$email}.");

            return self::FAILURE;
        }

        $link = $createPasswordResetLink->handle($user);

        $this->components->info("Link für {$user->email}, gültig bis {$link['expires_at']->format('d.m.Y H:i')}:");
        $this->line($link['url']);

        if ($link['mailed']) {
            $this->components->info('Die Reset-Mail wurde zusätzlich verschickt.');
        }

        return self::SUCCESS;
    }
}
