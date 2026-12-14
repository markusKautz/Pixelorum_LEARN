<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Stabiler Schlüssel für Meldungen (#25), damit ein exportierter Pfad seine
 * Meldungen beim Wiederhochladen zuordnen kann.
 *
 * Wie `add_content_key_to_content_tables`: befüllen in PHP, kein `->change()`
 * (unter SQLite baute das die Tabelle per `DROP TABLE` neu auf), `NOT NULL`
 * nur unter PostgreSQL.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('problem_reports', function (Blueprint $table): void {
            $table->uuid('content_key')->nullable()->after('id');
        });

        DB::table('problem_reports')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('problem_reports')->where('id', $row->id)->update(['content_key' => (string) Str::uuid7()]);
            }
        });

        Schema::table('problem_reports', function (Blueprint $table): void {
            $table->unique('content_key');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE problem_reports ALTER COLUMN content_key SET NOT NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('problem_reports', function (Blueprint $table): void {
            $table->dropUnique(['content_key']);
        });

        Schema::table('problem_reports', function (Blueprint $table): void {
            $table->dropColumn('content_key');
        });
    }
};
