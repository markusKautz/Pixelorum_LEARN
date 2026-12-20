<?php

namespace App\Rules;

use App\Actions\Teams\CheckInvitationAddresses;
use App\Enums\InvitationImportStatus;
use App\Models\Team;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class UniqueTeamInvitation implements ValidationRule
{
    public function __construct(protected Team $team)
    {
        //
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Gespeicherte E-Mails sind durchgängig kleingeschrieben (Mutator
        // auf User und TeamInvitation), nur die Eingabe muss normalisiert werden.
        $email = strtolower($value);

        $status = app(CheckInvitationAddresses::class)->handle($this->team, [$email])[$email] ?? null;

        match ($status) {
            null => null,
            InvitationImportStatus::AlreadyMember => $fail(__('This user is already a member of the team.')),
            default => $fail(__('An invitation has already been sent to this email address.')),
        };
    }
}
