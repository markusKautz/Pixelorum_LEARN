<?php

use App\Models\User;

test('the command prints a reset link for a known address', function () {
    $user = User::factory()->create(['email' => 'anna@example.com']);

    $this->artisan('lapp:password-link', ['email' => 'Anna@Example.com'])
        ->expectsOutputToContain('Link für anna@example.com')
        ->expectsOutputToContain(url('reset-password').'/')
        ->assertSuccessful();

    $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
});

test('the command fails for an unknown address', function () {
    $this->artisan('lapp:password-link', ['email' => 'niemand@example.com'])
        ->expectsOutputToContain('Kein Konto')
        ->assertFailed();
});
