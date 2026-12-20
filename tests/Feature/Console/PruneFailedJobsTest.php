<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('the daily schedule deletes failed jobs after 30 days', function () {
    $this->travelTo(now()->startOfDay());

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

    $this->artisan('schedule:run')->assertSuccessful();

    expect(DB::table('failed_jobs')->pluck('queue')->all())->toBe(['neu']);
});
