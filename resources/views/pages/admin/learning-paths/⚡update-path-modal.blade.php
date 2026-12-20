<?php

use App\Actions\Content\ContentBundle;
use App\Actions\Content\ReadContentBundle;
use App\Actions\Content\StoreBundledImages;
use App\Actions\Content\UpdateLearningPath;
use App\Actions\Content\ValidateContentFile;
use App\Exceptions\LearningPathUpdateChangedException;
use App\Models\ContentSource;
use App\Models\LearningPath;
use Flux\Flux;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * Aktualisierung hochladen (#25, Schritt 2).
 *
 * Zweistufig wie der Upload: „Datei prüfen“ zeigt, was sich ändern würde,
 * erst „Aktualisieren“ schreibt. Die Vorschau trägt den Fingerabdruck des
 * Abgleichs; weicht der Abgleich beim Schreiben ab, kommt die neue Vorschau.
 */
new class extends Component {
    use WithFileUploads;

    #[Locked]
    public LearningPath $learningPath;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $file = null;

    /** @var array<string, mixed> */
    public array $preview = [];

    /** Entfernungen mit Meldungen, Antworten oder Abschlüssen bestätigt (R2). */
    public bool $confirmRemovals = false;

    public function mount(LearningPath $learningPath): void
    {
        $this->learningPath = $learningPath;
    }

    /**
     * Die Datei prüfen und abgleichen, ohne etwas zu schreiben.
     */
    public function previewFile(ValidateContentFile $validate, ReadContentBundle $readBundle, UpdateLearningPath $update): void
    {
        Gate::authorize('update', $this->learningPath);

        $this->reset('preview', 'confirmRemovals');

        $this->validate([
            'file' => ['required', 'file', 'mimes:json,txt,zip', 'max:'.ContentBundle::MAX_ARCHIVE_KILOBYTES],
        ]);

        $validated = $this->validatedContent($validate, $readBundle);

        if ($validated === null) {
            return;
        }

        try {
            $plan = $update->plan($this->learningPath, $validated['content']);
        } catch (\RuntimeException $exception) {
            $this->addError('file', $exception->getMessage());

            return;
        }

        $this->preview = $plan->toArray();
    }

    /**
     * Den Pfad aktualisieren, so wie die Vorschau es zeigt.
     */
    public function applyUpdate(
        ValidateContentFile $validate,
        ReadContentBundle $readBundle,
        StoreBundledImages $storeImages,
        UpdateLearningPath $update,
    ): void {
        Gate::authorize('update', $this->learningPath);

        $this->resetErrorBag();

        if ($this->preview === []) {
            $this->addError('file', __('Check a file first.'));

            return;
        }

        $validated = $this->validatedContent($validate, $readBundle);

        if ($validated === null) {
            $this->reset('preview', 'confirmRemovals');

            return;
        }

        $writtenImages = [];

        try {
            $writtenImages = $storeImages->handle($validated['images']);
            $update->handle($this->learningPath, $validated['content'], Auth::user(), (string) $this->preview['fingerprint'], $this->confirmRemovals);
        } catch (LearningPathUpdateChangedException $exception) {
            $storeImages->discard($writtenImages);
            $this->preview = $exception->plan->toArray();
            $this->confirmRemovals = false;
            $this->addError('file', __('The learning path or the file changed since the preview. Please check the new preview.'));

            return;
        } catch (LockTimeoutException) {
            $storeImages->discard($writtenImages);
            $this->addError('file', __('Another update of this learning path is still running. Please try again.'));

            return;
        } catch (\RuntimeException $exception) {
            $storeImages->discard($writtenImages);
            $this->addError('file', $exception->getMessage());

            return;
        }

        $this->reset('file', 'preview', 'confirmRemovals');
        $this->modal('update-learning-path')->close();

        Flux::toast(variant: 'success', text: __('Learning path updated.'));

        $this->redirectRoute('admin.learning-paths.edit', ['learningPath' => $this->learningPath->slug], navigate: true);
    }

    /**
     * Struktur prüfen wie beim Upload; `null` heißt: Fehler steht schon am Feld.
     *
     * Dieselbe Prüfung wie in `⚡import-path-modal`, ohne Erdung (E2).
     *
     * @return array{content: array<string, mixed>, images: array<string, string>}|null
     */
    protected function validatedContent(ValidateContentFile $validate, ReadContentBundle $readBundle): ?array
    {
        $label = (string) $this->file->getClientOriginalName();

        try {
            if ($this->file->guessExtension() === 'zip') {
                ['json' => $json, 'images' => $images] = $readBundle->handle((string) $this->file->getRealPath(), $label);
            } elseif ($this->file->getSize() > ContentBundle::MAX_CONTENT_BYTES) {
                throw new \RuntimeException(__('A content file as .json may be at most 2 MB.'));
            } else {
                [$json, $images] = [(string) $this->file->get(), []];
            }

            $content = $validate->handleContents($json, $label, null, ContentSource::pluck('source_id')->all());
        } catch (\RuntimeException $exception) {
            $this->addError('file', $exception->getMessage());

            return null;
        }

        return ['content' => $content, 'images' => $images];
    }

    /**
     * Die Einträge der Vorschau nach Art der Änderung.
     *
     * @return array<string, list<array{kind: string, change: string, label: string, location: string, details: list<string>}>>
     */
    public function entriesByChange(): array
    {
        $groups = ['new' => [], 'changed' => [], 'moved' => [], 'removed' => []];

        foreach ($this->preview['entries'] ?? [] as $entry) {
            $groups[$entry['change']][] = $entry;
        }

        return array_filter($groups);
    }
}; ?>

<flux:modal name="update-learning-path" :show="$errors->isNotEmpty()" focusable class="max-w-3xl">
    <div class="space-y-6">
        <div>
            <flux:heading size="lg">{{ __('Upload an update') }}</flux:heading>
            <flux:subheading>
                {{ __('An export of this learning path, revised and uploaded again. Entries are matched by their keys; progress, reports and group assignments stay with the path.') }}
            </flux:subheading>
        </div>

        <form wire:submit="previewFile" class="space-y-4">
            <flux:input
                type="file"
                wire:model="file"
                accept=".json,.zip"
                :label="__('Content file')"
                data-test="update-path-file"
            />

            <div class="flex justify-end">
                <flux:button variant="filled" type="submit" data-test="update-path-preview-submit">
                    {{ __('Check file') }}
                </flux:button>
            </div>
        </form>

        @if ($preview !== [])
            <div class="space-y-4" data-test="update-path-preview">
                <flux:callout variant="warning" icon="exclamation-triangle">
                    <flux:callout.text>
                        {{ __('The learning path becomes a draft again and its verification is reset. Publish it again afterwards. Group assignments stay.') }}
                    </flux:callout.text>
                </flux:callout>

                @if (! $preview['hasChanges'])
                    <flux:text data-test="update-path-no-changes">{{ __('No changes to the content.') }}</flux:text>
                @endif

                @if ($preview['pathChanges'] !== [])
                    <div class="space-y-1">
                        <flux:heading size="sm">{{ __('Learning path') }}</flux:heading>
                        <flux:text class="text-sm">{{ __('Changed: :fields', ['fields' => implode(', ', $preview['pathChanges'])]) }}</flux:text>
                    </div>
                @endif

                @foreach ($this->entriesByChange() as $change => $entries)
                    <div wire:key="update-group-{{ $change }}" class="space-y-1" data-test="update-path-{{ $change }}">
                        <flux:heading size="sm">
                            {{ match ($change) {
                                'new' => __('New (:count)', ['count' => count($entries)]),
                                'changed' => __('Changed (:count)', ['count' => count($entries)]),
                                'moved' => __('Moved (:count)', ['count' => count($entries)]),
                                default => __('Removed (:count)', ['count' => count($entries)]),
                            } }}
                        </flux:heading>

                        <ul class="space-y-1 text-sm text-zinc-700 dark:text-zinc-300">
                            @foreach ($entries as $entry)
                                <li wire:key="update-{{ $change }}-{{ $loop->index }}" class="break-words">
                                    <span class="font-medium">{{ match ($entry['kind']) { 'lesson' => __('Lesson'), 'block' => __('Block'), default => __('Question') } }}:</span>
                                    {{ $entry['label'] }}
                                    @if ($entry['location'] !== '')
                                        <span class="text-zinc-500 dark:text-zinc-400">({{ $entry['location'] }})</span>
                                    @endif
                                    @foreach ($entry['details'] as $detail)
                                        <span class="block ps-4 {{ $change === 'removed' ? 'text-red-600 dark:text-red-400' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $detail }}</span>
                                    @endforeach
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach

                @if ($preview['reports'] !== [])
                    <div class="space-y-1" data-test="update-path-reports">
                        <flux:heading size="sm">{{ __('Reports closed (:count)', ['count' => count($preview['reports'])]) }}</flux:heading>
                        <ul class="space-y-1 text-sm text-zinc-700 dark:text-zinc-300">
                            @foreach ($preview['reports'] as $report)
                                <li wire:key="update-report-{{ $loop->index }}" class="break-words">
                                    {{ $report['label'] }}: {{ $report['status'] }}
                                    <span class="block ps-4 text-zinc-500 dark:text-zinc-400">{{ $report['note'] ?? __('without note') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($preview['skippedReports'] !== [])
                    <div class="space-y-1" data-test="update-path-skipped-reports">
                        <flux:heading size="sm">{{ __('Reports not taken over (:count)', ['count' => count($preview['skippedReports'])]) }}</flux:heading>
                        <ul class="space-y-1 text-sm text-zinc-700 dark:text-zinc-300">
                            @foreach ($preview['skippedReports'] as $report)
                                <li wire:key="update-skipped-{{ $loop->index }}" class="break-words">{{ $report['label'] }}: {{ $report['reason'] }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($preview['removesData'])
                    <flux:checkbox
                        wire:model="confirmRemovals"
                        :label="__('I have checked the removals. Reports, answers and completions on removed entries are deleted.')"
                        data-test="update-path-confirm-removals"
                    />
                @endif
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" wire:click="applyUpdate" data-test="update-path-submit">
                    {{ __('Update now') }}
                </flux:button>
            </div>
        @endif
    </div>
</flux:modal>
