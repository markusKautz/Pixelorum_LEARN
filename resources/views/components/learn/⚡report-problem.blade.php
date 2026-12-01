<?php

use App\Actions\Learning\SubmitProblemReport;
use App\Enums\ReportCategory;
use App\Enums\ReportContext;
use App\Models\LessonBlock;
use App\Models\Question;
use App\Models\Quiz;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * Ein Melde-Modal je Seite statt eines je Block (#24). Die Icons an Blöcken und
 * Fragen schicken das Event `report-problem` mit dem Ziel; der Zustand der
 * Frage bleibt so beim Eltern-Component (siehe components/learn/question).
 *
 * Das Ziel ist gesperrt, damit der Client es nicht nachträglich umbiegt.
 * Geprüft wird trotzdem alles in `SubmitProblemReport`.
 */
new class extends Component {
    #[Locked]
    public string $targetType = '';

    #[Locked]
    public ?int $targetId = null;

    #[Locked]
    public ?string $context = null;

    #[Locked]
    public ?int $quizId = null;

    public string $category = '';

    public string $message = '';

    #[On('report-problem')]
    public function open(string $type, int $id, ?string $context = null, ?int $quiz = null): void
    {
        $this->resetErrorBag();
        $this->reset('category', 'message');

        $this->targetType = $type === 'block' ? 'block' : 'question';
        $this->targetId = $id;
        $this->context = $context;
        $this->quizId = $quiz;

        $this->modal('report-problem')->show();
    }

    public function submit(SubmitProblemReport $submit): void
    {
        $this->validate([
            'category' => ['required', Rule::in(array_map(fn (ReportCategory $category) => $category->value, $this->categories))],
            'message' => ['nullable', 'string', 'max:'.SubmitProblemReport::MAX_MESSAGE_LENGTH],
        ], attributes: ['category' => __('Category'), 'message' => __('Message')]);

        $target = $this->targetType === 'block'
            ? LessonBlock::findOrFail($this->targetId)
            : Question::findOrFail($this->targetId);

        $submit->handle(
            Auth::user(),
            $target,
            ReportCategory::from($this->category),
            $this->message,
            $this->context === null ? null : ReportContext::tryFrom($this->context),
            $this->quizId === null ? null : Quiz::find($this->quizId),
        );

        $this->modal('report-problem')->close();
        $this->reset('category', 'message');

        Flux::toast(variant: 'success', text: __('Thank you, your report has been sent.'));
    }

    /**
     * @return list<ReportCategory>
     */
    #[Computed]
    public function categories(): array
    {
        return $this->targetType === 'block' ? ReportCategory::forBlock() : ReportCategory::forQuestion();
    }
}; ?>

<div>
    <flux:modal name="report-problem" focusable class="max-w-lg">
        <form wire:submit="submit" class="space-y-6" data-test="report-problem-form">
            <div>
                <flux:heading size="lg">{{ __('Report a problem') }}</flux:heading>
                <flux:subheading>
                    {{ $targetType === 'block' ? __('What is wrong with this section?') : __('What is wrong with this question?') }}
                </flux:subheading>
            </div>

            <flux:radio.group wire:model="category" :label="__('Category')" data-test="report-category">
                @foreach ($this->categories as $option)
                    <flux:radio :value="$option->value" :label="$option->label()" />
                @endforeach
            </flux:radio.group>

            <flux:textarea
                wire:model="message"
                :label="__('Message')"
                :description="__('Optional. What exactly is wrong, and where?')"
                rows="4"
                maxlength="{{ App\Actions\Learning\SubmitProblemReport::MAX_MESSAGE_LENGTH }}"
                data-test="report-message"
            />

            <flux:text class="text-sm">
                {{ __('Your report is saved without your name or group. Please do not write personal details into it.') }}
            </flux:text>

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="report-submit">
                    {{ __('Send report') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
</div>
