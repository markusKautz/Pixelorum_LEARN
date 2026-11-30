<?php

use App\Enums\ReportStatus;
use App\Models\Lesson;
use App\Models\ProblemReport;
use App\Models\Question;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * Die Meldungen zu einer Lektion oder einer Frage als Flyout von rechts (#24, M12, M13).
 *
 * Eingebunden im Lektionseditor (mit `lesson`) und im Fragenformular (mit
 * `question`). Das Event `show-problem-reports` öffnet es; im Lektionseditor
 * grenzt eine mitgeschickte Block-ID die Liste auf diesen Block ein, ohne ID
 * zeigt es alle Meldungen der Lektion, gruppiert nach Block.
 *
 * Meldungen sind anonym: Angezeigt wird nur das Datum, nie die Uhrzeit, damit
 * sich in kleinen Gruppen niemand über den Zeitpunkt zuordnen lässt.
 */
new class extends Component {
    #[Locked]
    public ?Lesson $lesson = null;

    #[Locked]
    public ?Question $question = null;

    #[Locked]
    public ?int $blockId = null;

    /** @var array<int, string> Notiz je Meldung, bis der Status gesetzt wird. */
    public array $notes = [];

    /** Erledigte und nicht relevante Meldungen einblenden; sonst nur die offenen. */
    public bool $showClosed = false;

    /**
     * Ohne Prüfung beim Einbinden: Die Seiten darum schützt ihre Route, und ein
     * 403 hier bräche schon das Rendern der Seite ab. Geprüft wird beim Öffnen,
     * beim Ändern und beim Laden der Meldungen.
     */
    public function mount(?Lesson $lesson = null, ?Question $question = null): void
    {
        $this->lesson = $lesson;
        $this->question = $question;
    }

    #[On('show-problem-reports')]
    public function open(?int $block = null): void
    {
        Gate::authorize('admin');

        $this->showClosed = false;
        $this->blockId = $this->lesson !== null ? $block : null;
        $this->notes = $this->reports->mapWithKeys(fn (ProblemReport $report) => [$report->id => $report->resolution_note ?? ''])->all();

        $this->modal('problem-reports')->show();
    }

    public function setStatus(int $reportId, string $status): void
    {
        Gate::authorize('admin');

        $report = $this->scope()->findOrFail($reportId);
        $status = ReportStatus::from($status);
        $note = trim($this->notes[$reportId] ?? '');

        $report->update([
            'status' => $status,
            'resolved_at' => $status === ReportStatus::Open ? null : now(),
            'resolved_by' => $status === ReportStatus::Open ? null : Auth::id(),
            'resolution_note' => $note === '' ? null : mb_substr($note, 0, 2000),
        ]);

        unset($this->reports, $this->visibleReports, $this->closedCount);
        $this->dispatch('problem-reports-updated');

        Flux::toast(variant: 'success', text: __('Report updated.'));
    }

    /**
     * Die Meldungen, offene zuerst, innerhalb davon die jüngsten oben.
     *
     * @return Collection<int, ProblemReport>
     */
    #[Computed]
    public function reports(): Collection
    {
        if (! Gate::allows('admin')) {
            return new Collection;
        }

        return $this->scope()
            ->with(['block.lesson', 'question.options', 'resolver'])
            ->orderByRaw('case when status = ? then 0 else 1 end', [ReportStatus::Open->value])
            ->latest()
            ->latest('id')
            ->get();
    }

    /**
     * Die Meldungen, die das Flyout gerade zeigt.
     *
     * @return Collection<int, ProblemReport>
     */
    #[Computed]
    public function visibleReports(): Collection
    {
        return $this->showClosed
            ? $this->reports
            : $this->reports->filter(fn (ProblemReport $report) => $report->status === ReportStatus::Open)->values();
    }

    #[Computed]
    public function closedCount(): int
    {
        return $this->reports->reject(fn (ProblemReport $report) => $report->status === ReportStatus::Open)->count();
    }

    /**
     * Die laufende Nummer jedes Blocks in der Lektion, wie der Editor sie zeigt.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function blockNumbers(): array
    {
        if ($this->lesson === null) {
            return [];
        }

        return $this->lesson->blocks()->pluck('id')->flip()->map(fn (int $index) => $index + 1)->all();
    }

    /**
     * Ob der gemeldete Inhalt nach der Meldung bearbeitet wurde (T3.6).
     *
     * Bei Fragen zählen auch die Optionen: Eine geänderte Antwort ändert das
     * `updated_at` der Frage nicht, und „Lösung falsch“ wird genau dort behoben.
     */
    public function changedSince(ProblemReport $report): bool
    {
        $changedAt = $report->block?->updated_at;

        if ($report->question !== null) {
            $changedAt = collect([$report->question->updated_at])
                ->merge($report->question->options->pluck('updated_at'))
                ->filter()
                ->max();
        }

        return $changedAt !== null && $report->created_at !== null && $changedAt->greaterThan($report->created_at);
    }

    /**
     * @return Builder<ProblemReport>
     */
    protected function scope(): Builder
    {
        $query = ProblemReport::query();

        if ($this->question !== null) {
            return $query->where('question_id', $this->question->id);
        }

        if ($this->lesson === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->when(
            $this->blockId !== null,
            fn (Builder $query) => $query->where('lesson_block_id', $this->blockId),
            fn (Builder $query) => $query->whereIn('lesson_block_id', $this->lesson->blocks()->select('id')),
        );
    }
}; ?>

<div>
    <flux:modal name="problem-reports" variant="flyout" class="w-full max-w-lg space-y-6" data-test="problem-reports-flyout">
        <div>
            <flux:heading size="lg">{{ __('Reports') }}</flux:heading>
            <flux:subheading>
                @if ($question !== null)
                    {{ __('What learners reported about this question.') }}
                @elseif ($blockId !== null)
                    {{ __('What learners reported about this block.') }}
                @else
                    {{ __('What learners reported about this lesson.') }}
                @endif
            </flux:subheading>
        </div>

        @forelse ($this->visibleReports as $report)
            <div
                wire:key="report-{{ $report->id }}"
                @class([
                    'space-y-3 rounded-lg border p-4',
                    'border-amber-300 dark:border-amber-700' => $report->status === App\Enums\ReportStatus::Open,
                    'border-zinc-200 opacity-75 dark:border-zinc-700' => $report->status !== App\Enums\ReportStatus::Open,
                ])
                data-test="problem-report"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <flux:badge size="sm" :color="$report->status->color()">{{ $report->status->label() }}</flux:badge>
                    <flux:badge size="sm" color="zinc">{{ $report->category->label() }}</flux:badge>

                    @if ($report->context !== null)
                        <flux:badge size="sm" color="zinc" icon="map-pin">{{ $report->context->label() }}</flux:badge>
                    @endif

                    <flux:text class="ml-auto text-sm" data-test="problem-report-date">{{ $report->created_at?->format('d.m.Y') }}</flux:text>
                </div>

                @if ($report->block !== null && $blockId === null)
                    <div class="flex items-center justify-between gap-2">
                        <flux:text class="text-sm font-medium" data-test="problem-report-block">
                            {{ __('Block :number · :type', ['number' => $this->blockNumbers[$report->block->id] ?? '?', 'type' => $report->block->type->label()]) }}
                        </flux:text>
                        <flux:button
                            size="xs"
                            variant="ghost"
                            icon="arrow-down-right"
                            x-on:click="$flux.modal('problem-reports').close(); document.getElementById('block-card-{{ $report->block->id }}')?.scrollIntoView({ behavior: 'smooth', block: 'start' })"
                        >
                            {{ __('Go to block') }}
                        </flux:button>
                    </div>
                @endif

                @if (filled($report->message))
                    <flux:text class="whitespace-pre-line">{{ $report->message }}</flux:text>
                @else
                    <flux:text class="text-sm italic">{{ __('No message.') }}</flux:text>
                @endif

                @if ($this->changedSince($report))
                    <flux:badge size="sm" color="sky" icon="pencil-square" data-test="problem-report-changed">
                        {{ __('Changed since the report') }}
                    </flux:badge>
                @endif

                @if ($report->status !== App\Enums\ReportStatus::Open && $report->resolved_at !== null)
                    <flux:text class="text-sm">
                        {{ __(':status on :date by :name', [
                            'status' => $report->status->label(),
                            'date' => $report->resolved_at->format('d.m.Y'),
                            'name' => $report->resolver?->name ?? __('a deleted account'),
                        ]) }}
                    </flux:text>
                @endif

                <flux:textarea
                    wire:model="notes.{{ $report->id }}"
                    :placeholder="__('Note (optional)')"
                    rows="2"
                    :data-test="'problem-report-note-'.$report->id"
                />

                <div class="flex flex-wrap justify-end gap-2">
                    @if ($report->status === App\Enums\ReportStatus::Open)
                        <flux:button size="sm" wire:click="setStatus({{ $report->id }}, '{{ App\Enums\ReportStatus::Dismissed->value }}')" :data-test="'problem-report-dismiss-'.$report->id">
                            {{ __('Not relevant') }}
                        </flux:button>
                        <flux:button size="sm" variant="primary" icon="check" wire:click="setStatus({{ $report->id }}, '{{ App\Enums\ReportStatus::Resolved->value }}')" :data-test="'problem-report-resolve-'.$report->id">
                            {{ __('Resolved') }}
                        </flux:button>
                    @else
                        <flux:button size="sm" icon="arrow-uturn-left" wire:click="setStatus({{ $report->id }}, '{{ App\Enums\ReportStatus::Open->value }}')" :data-test="'problem-report-reopen-'.$report->id">
                            {{ __('Reopen') }}
                        </flux:button>
                    @endif
                </div>
            </div>
        @empty
            <flux:text class="py-4 text-center" data-test="problem-reports-empty">{{ __('No open reports.') }}</flux:text>
        @endforelse

        @if ($this->closedCount > 0)
            <div class="flex justify-center">
                <flux:button
                    size="sm"
                    variant="ghost"
                    :icon="$showClosed ? 'eye-slash' : 'eye'"
                    wire:click="$toggle('showClosed')"
                    data-test="problem-reports-toggle-closed"
                >
                    {{ $showClosed
                        ? __('Hide closed reports')
                        : trans_choice('{1} Show :count closed report|[2,*] Show :count closed reports', $this->closedCount, ['count' => $this->closedCount]) }}
                </flux:button>
            </div>
        @endif
    </flux:modal>
</div>
