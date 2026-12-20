<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Wie die übrigen Policies ohne Admins formuliert: die passieren den
 * Gate::before-Kurzschluss. Ob ein Konto löschbar ist, steht deshalb nicht
 * hier, sondern in {@see User::isDeletableBy()}.
 */
class UserPolicy
{
    /**
     * Darf `$user` einen Passwort-Link für `$target` erstellen (#83)?
     *
     * Trainer_innen nur für Teilnehmer_innen ihrer Gruppen. Mit dem Link lässt
     * sich ein Konto übernehmen; für Admins und andere Trainer_innen wäre er
     * ein Weg zu mehr Rechten.
     */
    public function createPasswordLink(User $user, User $target): bool
    {
        return $user->is_trainer
            && ! $target->is_admin
            && ! $target->is_trainer
            && $user->trainedTeams()
                ->whereHas('members', fn (Builder $members) => $members->whereKey($target->id))
                ->exists();
    }
}
