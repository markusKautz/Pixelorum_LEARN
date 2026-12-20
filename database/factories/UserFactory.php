<?php

namespace Database\Factories;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ];
    }

    /**
     * Configure the model factory.
     */
    public function configure(): static
    {
        return $this->afterCreating(function ($user) {
            $team = Team::factory()->personal()->create([
                'name' => $user->name."'s Team",
            ]);

            $team->members()->attach($user, [
                'role' => TeamRole::Owner->value,
            ]);

            $user->switchTeam($team);
        });
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model is an apprentice: member of exactly one
     * group and without a personal team (Konzept c).
     *
     * The personal team from configure() is removed afterwards because
     * factory callbacks cannot be unregistered by states.
     */
    public function apprentice(?Team $group = null): static
    {
        return $this->afterCreating(function (User $user) use ($group) {
            $group ??= Team::factory()->create();

            $group->members()->attach($user, ['role' => TeamRole::Member->value]);

            $user->switchTeam($group);

            $personalTeam = $user->personalTeam();

            if ($personalTeam !== null) {
                $personalTeam->members()->detach($user);
                $personalTeam->delete();
            }
        });
    }

    /**
     * Indicate that the model is a global admin.
     */
    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_admin' => true,
        ]);
    }

    /**
     * Indicate that the model is a trainer of the given groups (#83).
     */
    public function trainer(Team ...$groups): static
    {
        return $this->state(fn (array $attributes) => ['is_trainer' => true])
            ->afterCreating(fn (User $user) => $user->trainedTeams()->attach(array_column($groups, 'id')));
    }

    /**
     * Indicate that the model's name was set by an admin and is locked.
     */
    public function nameLocked(): static
    {
        return $this->state(fn (array $attributes) => [
            'name_locked' => true,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
