<?php

use App\Enums\TeamRole;
use App\Models\LearningPath;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();

    $this->own = Team::factory()->create(['name' => 'Eigene Gruppe']);
    $this->foreign = Team::factory()->create(['name' => 'Fremde Gruppe']);
    $this->trainer = User::factory()->trainer($this->own)->create();
    $this->ownLearner = User::factory()->apprentice($this->own)->create(['name' => 'Eigene Person']);
    $this->foreignLearner = User::factory()->apprentice($this->foreign)->create(['name' => 'Fremde Person']);
});

test('a trainer reaches the pages of an assigned group only', function () {
    $this->actingAs($this->trainer);

    $this->get(route('dashboard'))->assertRedirect(route('admin.dashboard'));
    $this->get(route('admin.dashboard'))->assertOk()->assertSee(route('admin.users.index'))->assertSee(route('admin.learning-paths.index'))->assertDontSee(route('admin.quizzes.index'));
    $this->get(route('admin.groups.index'))->assertOk()->assertSee('Eigene Gruppe')->assertDontSee('Fremde Gruppe')->assertDontSee('new-group-button');

    foreach (['admin.groups.show', 'admin.groups.paths', 'admin.groups.analytics', 'admin.groups.invitations'] as $route) {
        $this->get(route($route, $this->own))->assertOk();
        $this->get(route($route, $this->foreign))->assertForbidden();
    }

    $this->get(route('admin.groups.show', $this->own))->assertDontSee(route('admin.groups.settings', $this->own))->assertDontSee('password-link')->assertDontSee(route('admin.groups.trainers', $this->own));
    $this->get(route('admin.groups.settings', $this->own))->assertForbidden();
    $this->get(route('admin.groups.trainers', $this->own))->assertForbidden();

    $this->get(route('admin.groups.learner', ['team' => $this->own, 'member' => $this->ownLearner]))->assertOk();
    $this->get(route('admin.groups.learner', ['team' => $this->foreign, 'member' => $this->foreignLearner]))->assertForbidden();
    $this->get(route('admin.groups.learner', ['team' => $this->own, 'member' => $this->foreignLearner]))->assertNotFound();
});

test('editing content stays closed to trainers', function (string $route) {
    $path = LearningPath::factory()->published()->verified()->create();

    $this->actingAs($this->trainer)->get(route($route, str_contains($route, 'index') || str_contains($route, 'create') ? [] : $path))->assertForbidden();
})->with([
    'admin.learning-paths.review', 'admin.learning-paths.export',
    'admin.questions.index', 'admin.questions.create', 'admin.quizzes.index',
]);

test('the dashboard counts only the assigned groups', function () {
    $dashboard = Livewire::actingAs($this->trainer)->test('pages::admin.dashboard')->instance();

    expect($dashboard->summaries)->toHaveCount(1)
        ->and($dashboard->learnerCount)->toBe(1);
});

test('a trainer cannot change or delete the group or its trainers', function (string $page, string $action, array $arguments = []) {
    $component = Livewire::actingAs(User::factory()->admin()->create())->test("pages::admin.groups.{$page}", ['team' => $this->own]);

    $this->actingAs($this->trainer);

    $component->call($action, ...$arguments)->assertForbidden();
})->with([
    ['settings', 'renameGroup'], ['settings', 'saveThreshold'], ['settings', 'toggleArchived'], ['settings', 'confirmDeleteGroup'], ['settings', 'deleteGroup'],
    ['trainers', 'assignTrainer'], ['trainers', 'unassignTrainer', [1]],
]);

test('trainers use the learning path pages to assign their own groups only', function () {
    $released = LearningPath::factory()->published()->verified()->create(['title' => 'Netzwerke', 'summary' => 'Kurz gesagt']);
    $draft = LearningPath::factory()->create(['title' => 'Entwurf']);
    $released->teams()->attach($this->foreign);

    $this->actingAs($this->trainer);

    $this->get(route('admin.learning-paths.index'))->assertOk()
        ->assertSee('Netzwerke')->assertDontSee('Entwurf')->assertSee('path-assign-button')
        ->assertDontSee('new-path-button')->assertDontSee('path-delete-button')->assertDontSee('path-groups-badge');
    $this->get(route('admin.learning-paths.edit', $draft))->assertForbidden();
    $this->get(route('admin.learning-paths.edit', $released))->assertOk()
        ->assertSee('Kurz gesagt')->assertSee('Eigene Gruppe')->assertDontSee('Fremde Gruppe')
        ->assertDontSee('path-form')->assertDontSee('delete-path-button')->assertDontSee('lesson-row');

    $page = fn () => Livewire::actingAs($this->trainer)->test('pages::admin.learning-paths.edit', ['learningPath' => $released]);

    $page()->call('toggleGroup', $this->own->id)->assertHasNoErrors();
    $page()->call('toggleGroup', $this->foreign->id)->assertNotFound();
    expect($released->teams()->pluck('teams.id')->sort()->values()->all())->toBe([$this->own->id, $this->foreign->id]);

    $page()->call('toggleGroup', $this->own->id)->call('assignAllGroups');
    expect($released->teams()->pluck('teams.id')->sort()->values()->all())->toBe([$this->own->id, $this->foreign->id]);

    foreach (['save', 'publish', 'deletePath', 'export'] as $action) {
        $page()->call($action)->assertForbidden();
    }
});

test('trainers see only the participants of their groups in the user list', function () {
    $this->actingAs($this->trainer)->get(route('admin.users.index'))->assertOk()
        ->assertSee('Eigene Person')->assertDontSee('Fremde Person')->assertDontSee('Fremde Gruppe')
        ->assertSee('user-password-link-button')->assertSee('user-analytics-button')
        ->assertDontSee('user-delete-button')->assertDontSee('user-edit-name-button')
        ->assertDontSee('create-admin-button')->assertDontSee('bulk-select');

    $list = fn () => Livewire::actingAs($this->trainer)->test('pages::admin.users.index');

    expect($list()->set('groupFilter', $this->foreign->id)->instance()->users->total())->toBe(0);

    // Direkt gesetzte IDs verraten nichts über fremde Konten.
    $list()->set('deletingId', $this->foreignLearner->id)->set('editingNameId', $this->foreignLearner->id)->assertDontSee('Fremde Person');

    $list()->call('editName', $this->ownLearner->id)->assertForbidden();
    $list()->call('confirmDelete', $this->ownLearner->id)->assertForbidden();
});

test('a trainer cannot create a group', function () {
    Livewire::actingAs($this->trainer)->test('pages::admin.groups.index')->set('name', 'Neu')->call('createGroup')->assertForbidden();
});

test('a trainer invites into an assigned group, always as a participant', function () {
    $modal = fn (Team $team) => Livewire::actingAs($this->trainer)
        ->test('pages::teams.invite-member-modal', ['team' => $team, 'roleSelectable' => false])
        ->set('inviteEmail', 'neu@example.com')
        ->set('inviteRole', TeamRole::Admin->value);

    $modal($this->own)->call('createInvitation')->assertHasNoErrors();
    $modal($this->foreign)->call('createInvitation')->assertForbidden();

    expect(TeamInvitation::sole())->team_id->toBe($this->own->id)->role->toBe(TeamRole::Member);

    expect(fn () => $modal($this->own)->set('roleSelectable', true))->toThrow('Cannot update locked property: [roleSelectable]');
});

test('a trainer imports lists and cancels invitations only in assigned groups', function () {
    $row = ['email' => 'neu@example.com', 'name' => null, 'status' => 'valid'];

    Livewire::actingAs($this->trainer)->test('pages::admin.groups.import-invitations-modal', ['team' => $this->own])->set('preview', [$row])->call('import')->assertHasNoErrors();
    Livewire::actingAs($this->trainer)->test('pages::admin.groups.import-invitations-modal', ['team' => $this->foreign])->set('preview', [$row])->call('import')->assertForbidden();

    $own = TeamInvitation::sole();
    $foreign = TeamInvitation::factory()->create(['team_id' => $this->foreign->id]);

    Livewire::actingAs($this->trainer)->test('pages::teams.cancel-invitation-modal', ['team' => $this->own, 'invitationCode' => $own->code])->call('cancelInvitation');
    Livewire::actingAs($this->trainer)->test('pages::teams.cancel-invitation-modal', ['team' => $this->foreign, 'invitationCode' => $foreign->code])->call('cancelInvitation')->assertForbidden();

    $this->assertModelMissing($own);
    $this->assertModelExists($foreign);
});

test('removing a participant keeps the account and works only in assigned groups', function () {
    $modal = fn (Team $team, User $member) => Livewire::actingAs($this->trainer)
        ->test('pages::teams.remove-member-modal', ['team' => $team, 'memberId' => $member->id]);

    $modal($this->own, $this->ownLearner)->call('removeMember')->assertHasNoErrors();
    $modal($this->foreign, $this->foreignLearner)->call('removeMember')->assertForbidden();

    $this->assertModelExists($this->ownLearner);
    expect($this->ownLearner->belongsToTeam($this->own))->toBeFalse()
        ->and($this->foreignLearner->belongsToTeam($this->foreign))->toBeTrue();
});

test('a trainer creates password links only for participants of assigned groups', function () {
    $admin = User::factory()->admin()->create();
    $otherTrainer = User::factory()->trainer($this->own)->create();
    // Auch als Mitglied der Gruppe bleiben Admins und Trainer_innen geschützt.
    $this->own->members()->attach([$admin->id => ['role' => 'member'], $otherTrainer->id => ['role' => 'member']]);

    $modal = fn () => Livewire::actingAs($this->trainer)->test('pages::admin.users.password-link-modal');

    $modal()->call('confirmPasswordLink', $this->ownLearner->id)->call('createPasswordLink')->assertNotSet('passwordLinkUrl', '');

    foreach ([$this->foreignLearner, $admin, $otherTrainer, $this->trainer] as $user) {
        $modal()->call('confirmPasswordLink', $user->id)->assertForbidden();
    }
});

test('a password link is refused once the person has left the group', function () {
    $modal = Livewire::actingAs($this->trainer)->test('pages::admin.users.password-link-modal')->call('confirmPasswordLink', $this->ownLearner->id);

    $this->own->members()->detach($this->ownLearner);

    $modal->call('createPasswordLink')->assertForbidden();
});

test('a trainer assigns and removes released paths of an assigned group', function () {
    $released = LearningPath::factory()->published()->verified()->create();
    $draft = LearningPath::factory()->create();

    $page = Livewire::actingAs($this->trainer)->test('pages::admin.groups.paths', ['team' => $this->own]);

    Livewire::actingAs($this->trainer)->test('pages::admin.groups.paths', ['team' => $this->own])->call('assignPath', $draft->id)->assertNotFound();
    $page->call('assignPath', $released->id)->assertHasNoErrors();
    expect($this->own->learningPaths()->pluck('learning_paths.id')->all())->toBe([$released->id]);

    $page->call('unassignPath', $released->id);
    expect($this->own->learningPaths()->count())->toBe(0);
});

test('withdrawing a group works at once, even in an open tab', function () {
    $pages = [
        Livewire::actingAs($this->trainer)->test('pages::admin.groups.show', ['team' => $this->own]),
        Livewire::actingAs($this->trainer)->test('pages::admin.groups.paths', ['team' => $this->own]),
        Livewire::actingAs($this->trainer)->test('pages::admin.analytics.group', ['team' => $this->own]),
        Livewire::actingAs($this->trainer)->test('pages::admin.analytics.learner', ['team' => $this->own, 'member' => $this->ownLearner]),
    ];

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.groups.trainers', ['team' => $this->own])
        ->call('unassignTrainer', $this->trainer->id);

    $this->actingAs($this->trainer);

    foreach ($pages as $page) {
        $page->call('$refresh')->assertForbidden();
    }
});

test('an admin creates a trainer with groups', function () {
    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.users.create-trainer-modal')
        ->set('name', 'Toni Trainer')
        ->set('email', 'Toni@Example.com')
        ->set('password', 'startpasswort')
        ->set('groupIds', [(string) $this->own->id])
        ->call('createTrainer')
        ->assertHasNoErrors();

    $created = User::firstWhere('email', 'toni@example.com');

    expect($created->is_trainer)->toBeTrue()
        ->and($created->is_admin)->toBeFalse()
        ->and($created->trainedTeams->modelKeys())->toBe([$this->own->id]);

    Livewire::actingAs($this->trainer)->test('pages::admin.users.create-trainer-modal')->call('createTrainer')->assertForbidden();
});

test('an admin changes the groups of a trainer afterwards', function () {
    $admin = User::factory()->admin()->create();
    $archived = Team::factory()->archived()->create();
    $this->trainer->trainedTeams()->attach($archived);

    Livewire::actingAs($admin)
        ->test('pages::admin.users.trainer-groups-modal')
        ->call('edit', $this->trainer->id)
        ->assertSet('groupIds', fn (array $ids): bool => collect($ids)->sort()->values()->all() === collect([$this->own->id, $archived->id])->map(strval(...))->sort()->values()->all())
        ->set('groupIds', [(string) $this->foreign->id, (string) $archived->id])
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('trainer-groups-updated');

    expect($this->trainer->trainedTeams()->pluck('teams.id')->sort()->values()->all())->toBe([$this->foreign->id, $archived->id]);

    $page = Livewire::actingAs($admin)->test('pages::admin.groups.trainers', ['team' => $this->own]);
    $page->set('trainerToAssign', $this->ownLearner->id)->call('assignTrainer')->assertHasErrors('trainerToAssign');
    $page->set('trainerToAssign', $this->trainer->id)->call('assignTrainer')->assertHasNoErrors();

    expect($this->trainer->trains($this->own))->toBeTrue();

    Livewire::actingAs($this->trainer)->test('pages::admin.users.trainer-groups-modal')->call('edit', $this->trainer->id)->assertForbidden();
});

test('trainers are no participants: no join, no bulk deletion', function () {
    $invitation = TeamInvitation::factory()->create(['team_id' => $this->own->id, 'email' => $this->trainer->email, 'expires_at' => now()->addDay()]);

    $this->actingAs($this->trainer)->get(URL::signedRoute('invitations.accept', ['invitation' => $invitation->code]));
    expect($this->trainer->belongsToTeam($this->own))->toBeFalse();

    $list = Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.users.index')
        ->assertSee(__('Group trainer'))
        ->set('selected', [$this->trainer->id, $this->ownLearner->id])
        ->instance();

    expect($list->selectedUsers->modelKeys())->toBe([$this->ownLearner->id]);
});

test('promoting a trainer to admin ends the trainer role', function () {
    $this->artisan('lapp:make-admin', ['email' => $this->trainer->email])->assertSuccessful();

    expect($this->trainer->fresh())->is_admin->toBeTrue()->is_trainer->toBeFalse()
        ->and($this->trainer->trainedTeams()->count())->toBe(0);
});
