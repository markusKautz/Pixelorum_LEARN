<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Welche Gruppen eine Trainer_in betreut (#83).
     *
     * Nicht über `team_members`: Mitglieder gelten dort als Teilnehmer_innen
     * und zählen in den Auswertungen mit.
     */
    public function up(): void
    {
        Schema::create('team_trainer', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('team_trainer');
    }
};
