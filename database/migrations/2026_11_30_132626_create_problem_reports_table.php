<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Meldungen zu einem Block oder einer Frage (#24). Bewusst ohne `user_id`
     * und `team_id`: Jede Meldung ist anonym, auch nicht nur verborgen.
     * Welche Person meldet, weiß nur das Rate-Limit, und das nur für eine Stunde
     * im Cache. Genau eines von `lesson_block_id` und `question_id` ist gesetzt;
     * das prüft `SubmitProblemReport`, weil Laravel keine Check-Constraints für
     * beide Treiber anbietet.
     */
    public function up(): void
    {
        Schema::create('problem_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_block_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('learning_path_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('category');
            $table->string('context')->nullable();
            $table->text('message')->nullable();
            $table->string('status')->default('open');
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution_note')->nullable();
            $table->timestamps();

            $table->index(['learning_path_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('problem_reports');
    }
};
