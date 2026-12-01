<?php

namespace App\Actions\Learning;

use App\Enums\LessonBlockType;
use App\Enums\ReportCategory;
use App\Enums\ReportContext;
use App\Models\LearningPath;
use App\Models\LessonBlock;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Legt eine Meldung zu einem Block oder einer Frage an (#24).
 *
 * Die Meldung trägt weder Person noch Gruppe (Entscheidung 2026-11-30). Wer
 * meldet, braucht die Action trotzdem: für die Zugriffsprüfung und das
 * Rate-Limit. Beides lebt nur für die Dauer der Prüfung bzw. eine Stunde im
 * Cache und landet nicht in der Meldung.
 *
 * Alle Prüfungen stehen hier und nicht im Livewire-Component, weil ein
 * Request die Oberfläche umgehen kann: Das Icon fehlt bei Admins und bei
 * abgeschalteten Meldungen, die Action weist beides trotzdem ab.
 */
class SubmitProblemReport
{
    public const MAX_MESSAGE_LENGTH = 1000;

    public const MAX_REPORTS_PER_HOUR = 10;

    /**
     * Validate the report and store it without any reference to the reporter.
     *
     * @param  Quiz|null  $quiz  Das Quiz, in dem die Frage gezeigt wurde; Pflicht außerhalb der Lektion.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(
        User $user,
        LessonBlock|Question $target,
        ReportCategory $category,
        ?string $message,
        ?ReportContext $context = null,
        ?Quiz $quiz = null,
    ): ProblemReport {
        // Admins korrigieren im Editor und haben keine Gruppe (M7).
        if ($user->is_admin) {
            throw new AuthorizationException;
        }

        $path = $target instanceof LessonBlock
            ? $this->authorizeBlock($user, $target)
            : $this->authorizeQuestion($user, $target, $context, $quiz);

        if ($path !== null && ! $path->feedback_enabled) {
            throw new AuthorizationException;
        }

        $allowed = $target instanceof LessonBlock ? ReportCategory::forBlock() : ReportCategory::forQuestion();

        if (! in_array($category, $allowed, true)) {
            throw ValidationException::withMessages(['category' => __('This category does not fit here.')]);
        }

        $message = trim((string) $message);

        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            throw ValidationException::withMessages([
                'message' => __('validation.max.string', ['attribute' => __('Message'), 'max' => self::MAX_MESSAGE_LENGTH]),
            ]);
        }

        $key = "problem-report:{$user->id}";

        if (RateLimiter::tooManyAttempts($key, self::MAX_REPORTS_PER_HOUR)) {
            throw ValidationException::withMessages(['message' => __('You have sent many reports in a short time. Please try again later.')]);
        }

        RateLimiter::hit($key, 3600);

        return ProblemReport::create([
            'lesson_block_id' => $target instanceof LessonBlock ? $target->id : null,
            'question_id' => $target instanceof Question ? $target->id : null,
            'learning_path_id' => $path?->id,
            'category' => $category,
            'context' => $target instanceof Question ? $context : null,
            'message' => $message === '' ? null : $message,
        ]);
    }

    /**
     * Der Block muss in einem Pfad liegen, den die Person sehen darf.
     *
     * Abschnittstrenner sind kein Ziel: Sie zeigen nur eine Überschrift, und
     * die Lektion blendet für sie kein Icon ein.
     *
     * @throws AuthorizationException
     */
    protected function authorizeBlock(User $user, LessonBlock $block): LearningPath
    {
        $path = $block->lesson->learningPath;

        if ($block->type === LessonBlockType::SectionBreak || $path === null || ! Gate::forUser($user)->allows('view', $path)) {
            throw new AuthorizationException;
        }

        return $path;
    }

    /**
     * Die Frage muss dort stehen, wo die Person sie angeblich gesehen hat.
     *
     * In der Lektion ist das ein Zwischen-Check eines sichtbaren Pfades. In
     * Quiz und Übung entscheidet das Quiz: Freie Quizze mischen Fragen aus
     * mehreren Pfaden oder ganz ohne Pfad, sichtbar sind sie über ihre Ausgabe
     * an die Gruppe. Gibt die Frage keinen Pfad her, bleibt `learning_path_id`
     * leer und es gilt kein Schalter `feedback_enabled`.
     *
     * @throws AuthorizationException
     */
    protected function authorizeQuestion(User $user, Question $question, ?ReportContext $context, ?Quiz $quiz): ?LearningPath
    {
        if ($context === ReportContext::Lesson) {
            $path = $question->learningPath;

            if ($question->lesson_id === null || $path === null || ! Gate::forUser($user)->allows('view', $path)) {
                throw new AuthorizationException;
            }

            return $path;
        }

        if ($quiz === null
            || $context !== ReportContext::forQuiz($quiz->kind)
            || ! Gate::forUser($user)->allows('view', $quiz)
            || ! $quiz->questions()->whereKey($question->id)->exists()) {
            throw new AuthorizationException;
        }

        return $question->learningPath;
    }
}
