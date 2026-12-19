<?php

namespace App\Exceptions;

use App\Actions\Content\LearningPathUpdatePlan;
use Exception;

/**
 * Der Pfad hat sich zwischen Vorschau und Anwenden geändert (#25).
 *
 * Trägt den neuen Abgleich, damit die Oberfläche ihn statt der alten
 * Vorschau zeigt. Geschrieben wurde nichts.
 */
class LearningPathUpdateChangedException extends Exception
{
    public function __construct(public readonly LearningPathUpdatePlan $plan)
    {
        parent::__construct('The learning path changed since the preview.');
    }
}
