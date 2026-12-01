<?php

namespace App\Enums;

/**
 * Was an einem Block oder einer Frage nicht stimmt (#24, Entscheidung 2).
 *
 * Bewusst ohne „Sonstiges“: Eine Meldung soll sich ohne Freitext einordnen
 * lassen. Die letzten beiden Kategorien gibt es nur bei Fragen.
 */
enum ReportCategory: string
{
    case FactuallyWrong = 'factually_wrong';
    case Unclear = 'unclear';
    case DisplayBroken = 'display_broken';
    case Ambiguous = 'ambiguous';
    case WrongSolution = 'wrong_solution';

    /**
     * Get the display label for the category.
     */
    public function label(): string
    {
        return __('enums.report_category.'.$this->value);
    }

    /**
     * The categories a learner may pick for a content block.
     *
     * @return list<self>
     */
    public static function forBlock(): array
    {
        return [self::FactuallyWrong, self::Unclear, self::DisplayBroken];
    }

    /**
     * The categories a learner may pick for a question.
     *
     * @return list<self>
     */
    public static function forQuestion(): array
    {
        return self::cases();
    }
}
