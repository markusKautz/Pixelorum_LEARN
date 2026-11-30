<?php

use App\Actions\Teams\BuildInvitationCsv;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');

    $this->admin = User::factory()->admin()->create();
    $this->group = Team::factory()->create(['name' => 'Lehrjahr 2026']);
});

test('the admin downloads the activation links as a csv', function () {
    $invitation = TeamInvitation::factory()->create(['team_id' => $this->group->id]);

    $response = $this->actingAs($this->admin)
        ->get(route('admin.groups.invitations', ['team' => $this->group->slug]));

    $response->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8')
        ->assertDownload("{$this->group->slug}-aktivierungslinks.csv");

    expect($response->streamedContent())->toContain($invitation->email)
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
});

test('the download lists only invitations that can still be accepted', function () {
    TeamInvitation::factory()->expiresIn(3)->create(['team_id' => $this->group->id, 'email' => 'offen@example.at']);
    TeamInvitation::factory()->accepted()->create(['team_id' => $this->group->id, 'email' => 'angenommen@example.at']);
    TeamInvitation::factory()->expired()->create(['team_id' => $this->group->id, 'email' => 'abgelaufen@example.at']);

    $content = $this->actingAs($this->admin)
        ->get(route('admin.groups.invitations', ['team' => $this->group->slug]))
        ->streamedContent();

    expect($content)->toContain('offen@example.at')
        ->not->toContain('angenommen@example.at')
        ->not->toContain('abgelaufen@example.at');
});

test('a group without open invitations gets just the header row', function () {
    $content = $this->actingAs($this->admin)
        ->get(route('admin.groups.invitations', ['team' => $this->group->slug]))
        ->streamedContent();

    $lines = array_values(array_filter(explode("\r\n", $content)));

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toStartWith(BuildInvitationCsv::BOM.__('Group'));
});

test('a withdrawn invitation leaves the download and its link goes nowhere', function () {
    $invitation = TeamInvitation::factory()->create(['team_id' => $this->group->id, 'email' => 'zurueck@example.at']);
    $link = app(BuildInvitationCsv::class)->link($invitation);

    $invitation->delete();

    $content = $this->actingAs($this->admin)
        ->get(route('admin.groups.invitations', ['team' => $this->group->slug]))
        ->streamedContent();

    expect($content)->not->toContain('zurueck@example.at');

    auth()->logout();

    $this->get($link)->assertNotFound();
});

test('an apprentice cannot download the links', function () {
    $apprentice = User::factory()->apprentice($this->group)->create();

    $this->actingAs($apprentice)
        ->get(route('admin.groups.invitations', ['team' => $this->group->slug]))
        ->assertForbidden();
});

test('a guest is sent to the login', function () {
    $this->get(route('admin.groups.invitations', ['team' => $this->group->slug]))
        ->assertRedirect(route('login'));
});

test('a personal team has no link list', function () {
    $personal = Team::factory()->personal()->create();

    $this->actingAs($this->admin)
        ->get(route('admin.groups.invitations', ['team' => $personal->slug]))
        ->assertNotFound();
});
