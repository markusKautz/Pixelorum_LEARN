<?php

namespace App\Actions\Teams;

use App\Actions\Users\DeleteUser;
use App\Concerns\GeneratesUniqueSlugs;
use App\Exceptions\GroupMembersChangedException;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Eine Gruppe endgültig löschen (S5.7.5).
 *
 * **Hart**, nicht per Soft Delete: ohne Aufbewahrungsfrist (Entscheidung 1) wäre
 * ein Zeitstempel widersprüchlich — er verspricht Löschung und behält alles. Wer
 * eine Gruppe nur abschließen will, archiviert sie (S5.7.1).
 *
 * `forceDelete()` ist nötig, weil `Team` weiterhin `SoftDeletes` nutzt: das
 * Trait bleibt, weil {@see GeneratesUniqueSlugs} auf
 * `withTrashed()` aufbaut und die Slug-Vergabe sonst bricht.
 *
 * Mitgliedschaften, Einladungen und Quiz-Zuweisungen nimmt die Datenbank mit —
 * alle drei Fremdschlüssel auf `teams` stehen auf `cascadeOnDelete`.
 * `users.current_team_id` fällt per `nullOnDelete` auf NULL; eine behaltene
 * Teilnehmer_in landet beim nächsten Login über `RedirectsToCurrentTeam` in ihrem
 * persönlichen Team (Entscheidung 8: das bleibt so, die Inhalte sind global).
 */
class DeleteTeam
{
    public function __construct(protected DeleteUser $deleteUser)
    {
        //
    }

    /**
     * Delete the group; optionally delete its apprentices along with it.
     *
     * Mitgelöscht werden genau die bestätigten Konten (#65). Wer nach dem
     * Öffnen des Dialogs beigetreten ist, wurde nie bestätigt; stimmt die
     * Gruppe nicht mehr mit der Bestätigung überein, passiert deshalb nichts.
     *
     * @param  array<int, int>|null  $confirmedApprenticeIds  die mitzulöschenden Konten; null lässt alle Konten bestehen
     * @return int wie viele Konten mitgelöscht wurden
     *
     * @throws GroupMembersChangedException
     */
    public function handle(Team $team, ?array $confirmedApprenticeIds = null): int
    {
        return DB::transaction(function () use ($team, $confirmedApprenticeIds): int {
            // Erst die Einladungen, dann die Gruppe: Wer gerade beitritt, hält
            // seine Einladung gesperrt. In dieser Reihenfolge wartet das
            // Löschen auf den Beitritt und sieht ihn danach, statt dass sich
            // beide gegenseitig blockieren.
            $team->invitations()->lockForUpdate()->get();
            Team::withTrashed()->whereKey($team->id)->lockForUpdate()->first();

            // **Vor** dem Löschen einsammeln: die Mitgliedschaften, über die man
            // die Teilnehmer_innen findet, kaskadieren mit der Gruppe weg.
            //
            // `apprentices()` filtert über `users.is_admin` — ein Admin, der
            // dieser Gruppe angehört, ist damit auch dann nicht betroffen, wenn er
            // per Einladung mit `role = member` darin steckt (Entscheidung 4).
            /** @var Collection<int, User> $apprentices */
            $apprentices = $confirmedApprenticeIds !== null
                ? $team->apprentices()->get()
                : new Collection;

            if ($confirmedApprenticeIds !== null
                && $apprentices->pluck('id')->sort()->values()->all() !== collect($confirmedApprenticeIds)->sort()->values()->all()) {
                throw new GroupMembersChangedException;
            }

            $team->forceDelete();

            // Über DeleteUser, damit es nur *eine* Stelle gibt, die weiß, was zu
            // einem Nutzer gehört — inklusive Sitzungen, Einladungen an seine
            // Adresse und seinem persönlichen Team.
            $apprentices->each(fn (User $apprentice) => $this->deleteUser->handle($apprentice));

            return $apprentices->count();
        });
    }
}
