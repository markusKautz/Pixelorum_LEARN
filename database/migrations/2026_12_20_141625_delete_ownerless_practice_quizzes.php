<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Übungsquizze gelöschter Konten entfernen (#74).
 *
 * Bis hierher ließ DeleteUser das persönliche Übungsquiz stehen, der
 * Fremdschlüssel setzte nur `created_by` auf NULL. Ohne Besitzer_in kommt
 * niemand mehr heran, und Versuche gibt es nicht mehr, weil sie mit dem Konto
 * verschwinden. Die Fragenzuordnungen nimmt der Fremdschlüssel mit.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('quizzes')
            ->where('kind', 'practice')
            ->whereNull('created_by')
            ->whereNotExists(fn (Builder $query) => $query
                ->from('quiz_attempts')
                ->whereColumn('quiz_attempts.quiz_id', 'quizzes.id'))
            ->delete();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Gelöschte Daten lassen sich nicht wiederherstellen.
    }
};
