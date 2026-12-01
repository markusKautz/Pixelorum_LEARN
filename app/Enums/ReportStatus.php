<?php

namespace App\Enums;

/**
 * Wie ein Admin eine Meldung abgeschlossen hat (#24, Entscheidung 6).
 */
enum ReportStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved';
    case Dismissed = 'dismissed';

    /**
     * Get the display label for the status.
     */
    public function label(): string
    {
        return __('enums.report_status.'.$this->value);
    }

    /**
     * Get the badge color for the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Open => 'amber',
            self::Resolved => 'green',
            self::Dismissed => 'zinc',
        };
    }
}
