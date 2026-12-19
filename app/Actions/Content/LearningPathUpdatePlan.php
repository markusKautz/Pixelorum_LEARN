<?php

namespace App\Actions\Content;

/**
 * Was eine Aktualisierung an einem Pfad ändern würde (#25, Schritt 2).
 *
 * Reine Anzeige für die Vorschau: Die Einträge sind schon übersetzt und
 * lassen sich als Array in einer Livewire-Eigenschaft halten. Der
 * Fingerabdruck vergleicht die gezeigte Vorschau mit dem Abgleich beim
 * Anwenden; weicht er ab, wurde der Pfad dazwischen bearbeitet.
 */
final readonly class LearningPathUpdatePlan
{
    /**
     * @param  list<string>  $pathChanges  geänderte Felder des Pfades und des Abschluss-Quiz
     * @param  list<array{kind: string, change: string, label: string, location: string, details: list<string>}>  $entries
     * @param  list<array{label: string, status: string, note: string|null}>  $reports  übernommene Statuswechsel
     * @param  list<array{label: string, reason: string}>  $skippedReports  nicht übernommene Meldungen
     */
    public function __construct(
        public array $pathChanges,
        public array $entries,
        public array $reports,
        public array $skippedReports,
        public bool $removesData,
    ) {}

    /**
     * Whether anything besides status and review would change.
     */
    public function hasChanges(): bool
    {
        return $this->pathChanges !== [] || $this->entries !== [] || $this->reports !== [];
    }

    /**
     * @return array{pathChanges: list<string>, entries: list<array{kind: string, change: string, label: string, location: string, details: list<string>}>, reports: list<array{label: string, status: string, note: string|null}>, skippedReports: list<array{label: string, reason: string}>, removesData: bool, hasChanges: bool, fingerprint: string}
     */
    public function toArray(): array
    {
        return [
            'pathChanges' => $this->pathChanges,
            'entries' => $this->entries,
            'reports' => $this->reports,
            'skippedReports' => $this->skippedReports,
            'removesData' => $this->removesData,
            'hasChanges' => $this->hasChanges(),
            'fingerprint' => $this->fingerprint(),
        ];
    }

    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([
            $this->pathChanges,
            $this->entries,
            $this->reports,
            $this->skippedReports,
            $this->removesData,
        ]));
    }
}
