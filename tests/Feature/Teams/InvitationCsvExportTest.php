<?php

use App\Actions\Teams\BuildInvitationCsv;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

test('the header row names all eight columns', function () {
    $header = app(BuildInvitationCsv::class)->header();

    expect($header)->toHaveCount(8)
        ->and($header[1])->toBe(__('Email'))
        ->and($header[2])->toBe(__('Name'))
        ->and($header[4])->toBe(__('Activation link'));
});

test('a row carries the preset name and stays empty without one', function () {
    $build = app(BuildInvitationCsv::class);

    $named = TeamInvitation::factory()->create(['name' => 'Anna Muster']);
    $unnamed = TeamInvitation::factory()->create();

    expect($build->row($named)[2])->toBe('Anna Muster')
        ->and($build->row($unnamed)[2])->toBe('');
});

test('a row carries a link that passes signature validation', function () {
    $team = Team::factory()->create(['name' => 'Teilnehmer_innen 2026']);
    $inviter = User::factory()->create(['name' => 'Markus']);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'invited_by' => $inviter->id,
        'email' => 'anna@example.at',
        'expires_at' => now()->addDays(30),
    ]);

    $row = app(BuildInvitationCsv::class)->row($invitation);

    expect($row[0])->toBe('Teilnehmer_innen 2026')
        ->and($row[1])->toBe('anna@example.at')
        ->and($row[7])->toBe('Markus')
        ->and($row[4])->toStartWith(config('app.url'))
        ->and($row[4])->toContain($invitation->code);

    $request = Request::create($row[4]);

    expect(URL::hasValidSignature($request))->toBeTrue();
});

test('dates use the format the group leader reads on paper', function () {
    $invitation = TeamInvitation::factory()->create([
        'expires_at' => now()->setDate(2026, 9, 17)->setTime(9, 14),
    ]);

    $invitation->forceFill(['created_at' => now()->setDate(2026, 8, 18)->setTime(9, 14)])->save();

    $row = app(BuildInvitationCsv::class)->row($invitation->fresh());

    expect($row[5])->toBe('18.08.2026 09:14')
        ->and($row[6])->toBe('17.09.2026 09:14');
});

test('an invitation without an expiry leaves the column empty instead of failing', function () {
    $invitation = TeamInvitation::factory()->create(['expires_at' => null]);

    expect(app(BuildInvitationCsv::class)->row($invitation)[6])->toBe('');
});

/**
 * Write the given invitations into an in-memory file and return its contents.
 *
 * @param  list<TeamInvitation>  $invitations
 */
function invitationCsv(array $invitations): string
{
    $handle = fopen('php://memory', 'w+');
    app(BuildInvitationCsv::class)->write($handle, $invitations);
    rewind($handle);
    $contents = stream_get_contents($handle);
    fclose($handle);

    return $contents;
}

test('the file starts with a BOM and a single header row', function () {
    $team = Team::factory()->create();

    $contents = invitationCsv([
        TeamInvitation::factory()->create(['team_id' => $team->id]),
        TeamInvitation::factory()->create(['team_id' => $team->id]),
    ]);

    $lines = array_filter(explode("\r\n", $contents));

    expect($contents)->toStartWith(BuildInvitationCsv::BOM)
        ->and($lines)->toHaveCount(3)
        ->and(substr_count($contents, __('Activation link')))->toBe(1);
});

test('a separator inside the group name does not tear the columns apart', function () {
    $team = Team::factory()->create(['name' => 'HTL; Abend "2026"']);

    $handle = fopen('php://memory', 'w+');
    fwrite($handle, invitationCsv([TeamInvitation::factory()->create(['team_id' => $team->id])]));
    rewind($handle);
    fgetcsv($handle, escape: '', separator: ';');
    $row = fgetcsv($handle, escape: '', separator: ';');
    fclose($handle);

    expect($row[0])->toBe('HTL; Abend "2026"')
        ->and($row)->toHaveCount(8);
});
