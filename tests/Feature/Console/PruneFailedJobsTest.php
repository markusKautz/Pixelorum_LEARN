<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('the daily schedule deletes failed jobs after 30 days', function () {
    foreach (['alt' => 31, 'neu' => 29] as $queue => $days) {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => $queue,
            'payload' => '{}',
            'exception' => 'Fehler',
            'failed_at' => now()->subDays($days),
        ]);
    }

    $event = collect(app(Schedule::class)->events())
        ->sole(fn (Event $event): bool => $event->description === 'Delete failed jobs older than 30 days');

    expect($event->expression)->toBe('0 0 * * *');

    // Den geplanten Befehl samt seiner Optionen ausführen, ohne eigenen Prozess.
    $this->artisan(Str::after($event->command, "'artisan' "))->assertSuccessful();

    expect(DB::table('failed_jobs')->pluck('queue')->all())->toBe(['neu']);
});
