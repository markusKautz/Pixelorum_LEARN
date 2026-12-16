{{--
    Export-Dialog für Lernpfadliste und Pfad-Editor (DEV-1, #25).

    Erscheint nur, wenn es etwas zu entscheiden oder zu wissen gibt: Meldungen
    am Pfad (Auswahl, welche mitkommen) oder Warnungen, die einen erneuten
    Upload verhindern würden. Die Auswahl hängt per `wire:model.live` an der
    Eigenschaft `exportFeedback` der einbindenden Seite.
--}}
@props([
    'slug' => null,
    'warnings' => [],
    'hasReports' => false,
    'feedback' => \App\Enums\FeedbackScope::Open->value,
])

<flux:modal name="export-path" focusable class="max-w-2xl">
    <div class="space-y-6">
        <flux:heading size="lg">{{ __('Export') }}</flux:heading>

        @if ($hasReports)
            <flux:radio.group wire:model.live="exportFeedback" :label="__('Reports')" data-test="export-feedback">
                @foreach (\App\Enums\FeedbackScope::cases() as $scope)
                    <flux:radio :value="$scope->value" :label="$scope->label()" />
                @endforeach
            </flux:radio.group>
        @endif

        @if ($warnings !== [])
            <div class="space-y-2">
                <flux:subheading>
                    {{ __('The file is a complete backup of the content, but it cannot be uploaded again as it is:') }}
                </flux:subheading>

                <ul class="list-disc space-y-1 ps-5 text-sm text-zinc-700 dark:text-zinc-300" data-test="export-warnings">
                    @foreach ($warnings as $warning)
                        <li wire:key="export-warning-{{ $loop->index }}" class="break-words">{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <flux:modal.close>
                <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
            </flux:modal.close>
            @if ($slug !== null)
                <flux:button
                    variant="primary"
                    icon="arrow-down-tray"
                    :href="route('admin.learning-paths.export', ['learningPath' => $slug, 'feedback' => $hasReports ? $feedback : null])"
                    data-test="export-download-link"
                >
                    {{ $warnings === [] ? __('Download') : __('Download anyway') }}
                </flux:button>
            @endif
        </div>
    </div>
</flux:modal>
