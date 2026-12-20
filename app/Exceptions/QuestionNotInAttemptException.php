<?php

namespace App\Exceptions;

use Exception;

/**
 * Die Frage gehört nicht zu dem Versuch, für den geantwortet wurde (#63).
 */
class QuestionNotInAttemptException extends Exception
{
    public function __construct()
    {
        parent::__construct('The question does not belong to this attempt.');
    }
}
