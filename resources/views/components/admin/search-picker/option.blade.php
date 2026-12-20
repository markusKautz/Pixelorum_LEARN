{{-- Ein Treffer im Suchfeld zum Hinzufügen; wire:click kommt vom Aufrufer. --}}
<button
    type="button"
    role="option"
    tabindex="-1"
    x-bind:aria-selected="(options().indexOf($el) === active).toString()"
    x-bind:class="options().indexOf($el) === active && 'bg-zinc-100 dark:bg-zinc-600'"
    {{ $attributes->class('flex w-full cursor-pointer items-center justify-between gap-3 rounded-md px-3 py-2 text-start text-sm hover:bg-zinc-100 dark:hover:bg-zinc-600') }}
>
    <span class="min-w-0 flex-1">{{ $slot }}</span>
    <flux:icon name="plus" variant="micro" class="shrink-0 text-zinc-500 dark:text-zinc-400" />
</button>
