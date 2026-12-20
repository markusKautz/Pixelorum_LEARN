<?php

use App\Actions\Teams\DeleteTeam;
use App\Exceptions\GroupMembersChangedException;
use App\Models\Team;
use App\Models\User;
use App\Rules\TeamName;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    public Team $team;

    public string $name = '';

    /** Ab wie vielen Tagen ohne Aktivität die Auswertung „inaktiv" meldet. */
    public int $inactivityThresholdDays = 14;

    /** Die Namenseingabe, mit der die Gruppenlöschung bestätigt wird. */
    public string $deleteConfirmation = '';

    /**
     * Ob die Konten der Teilnehmer_innen mitgelöscht werden.
     *
     * Standard **aus** (Entscheidung 4): die zerstörungsfreie Variante ist die
     * Vorauswahl. Wer die Konten mitnehmen will, sagt es ausdrücklich.
     */
    public bool $deleteApprentices = false;

    /**
     * Die Teilnehmer_innen, die der Löschdialog beim Öffnen genannt hat (#65).
     *
     * Nur diese Konten gelten als bestätigt. Kommt danach jemand dazu oder
     * geht, lehnt DeleteTeam ab, und der Dialog zeigt den neuen Stand.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $confirmedApprenticeIds = [];

    public function mount(Team $team): void
    {
        // Persönliche Teams sind keine Gruppen
        abort_if($team->is_personal, 404);

        Gate::authorize('admin');

        $this->team = $team;
        $this->name = $team->name;
        $this->inactivityThresholdDays = $team->inactivity_threshold_days;
    }

    public function hydrate(): void
    {
        Gate::authorize('admin');
    }

    public function renameGroup(): void
    {
        Gate::authorize('update', $this->team);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255', new TeamName],
        ]);

        $this->team->update(['name' => $validated['name']]);

        Flux::toast(variant: 'success', text: __('Group renamed.'));

        // Der updating-Hook erneuert den Slug bei Namensänderung
        $this->redirectRoute('admin.groups.settings', ['team' => $this->team->fresh()->slug], navigate: true);
    }

    /**
     * Die Schwelle, ab der die Gruppen-Auswertung eine_n Teilnehmer_in als inaktiv
     * markiert (Entscheidung 5). Gesetzt wird sie hier, gelesen von
     * `admin.groups.analytics` — pro Gruppe, weil eine Gruppe im
     * Blockunterricht andere Rhythmen hat als eine ohne.
     */
    public function saveThreshold(): void
    {
        Gate::authorize('update', $this->team);

        $validated = $this->validate([
            'inactivityThresholdDays' => ['required', 'integer', 'min:1', 'max:365'],
        ]);

        $this->team->update(['inactivity_threshold_days' => $validated['inactivityThresholdDays']]);

        Flux::toast(variant: 'success', text: __('Inactivity threshold saved.'));
    }

    /**
     * Eine Gruppe abschließen bzw. wieder aufnehmen (S5.7.1).
     *
     * Umkehrbar und ohne Bestätigungsdialog: archivieren löscht nichts, es nimmt
     * die Gruppe nur aus den kohortenweiten Kennzahlen des Dashboards. Die
     * Gruppe bleibt in der Liste, ihre Auswertung bleibt erreichbar — eine
     * abgeschlossene Gruppe ist Historie, keine Sperrzone.
     */
    public function toggleArchived(): void
    {
        Gate::authorize('update', $this->team);

        // Direkt zugewiesen statt per update(): `archived_at` steht bewusst
        // **nicht** in der Fillable-Liste des Models — der Zeitstempel kommt nie
        // aus einer Eingabe, sondern immer aus dieser einen Aktion.
        $this->team->archived_at = $this->team->isArchived() ? null : now();
        $this->team->save();

        Flux::toast(
            variant: 'success',
            text: $this->team->isArchived() ? __('Group archived.') : __('Group reactivated.'),
        );
    }

    /**
     * Den Löschdialog frisch öffnen (Review H1).
     *
     * Der Reset gehört ans **Öffnen**, nicht ans Schließen: `modal.trigger` und
     * `modal.close` sind reine Alpine-Interaktionen, bei denen kein PHP läuft.
     * Bestätigungstext und Häkchen leben aber im Livewire-Snapshot und
     * überlebten so „Abbrechen" — der nächste Klick auf „Endgültig löschen"
     * träfe ohne weiteres Zutun. Am Öffnen hängt nur *ein* Pfad, am Schließen
     * vier (Abbrechen, ESC, Hintergrund, Weg-Navigieren). Muster:
     * `admin/users/⚡index.blade.php`.
     */
    public function confirmDeleteGroup(): void
    {
        Gate::authorize('admin');

        $this->resetDeleteDialog();

        $this->modal('delete-group')->show();
    }

    private function resetDeleteDialog(): void
    {
        $this->deleteConfirmation = '';
        $this->deleteApprentices = false;
        $this->resetErrorBag('deleteConfirmation');

        unset($this->members, $this->confirmedApprentices);

        $this->confirmedApprenticeIds = $this->members->modelKeys();
    }

    /**
     * Die ersten zehn genannten Konten; mehr Namen trägt der Dialog nicht.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function confirmedApprentices(): Collection
    {
        return User::query()->whereKey($this->confirmedApprenticeIds)->orderBy('name')->limit(10)->get();
    }

    /**
     * Die Gruppe endgültig löschen (S5.7.5).
     *
     * Autorisiert über `admin` und nicht über `TeamPolicy::delete()`: die Policy
     * verlangt `TeamPermission::DeleteTeam`, also eine Team-Rolle, die der
     * globale Admin gerade nicht hat — seine Autorität kommt aus `Gate::before`
     * (siehe Kopf von `routes/admin.php`).
     */
    public function deleteGroup(): void
    {
        Gate::authorize('admin');

        $this->resetErrorBag('deleteConfirmation');

        if ($this->deleteConfirmation !== $this->team->name) {
            $this->addError('deleteConfirmation', __('The team name does not match.'));

            return;
        }

        try {
            $deletedCount = app(DeleteTeam::class)->handle(
                $this->team,
                $this->deleteApprentices ? $this->confirmedApprenticeIds : null,
            );
        } catch (GroupMembersChangedException) {
            $this->resetDeleteDialog();
            $this->addError('deleteConfirmation', __('The group has changed since you opened this dialog. Nothing was deleted. Please check the accounts again.'));

            return;
        }

        Flux::toast(variant: 'success', text: $deletedCount > 0
            ? __('Group and :count apprentice accounts deleted.', ['count' => $deletedCount])
            : __('Group deleted.'));

        $this->redirectRoute('admin.groups.index', navigate: true);
    }

    /**
     * Das Label der Bestätigungseingabe.
     *
     * Als Computed und nicht inline im Attribut: der Übersetzungsschlüssel
     * enthält selbst doppelte Anführungszeichen (`Type ":name" to confirm`), und
     * die brechen ein `:label="__(…)"` beim Blade-Parsen. Dasselbe Muster nutzt
     * `pages/teams/⚡delete-team-modal.blade.php`.
     */
    #[Computed]
    public function deleteConfirmLabel(): string
    {
        return __('Type ":name" to confirm', ['name' => $this->team->name]);
    }

    /**
     * @return Collection<int, \App\Models\User>
     */
    #[Computed]
    public function members(): Collection
    {
        return $this->team->apprentices()->orderBy('name')->get();
    }

    public function render(): mixed
    {
        return $this->view()->title(__('Group :name', ['name' => $this->team->name]));
    }
}; ?>

<section class="w-full max-w-5xl space-y-8">
    <x-admin.group-header :team="$team" current="settings" />

    <form wire:submit="renameGroup" class="flex items-end gap-2">
        <div class="flex-1">
            <flux:input wire:model="name" :label="__('Name')" data-test="group-name-input" />
        </div>
        <flux:button variant="primary" type="submit" data-test="group-rename-button">{{ __('Save') }}</flux:button>
    </form>

    <form wire:submit="saveThreshold" class="flex items-end gap-2">
        <div class="flex-1">
            <flux:input
                type="number"
                min="1"
                max="365"
                wire:model="inactivityThresholdDays"
                :label="__('Inactivity threshold (days)')"
                :description="__('From this many days without activity an apprentice is flagged in the analytics.')"
                data-test="inactivity-threshold-input"
            />
        </div>
        <flux:button variant="filled" type="submit" data-test="inactivity-threshold-button">{{ __('Save') }}</flux:button>
    </form>

    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="lg">{{ $team->isArchived() ? __('Reactivate year') : __('Archive year') }}</flux:heading>
            <flux:subheading>{{ __('An archived group no longer counts towards the dashboard figures. Nothing is deleted.') }}</flux:subheading>
        </div>

        <flux:button
            variant="filled"
            :icon="$team->isArchived() ? 'arrow-uturn-left' : 'archive-box'"
            wire:click="toggleArchived"
            data-test="group-archive-button"
        >
            {{ $team->isArchived() ? __('Reactivate year') : __('Archive year') }}
        </flux:button>
    </div>

    <flux:separator />

    <div class="space-y-4">
        <div>
            <flux:heading size="lg">{{ __('Delete this group') }}</flux:heading>
            <flux:subheading>
                {{ __('Archiving is the usual way to close a year: it keeps everything. Deleting cannot be undone.') }}
            </flux:subheading>
        </div>

        {{-- Serverseitig geöffnet statt per `modal.trigger`: nur so wird der
             Dialog bei jedem Öffnen frisch (Review H1). --}}
        <flux:button
            variant="danger"
            icon="trash"
            wire:click="confirmDeleteGroup"
            data-test="group-delete-button"
        >
            {{ __('Delete group') }}
        </flux:button>
    </div>

    <flux:modal name="delete-group" class="max-w-lg" data-test="delete-group-modal">
        <form wire:submit="deleteGroup" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete :name for good?', ['name' => $team->name]) }}</flux:heading>
                <flux:subheading>
                    {{ __('The group, its memberships, invitations and quiz assignments are removed.') }}
                </flux:subheading>
            </div>

            @if ($confirmedApprenticeIds !== [])
                {{-- Zahl und Namen stehen im Dialog, damit das Häkchen keine
                     abstrakte Option ist und ein Wechsel bei gleicher Anzahl
                     auffällt. Admins sind nie betroffen (Entscheidung 4). --}}
                <flux:checkbox
                    wire:model="deleteApprentices"
                    :label="__('Also delete the :count apprentice accounts for good', ['count' => count($confirmedApprenticeIds)])"
                    :description="__('Their progress, quiz attempts and logins are deleted with them. Trainers are never affected.')"
                    data-test="delete-group-with-apprentices"
                />

                <ul class="list-inside list-disc text-sm" data-test="delete-group-names">
                    @foreach ($this->confirmedApprentices as $apprentice)
                        <li wire:key="delete-name-{{ $apprentice->id }}">{{ $apprentice->name }}</li>
                    @endforeach
                    @if (count($confirmedApprenticeIds) > 10)
                        <li class="list-none text-zinc-500 dark:text-zinc-400">{{ __('and :count more', ['count' => count($confirmedApprenticeIds) - 10]) }}</li>
                    @endif
                </ul>
            @endif

            <flux:input
                wire:model="deleteConfirmation"
                :label="$this->deleteConfirmLabel"
                data-test="delete-group-confirmation"
            />

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" type="submit" data-test="delete-group-submit">
                    {{ __('Delete permanently') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
</section>
