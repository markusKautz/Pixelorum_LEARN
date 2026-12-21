<?php

namespace App\Exceptions;

use Exception;

/**
 * Die offene Übungsrunde ist nicht die, deren Verwerfen bestätigt wurde (#98).
 */
class OpenPracticeRoundChangedException extends Exception
{
    public function __construct()
    {
        parent::__construct('The open practice round is not the one that was confirmed.');
    }
}
