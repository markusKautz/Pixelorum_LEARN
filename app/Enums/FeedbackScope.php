<?php

namespace App\Enums;

/**
 * Welche Meldungen ein Export mitnimmt (#25).
 *
 * Ohne Angabe gilt `None`, damit Sicherungen und bestehende Links gleich
 * bleiben. Im Export-Dialog ist `Open` vorgewählt.
 */
enum FeedbackScope: string
{
    case None = 'none';
    case Open = 'open';
    case All = 'all';

    /**
     * Get the display label for the scope.
     */
    public function label(): string
    {
        return __('enums.feedback_scope.'.$this->value);
    }

    /**
     * The report statuses this scope exports.
     *
     * @return list<ReportStatus>
     */
    public function statuses(): array
    {
        return match ($this) {
            self::None => [],
            self::Open => [ReportStatus::Open],
            self::All => ReportStatus::cases(),
        };
    }
}
