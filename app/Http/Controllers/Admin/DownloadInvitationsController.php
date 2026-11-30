<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Teams\BuildInvitationCsv;
use App\Http\Controllers\Controller;
use App\Models\Team;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadInvitationsController extends Controller
{
    /**
     * Die Aktivierungslinks einer Gruppe als CSV ausliefern.
     *
     * Die Datei enthält E-Mail-Adressen zusammen mit gültigen Zugangstokens und
     * ist damit wie eine Passwortliste zu behandeln. Sie entsteht deshalb bei
     * jedem Abruf neu und nur aus den Einladungen, die noch angenommen werden
     * können (#32). Angenommene, abgelaufene und zurückgezogene Einladungen
     * fehlen, ihre Links führen ohnehin ins Leere.
     */
    public function __invoke(Team $team, BuildInvitationCsv $csv): StreamedResponse
    {
        abort_if($team->is_personal, 404);

        Gate::authorize('inviteMember', $team);

        $invitations = $team->invitations()
            ->pending()
            ->with(['team', 'inviter'])
            ->oldest()
            ->get();

        return response()->streamDownload(
            function () use ($csv, $invitations): void {
                $handle = fopen('php://output', 'w');

                if ($handle === false) {
                    return;
                }

                $csv->write($handle, $invitations);

                fclose($handle);
            },
            "{$team->slug}-aktivierungslinks.csv",
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }
}
