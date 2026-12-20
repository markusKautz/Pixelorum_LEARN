<?php

use App\Models\TeamInvitation;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    TeamInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired team invitations');

// Einladungsmails laufen über die Queue. Scheitert eine, stehen Adresse und
// Fehlertext in `failed_jobs`; 30 Tage reichen für die Fehlersuche (#76).
Schedule::command('queue:prune-failed', ['--hours' => 24 * 30])
    ->daily()
    ->description('Delete failed jobs older than 30 days');
