<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Stabile Schlüssel für Lektionen, Blöcke, Fragen und Optionen (#8).
 *
 * Der Bestand wird in PHP befüllt statt mit `gen_random_uuid()`, damit
 * PostgreSQL und SQLite denselben Weg gehen.
 *
 * **Kein `->change()`:** Unter SQLite baut Laravel dafür die Tabelle über
 * `DROP TABLE` neu auf. Dabei greifen die Fremdschlüssel-Aktionen der
 * abhängigen Tabellen: Blöcke einer Lektion würden gelöscht, Zwischen-Checks
 * verlören ihre Lektion. `NOT NULL` setzt die Migration deshalb nur unter
 * PostgreSQL, wo es ein einfaches `ALTER COLUMN` ist. Unter SQLite vergeben
 * die Modelle den Schlüssel beim Anlegen selbst (`HasUuids`).
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const array TABLES = ['lessons', 'lesson_blocks', 'questions', 'question_options'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->uuid('content_key')->nullable()->after('id');
            });

            DB::table($tableName)->orderBy('id')->chunkById(500, function ($rows) use ($tableName): void {
                foreach ($rows as $row) {
                    DB::table($tableName)->where('id', $row->id)->update(['content_key' => (string) Str::uuid7()]);
                }
            });

            Schema::table($tableName, function (Blueprint $table): void {
                $table->unique('content_key');
            });

            if (DB::getDriverName() === 'pgsql') {
                DB::statement("ALTER TABLE {$tableName} ALTER COLUMN content_key SET NOT NULL");
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropUnique(['content_key']);
            });

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('content_key');
            });
        }
    }
};
