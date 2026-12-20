<?php

use App\Actions\Users\CreatePasswordResetLink;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/**
 * Den Link so benutzen, wie die Person es täte: Token und Adresse aus der URL.
 */
function resetWithLink(string $url, string $password = 'Neues-Passwort-123'): TestResponse
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return test()->post(route('password.update'), [
        'token' => basename((string) parse_url($url, PHP_URL_PATH)),
        'email' => $query['email'],
        'password' => $password,
        'password_confirmation' => $password,
    ]);
}

test('an admin creates a link with which the person sets a new password', function () {
    $admin = User::factory()->admin()->create();
    $learner = User::factory()->apprentice(Team::factory()->create())->create();

    $component = Livewire::actingAs($admin)
        ->test('pages::admin.users.password-link-modal')
        ->call('confirmPasswordLink', $learner->id)
        ->assertSet('passwordLinkUrl', '')
        ->call('createPasswordLink')
        ->assertSet('passwordLinkMailed', false)
        ->assertSee(__('No email was sent. Pass the link on yourself.'));

    Auth::logout();

    resetWithLink($component->get('passwordLinkUrl'))->assertSessionHasNoErrors();

    expect(Hash::check('Neues-Passwort-123', $learner->fresh()->password))->toBeTrue();
});

test('an admin can create a link for another admin', function () {
    $admin = User::factory()->admin()->create();
    $otherAdmin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test('pages::admin.users.password-link-modal')
        ->call('confirmPasswordLink', $otherAdmin->id)
        ->call('createPasswordLink')
        ->assertNotSet('passwordLinkUrl', '');
});

test('an admin cannot create a link for their own account', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test('pages::admin.users.password-link-modal')
        ->call('confirmPasswordLink', $admin->id)
        ->assertForbidden();

    expect(fn () => app(CreatePasswordResetLink::class)->handle($admin, $admin))
        ->toThrow(InvalidArgumentException::class);
});

test('participants cannot create links', function () {
    $learner = User::factory()->apprentice(Team::factory()->create())->create();

    Livewire::actingAs($learner)
        ->test('pages::admin.users.password-link-modal')
        ->call('confirmPasswordLink', User::factory()->create()->id)
        ->assertForbidden();
});

test('a new link makes the previous one invalid', function () {
    $learner = User::factory()->create();
    $action = app(CreatePasswordResetLink::class);

    $first = $action->handle($learner);
    $second = $action->handle($learner);

    resetWithLink($first['url'])->assertSessionHasErrors('email');
    resetWithLink($second['url'])->assertSessionHasNoErrors();
});

test('a link is valid for 24 hours', function (int $minutes, bool $valid) {
    $this->freezeTime();

    $learner = User::factory()->create();

    $link = app(CreatePasswordResetLink::class)->handle($learner);

    expect($link['expires_at']->diffInMinutes(now()->toImmutable(), true))->toEqual(1440);

    $this->travel($minutes)->minutes();

    $response = resetWithLink($link['url']);

    $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('email');
})->with([
    'shortly before' => [1439, true],
    'after' => [1441, false],
]);

test('the reset email with the same link goes out only with a real mailer', function (string $mailer, bool $mailed) {
    Notification::fake();
    config(['mail.default' => $mailer]);

    $learner = User::factory()->create();

    $link = app(CreatePasswordResetLink::class)->handle($learner);

    expect($link['mailed'])->toBe($mailed);

    if ($mailed) {
        Notification::assertSentTo($learner, ResetPassword::class, fn (ResetPassword $notification): bool => str_contains($link['url'], $notification->token));
    } else {
        Notification::assertNothingSent();
    }
})->with([
    'smtp' => ['smtp', true],
    'log' => ['log', false],
]);

test('a failed reset email still returns a working link', function () {
    config(['mail.default' => 'smtp']);
    Notification::shouldReceive('send')->andThrow(new RuntimeException('Mailserver nicht erreichbar'));

    $learner = User::factory()->create();

    $link = app(CreatePasswordResetLink::class)->handle($learner);

    expect($link['mailed'])->toBeFalse();

    resetWithLink($link['url'])->assertSessionHasNoErrors();
});

test('setting a new password signs out the other sessions of the account', function () {
    config(['session.driver' => 'database']);

    $learner = User::factory()->create();
    $other = User::factory()->create();

    foreach ([[$learner, 'a'], [$learner, 'b'], [$other, 'c']] as [$user, $id]) {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);
    }

    $link = app(CreatePasswordResetLink::class)->handle($learner);

    resetWithLink($link['url'])->assertSessionHasNoErrors();

    expect(DB::table('sessions')->where('user_id', $learner->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $other->id)->count())->toBe(1);
});
