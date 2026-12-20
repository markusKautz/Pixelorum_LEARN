@props([
    'round',
    'discardAction',
])

{{-- Rückfrage vor einer neuen Übungsrunde (#67), für beide Einstiege ins Üben. --}}
<flux:modal name="open-practice-round" class="max-w-lg" data-test="open-round-modal">
    @if ($round !== null)
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('You still have an open practice round') }}</flux:heading>
                <flux:subheading>
                    {{ __('You have answered :done of :total questions.', [
                        'done' => $round->responses()->count(),
                        'total' => App\Models\Question::whereKey($round->question_order ?? [])->count(),
                    ]) }}
                </flux:subheading>
            </div>

            <flux:text>
                {{ __('You can resume it or start the new one instead. A discarded round is deleted with its answers and does not count as an attempt.') }}
            </flux:text>

            <div class="flex flex-wrap justify-end gap-2">
                <flux:button wire:click="{{ $discardAction }}" data-test="open-round-discard">
                    {{ __('Discard and start new') }}
                </flux:button>
                <flux:button
                    variant="primary"
                    icon="play"
                    :href="route('learn.quizzes.show', $round->quiz_id)"
                    wire:navigate
                    data-test="open-round-resume"
                >
                    {{ __('Resume') }}
                </flux:button>
            </div>
        </div>
    @endif
</flux:modal>
