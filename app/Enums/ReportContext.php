<?php

namespace App\Enums;

/**
 * Wo eine gemeldete Frage gerade zu sehen war.
 *
 * Dieselbe Frage erscheint als Zwischen-Check in der Lektion, im Übungsquiz
 * und im Quiz. Für die Korrektur macht das einen Unterschied: Im Quiz sieht
 * die Teilnehmer_in die Erklärung erst nach dem Antworten.
 */
enum ReportContext: string
{
    case Lesson = 'lesson';
    case Practice = 'practice';
    case Quiz = 'quiz';

    /**
     * Get the display label for the context.
     */
    public function label(): string
    {
        return __('enums.report_context.'.$this->value);
    }

    /**
     * The context of a question shown inside the given quiz.
     */
    public static function forQuiz(QuizKind $kind): self
    {
        return $kind === QuizKind::Practice ? self::Practice : self::Quiz;
    }
}
