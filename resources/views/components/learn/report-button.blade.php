{{--
    Dezentes Melde-Icon neben einem Block oder einer Frage (#24). Öffnet das
    eine Melde-Modal der Seite (components/learn/⚡report-problem) per Event.

    Auf dem Handy immer voll sichtbar und mit 44 px Tippfläche; ab `sm` blass,
    bis der umgebende `group/report` überfahren oder der Knopf fokussiert wird.
    Ob gemeldet werden darf, entscheidet die einbindende Seite.
--}}
@props([
    'type',
    'id',
    'context' => null,
    'quiz' => null,
])

@php
    $payload = ['type' => $type, 'id' => $id, 'context' => $context, 'quiz' => $quiz];
@endphp

<flux:tooltip :content="__('Report a problem')">
    <flux:button
        variant="ghost"
        size="sm"
        icon="flag"
        :aria-label="__('Report a problem')"
        class="size-11 shrink-0 text-zinc-400 transition-opacity sm:size-8 sm:opacity-40 sm:group-hover/report:opacity-100 sm:focus-visible:opacity-100"
        x-on:click="$wire.dispatch('report-problem', {{ Js::from($payload) }})"
        :data-test="'report-'.$type.'-'.$id"
    />
</flux:tooltip>
