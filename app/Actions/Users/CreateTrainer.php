<?php

namespace App\Actions\Users;

use App\Actions\Teams\CreateTeam;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CreateTrainer
{
    public function __construct(
        protected CreateUser $createUser,
        protected CreateTeam $createTeam,
    ) {}

    /**
     * Create a new, verified trainer account for the given groups (#83).
     *
     * Validieren muss der Aufrufer selbst, die Aktion legt nur an. Andere als
     * echte Gruppen fallen weg.
     *
     * @param  array<int, int|string>  $groupIds
     */
    public function handle(string $name, string $email, string $password, array $groupIds): User
    {
        return DB::transaction(function () use ($name, $email, $password, $groupIds): User {
            $user = $this->createUser->handle($name, $email, $password, verified: true);

            $user->forceFill(['is_trainer' => true])->save();

            $this->createTeam->handle($user, __(":name's Team", ['name' => $user->name]), isPersonal: true);

            $user->trainedTeams()->sync(Team::query()->groups()->whereKey($groupIds)->pluck('id')->all());

            return $user;
        });
    }
}
