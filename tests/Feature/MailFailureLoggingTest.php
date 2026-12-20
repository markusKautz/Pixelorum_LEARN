<?php

use App\Actions\Teams\SendInvitationNotification;
use App\Actions\Users\CreatePasswordResetLink;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

test('a failed mail is logged without the address or the raw error text', function (Closure $send, string $idKey) {
    config(['mail.default' => 'smtp']);
    Notification::shouldReceive('send')->andThrow(new RuntimeException('550 anna@example.com rejected', 550));
    $log = Log::spy();

    $id = $send();

    $log->shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => ! str_contains($message, 'anna@example.com')
            && $context === [$idKey => $id, 'exception' => RuntimeException::class, 'code' => 550],
    );
})->with([
    'invitation' => [function (): int {
        $invitation = TeamInvitation::factory()->create(['email' => 'anna@example.com']);

        expect(app(SendInvitationNotification::class)->handle($invitation))->toBeFalse();

        return $invitation->id;
    }, 'invitation_id'],
    'reset link' => [function (): int {
        $user = User::factory()->create(['email' => 'anna@example.com']);

        expect(app(CreatePasswordResetLink::class)->handle($user)['mailed'])->toBeFalse();

        return $user->id;
    }, 'user_id'],
]);
