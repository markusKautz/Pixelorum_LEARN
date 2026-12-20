<?php

namespace App\Actions\Teams;

use App\Enums\InvitationImportStatus;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Legt aus den geprüften Zeilen einer Importdatei die Einladungen an.
 *
 * Fehlerhafte Zeilen blockieren die übrigen nicht: bei einer ganzen Gruppe ist
 * meistens genau eine Adresse vertippt, und ein Komplettabbruch zwänge zum
 * erneuten Hochladen. Der Durchgang läuft trotzdem in einer Transaktion, damit
 * ein Datenbankfehler mittendrin keine halbe Gruppe hinterlässt.
 */
class ImportInvitations
{
    public function __construct(
        protected SendInvitationNotification $sendNotification,
        protected CheckInvitationAddresses $checkAddresses,
    ) {}

    /**
     * Invite every row that can still be invited.
     *
     * Der Status der Zeilen stammt aus der Vorschau und kann überholt sein
     * (#73). Deshalb wird unter der Sperre der Gruppe neu geprüft: Eine
     * gleichzeitige Einladung wartet und sieht danach diese hier.
     *
     * @param  Collection<int, array{email: string, name: string|null, status: InvitationImportStatus}>  $rows
     * @return array{invited: int, skipped: array<int, array{email: string, reason: string}>, changed: array<int, array{email: string, reason: string}>} `changed` sind die übersprungenen Zeilen, die in der Vorschau noch gültig waren
     */
    public function handle(Team $team, Collection $rows, User $inviter): array
    {
        $previewed = $rows;

        $invitations = DB::transaction(function () use ($team, &$rows, $inviter): Collection {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();

            $rows = $this->withCurrentStatus($team, $rows);

            return $rows->filter(fn (array $row): bool => $row['status']->isInvitable())->map(function (array $row) use ($team, $inviter): TeamInvitation {
                $invitation = $team->invitations()->create([
                    'email' => $row['email'],
                    'name' => $row['name'],
                    'role' => TeamRole::Member,
                    'invited_by' => $inviter->id,
                    'expires_at' => now()->addDays(TeamInvitation::EXPIRY_DAYS),
                ]);

                $invitation->setRelation('team', $team);

                return $invitation;
            });
        });

        /*
         * Der Mailversuch steht außerhalb der Transaktion: er darf weder etwas
         * zurückrollen noch die Sperren länger halten als nötig. Ohne
         * Mailserver ist der Download der Aktivierungslinks ohnehin der
         * Zustellweg.
         */
        $invitations->each(fn (TeamInvitation $invitation) => $this->sendNotification->handle($invitation));

        return [
            'invited' => $invitations->count(),
            'skipped' => $this->reasons($rows),
            'changed' => $this->reasons($rows->filter(
                fn (array $row, int $index): bool => $previewed[$index]['status']->isInvitable(),
            )),
        ];
    }

    /**
     * @param  Collection<int, array{email: string, name: string|null, status: InvitationImportStatus}>  $rows
     * @return Collection<int, array{email: string, name: string|null, status: InvitationImportStatus}>
     */
    protected function withCurrentStatus(Team $team, Collection $rows): Collection
    {
        $blocked = $this->checkAddresses->handle($team, array_values($rows
            ->filter(fn (array $row): bool => $row['status']->isInvitable())
            ->pluck('email')
            ->all()));

        return $rows->map(fn (array $row): array => $row['status']->isInvitable()
            ? [...$row, 'status' => $blocked[$row['email']] ?? $row['status']]
            : $row);
    }

    /**
     * @param  Collection<int, array{email: string, name: string|null, status: InvitationImportStatus}>  $rows
     * @return array<int, array{email: string, reason: string}>
     */
    protected function reasons(Collection $rows): array
    {
        return $rows
            ->reject(fn (array $row): bool => $row['status']->isInvitable())
            ->map(fn (array $row): array => ['email' => $row['email'], 'reason' => $row['status']->label()])
            ->values()
            ->all();
    }
}
