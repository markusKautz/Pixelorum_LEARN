<?php

use App\Enums\TeamRole;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\LessonCompletion;
use App\Models\Quiz;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

test('deleting a group removes it for good, along with memberships and invitations', function () {
    $group = Team::factory()->create(['name' => 'Lehrjahr 2026']);
    $learner = User::factory()->apprentice($group)->create();

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $group->id,
        'invited_by' => $this->admin->id,
    ]);

    $quiz = Quiz::factory()->published()->create();
    $quiz->teams()->attach($group);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.groups.settings', ['team' => $group])
        ->set('deleteConfirmation', 'Lehrjahr 2026')
        ->call('deleteGroup')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.groups.index'));

    // Hart, nicht soft: auch withTrashed findet die Zeile nicht mehr.
    expect(Team::withTrashed()->whereKey($group->id)->exists())->toBeFalse();

    $this->assertDatabaseMissing('team_members', ['team_id' => $group->id]);
    $this->assertDatabaseMissing('team_invitations', ['id' => $invitation->id]);
    $this->assertDatabaseMissing('quiz_team', ['team_id' => $group->id]);

    // Ohne Häkchen bleibt die Teilnehmer_in — gruppenlos, aber vorhanden.
    $this->assertDatabaseHas('users', ['id' => $learner->id]);
    expect($learner->fresh()->current_team_id)->toBeNull();

    // Und er ist über den „ohne Gruppe"-Filter wieder auffindbar.
    $ids = Livewire::actingAs($this->admin)
        ->test('pages::admin.users.index')
        ->set('groupFilter', User::NO_GROUP)
        ->instance()->users->pluck('id')->all();

    expect($ids)->toContain($learner->id);
});

test('the checkbox deletes the apprentice accounts as well', function () {
    $path = LearningPath::factory()->published()->verified()->create();
    $lesson = Lesson::factory()->for($path)->create();

    $group = Team::factory()->create(['name' => 'Lehrjahr 2026']);
    $first = User::factory()->apprentice($group)->create();
    $second = User::factory()->apprentice($group)->create();

    LessonCompletion::factory()->create(['user_id' => $first->id, 'lesson_id' => $lesson->id]);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.groups.settings', ['team' => $group])
        ->call('confirmDeleteGroup')
        ->set('deleteApprentices', true)
        ->set('deleteConfirmation', 'Lehrjahr 2026')
        ->call('deleteGroup')
        ->assertHasNoErrors();

    $this->assertDatabaseMissing('users', ['id' => $first->id]);
    $this->assertDatabaseMissing('users', ['id' => $second->id]);
    $this->assertDatabaseMissing('lesson_completions', ['user_id' => $first->id]);

    // Der Lerninhalt selbst bleibt.
    $this->assertDatabaseHas('lessons', ['id' => $lesson->id]);
});

test('a trainer inside the group is never deleted with it', function () {
    $group = Team::factory()->create(['name' => 'Lehrjahr 2026']);
    $learner = User::factory()->apprentice($group)->create();

    // Ein Admin, der per Einladung als `member` in der Gruppe steckt —
    // genau der Fall, den eine Filterung über die Pivot-Rolle verpassen würde.
    $trainer = User::factory()->admin()->create();
    $group->members()->attach($trainer, ['role' => TeamRole::Member->value]);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.groups.settings', ['team' => $group])
        ->call('confirmDeleteGroup')
        ->set('deleteApprentices', true)
        ->set('deleteConfirmation', 'Lehrjahr 2026')
        ->call('deleteGroup')
        ->assertHasNoErrors();

    $this->assertDatabaseMissing('users', ['id' => $learner->id]);
    $this->assertDatabaseHas('users', ['id' => $trainer->id]);
});

test('a mistyped group name deletes nothing', function () {
    $group = Team::factory()->create(['name' => 'Lehrjahr 2026']);
    $learner = User::factory()->apprentice($group)->create();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.groups.settings', ['team' => $group])
        ->set('deleteApprentices', true)
        ->set('deleteConfirmation', 'Lehrjahr 2025')
        ->call('deleteGroup')
        ->assertHasErrors('deleteConfirmation');

    $this->assertDatabaseHas('teams', ['id' => $group->id]);
    $this->assertDatabaseHas('users', ['id' => $learner->id]);
});

test('accounts that were not confirmed are never deleted', function (Closure $change) {
    $group = Team::factory()->create(['name' => 'Lehrjahr 2026']);
    $confirmed = User::factory()->apprentice($group)->create(['name' => 'Bestätigte Person']);

    $page = Livewire::actingAs($this->admin)
        ->test('pages::admin.groups.settings', ['team' => $group])
        ->call('confirmDeleteGroup')
        ->set('deleteApprentices', true)
        ->set('deleteConfirmation', 'Lehrjahr 2026');

    expect(Str::after($page->html(), 'data-test="delete-group-names"'))->toContain('Bestätigte Person');

    $change($group, $confirmed);
    $newcomer = User::factory()->apprentice($group)->create(['name' => 'Neue Person']);

    $page->call('deleteGroup')
        ->assertHasErrors('deleteConfirmation')
        ->assertSet('deleteConfirmation', '')
        ->assertSet('deleteApprentices', false)
        ->assertSet('confirmedApprenticeIds', $group->apprentices()->orderBy('name')->pluck('users.id')->all());

    expect(Team::whereKey($group->id)->exists())->toBeTrue()
        ->and(User::whereKey([$confirmed->id, $newcomer->id])->count())->toBe(2);

    // Nach erneuter Bestätigung geht es, dann auch mit dem neuen Konto.
    $page->set('deleteApprentices', true)
        ->set('deleteConfirmation', 'Lehrjahr 2026')
        ->call('deleteGroup')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.groups.index'));

    expect(User::whereKey($newcomer->id)->exists())->toBeFalse();
})->with([
    'someone joined' => [fn (Team $group, User $confirmed) => null],
    'same number, other person' => [fn (Team $group, User $confirmed) => $group->members()->detach($confirmed)],
]);

test('deleting only the group does not depend on the confirmed accounts', function () {
    $group = Team::factory()->create(['name' => 'Lehrjahr 2026']);

    $page = Livewire::actingAs($this->admin)
        ->test('pages::admin.groups.settings', ['team' => $group])
        ->call('confirmDeleteGroup')
        ->set('deleteConfirmation', 'Lehrjahr 2026');

    $newcomer = User::factory()->apprentice($group)->create();

    $page->call('deleteGroup')->assertHasNoErrors();

    expect(Team::withTrashed()->whereKey($group->id)->exists())->toBeFalse()
        ->and($newcomer->fresh())->not->toBeNull();
});

test('reopening the delete dialog starts from scratch', function () {
    $group = Team::factory()->create(['name' => 'Lehrjahr 2026']);
    User::factory()->apprentice($group)->create();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.groups.settings', ['team' => $group])
        // Der Knopf muss über den Server öffnen. Stünde hier wieder ein
        // `flux:modal.trigger`, liefe der Reset unten nie — der Rest des Tests
        // wäre dann grün, ohne dass die Oberfläche geschützt ist.
        ->assertSee('wire:click="confirmDeleteGroup"', escape: false)
        // Der Dialog steht scharf: Häkchen gesetzt, Name exakt getippt …
        ->set('deleteApprentices', true)
        ->set('deleteConfirmation', 'Lehrjahr 2026')
        // … dann bricht der Admin ab und öffnet ihn erneut.
        ->call('confirmDeleteGroup')
        ->assertHasNoErrors()
        ->assertSet('deleteConfirmation', '')
        ->assertSet('deleteApprentices', false);

    // Der eigentliche Schaden, gegen den das schützt: ein einzelner Klick auf
    // „Endgültig löschen" darf die Gruppe jetzt nicht treffen.
    $this->assertDatabaseHas('teams', ['id' => $group->id]);
});

test('an apprentice cannot open the delete dialog', function () {
    $group = Team::factory()->create(['name' => 'Lehrjahr 2026']);
    $learner = User::factory()->apprentice($group)->create();

    $page = Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.groups.settings', ['team' => $group]);

    $this->actingAs($learner);

    $page
        ->call('confirmDeleteGroup')
        ->assertForbidden();
});

test('an apprentice cannot delete a group', function () {
    $group = Team::factory()->create(['name' => 'Lehrjahr 2026']);
    $learner = User::factory()->apprentice($group)->create();

    $page = Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.groups.settings', ['team' => $group])
        ->set('deleteConfirmation', 'Lehrjahr 2026');

    $this->actingAs($learner);

    $page
        ->call('deleteGroup')
        ->assertForbidden();

    $this->assertDatabaseHas('teams', ['id' => $group->id]);
});

test('only invitations that can still be accepted are listed as open', function () {
    $group = Team::factory()->create();

    TeamInvitation::factory()->expiresIn(3)->create([
        'team_id' => $group->id,
        'invited_by' => $this->admin->id,
        'email' => 'offen@example.test',
    ]);
    TeamInvitation::factory()->expired()->create([
        'team_id' => $group->id,
        'invited_by' => $this->admin->id,
        'email' => 'abgelaufen@example.test',
    ]);
    TeamInvitation::factory()->accepted()->create([
        'team_id' => $group->id,
        'invited_by' => $this->admin->id,
        'email' => 'angenommen@example.test',
    ]);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.groups.show', ['team' => $group])
        ->assertSee('offen@example.test')
        ->assertDontSee('abgelaufen@example.test')
        ->assertDontSee('angenommen@example.test');
});

test('a pending invitation still reads as expiring in the future', function () {
    $group = Team::factory()->create();

    TeamInvitation::factory()->expiresIn(3)->create([
        'team_id' => $group->id,
        'invited_by' => $this->admin->id,
    ]);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.groups.show', ['team' => $group])
        ->assertSee('Läuft ab in');
});
