<?php

namespace App\Exceptions;

use Exception;

/**
 * Die Gruppe hat andere Teilnehmer_innen, als der Löschdialog genannt hat (#65).
 */
class GroupMembersChangedException extends Exception
{
    public function __construct()
    {
        parent::__construct('The members of the group changed since the deletion was confirmed.');
    }
}
