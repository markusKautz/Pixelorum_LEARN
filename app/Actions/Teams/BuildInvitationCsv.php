<?php

namespace App\Actions\Teams;

use App\Models\TeamInvitation;
use Illuminate\Support\Facades\URL;

/**
 * Die Aktivierungslinks einer Gruppe als CSV.
 *
 * Der Aktivierungslink ist keine Eigenheit der E-Mail: er entsteht auch dort
 * aus `URL::signedRoute('invitations.accept', …)`. Weil die CSV denselben Link
 * transportiert, wird er hier einmal gebaut. Die Datei entsteht bei jedem
 * Download neu aus der Datenbank und liegt nirgends auf der Platte (#32): Sie
 * enthält gültige Zugangslinks, und eine dauerhafte Kopie wäre eine
 * Passwortliste mehr.
 */
class BuildInvitationCsv
{
    /** Das Datumsformat, das der Admin auf Papier und in Excel liest. */
    public const DATE_FORMAT = 'd.m.Y H:i';

    /** Trennzeichen und BOM sind auf das deutschsprachige Excel abgestimmt. */
    public const SEPARATOR = ';';

    public const BOM = "\u{FEFF}";

    /**
     * BOM, Kopfzeile und je Einladung eine Zeile auf einen offenen Handle schreiben.
     *
     * @param  resource  $handle
     * @param  iterable<TeamInvitation>  $invitations
     */
    public function write($handle, iterable $invitations): void
    {
        fwrite($handle, self::BOM);

        $this->writeRow($handle, $this->header());

        foreach ($invitations as $invitation) {
            $this->writeRow($handle, $this->row($invitation));
        }
    }

    /**
     * Die Kopfzeile der Datei.
     *
     * @return array<int, string>
     */
    public function header(): array
    {
        return [
            __('Group'),
            __('Email'),
            __('Name'),
            __('Role'),
            __('Activation link'),
            __('Invited at'),
            __('Valid until'),
            __('Invited by'),
        ];
    }

    /**
     * Eine Einladung als Zeile.
     *
     * @return array<int, string>
     */
    public function row(TeamInvitation $invitation): array
    {
        $invitation->loadMissing(['team', 'inviter']);

        return [
            $invitation->team->name,
            $invitation->email,
            $invitation->name ?? '',
            $invitation->role->label(),
            $this->link($invitation),
            $invitation->created_at?->format(self::DATE_FORMAT) ?? '',
            $invitation->expires_at?->format(self::DATE_FORMAT) ?? '',
            $invitation->inviter->name,
        ];
    }

    /**
     * Der signierte Aktivierungslink, exakt so wie ihn die E-Mail versendet.
     *
     * Bewusst ohne Ablaufparameter: die Signatur selbst verfällt nie, die
     * Gültigkeit kommt allein aus `expires_at`. Sonst hätte ein Link zwei
     * Ablaufzeiten, die auseinanderlaufen können.
     */
    public function link(TeamInvitation $invitation): string
    {
        return URL::signedRoute('invitations.accept', ['invitation' => $invitation->code]);
    }

    /**
     * Eine Zeile im Excel-Dialekt schreiben.
     *
     * `escape: ''` schaltet die PHP-eigene Backslash-Sonderbehandlung ab, die
     * mit RFC 4180 nichts zu tun hat und in Excel als Fremdkörper ankäme.
     *
     * @param  resource  $handle
     * @param  array<int, string>  $row
     */
    protected function writeRow($handle, array $row): void
    {
        fputcsv($handle, $row, separator: self::SEPARATOR, escape: '', eol: "\r\n");
    }
}
