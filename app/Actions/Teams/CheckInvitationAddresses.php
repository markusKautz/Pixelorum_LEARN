<?php

namespace App\Actions\Teams;

use App\Enums\InvitationImportStatus;
use App\Models\Team;

/**
 * Welche Adressen sich nicht (mehr) in eine Gruppe einladen lassen (#73).
 *
 * Die eine Quelle für Vorschau, Listenimport und Einzeleinladung. Fragt
 * gesammelt ab, weil eine Liste einen ganzen Jahrgang umfassen kann.
 */
class CheckInvitationAddresses
{
    /** Adressen je Abfrage, unter der Grenze für gebundene Werte. */
    private const CHUNK_SIZE = 500;

    /**
     * @param  array<int, string>  $emails  kleingeschrieben, wie sie auch gespeichert sind
     * @return array<string, InvitationImportStatus> nach Adresse; wer fehlt, lässt sich einladen
     */
    public function handle(Team $team, array $emails): array
    {
        $blocked = [];

        foreach (array_chunk(array_values(array_unique($emails)), self::CHUNK_SIZE) as $chunk) {
            foreach ($team->invitations()->pending()->whereIn('email', $chunk)->pluck('email') as $email) {
                $blocked[$email] = InvitationImportStatus::AlreadyInvited;
            }

            // Danach, damit eine Mitgliedschaft Vorrang vor einer offenen Einladung hat.
            foreach ($team->members()->whereIn('users.email', $chunk)->pluck('users.email') as $email) {
                $blocked[$email] = InvitationImportStatus::AlreadyMember;
            }
        }

        return $blocked;
    }
}
