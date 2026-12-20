@props(['model', 'label', 'placeholder', 'listLabel', 'listId'])

{{--
    Suchfeld mit Trefferliste zum Hinzufügen (#83), mit Pfeiltasten, Enter
    und Escape bedienbar. Der Fokus bleibt im Feld (mousedown.prevent),
    damit sich mehrere Einträge nacheinander hinzufügen lassen. Die Treffer
    kommen als <x-admin.search-picker.option> in den Slot.
--}}
<div
    {{ $attributes->class('relative') }}
    x-data="{
        open: false,
        active: -1,
        options() { return [...(this.$refs.options?.querySelectorAll('[role=option]') ?? [])] },
        move(step) {
            this.open = true
            this.$nextTick(() => {
                const count = this.options().length
                if (count === 0) { this.active = -1; return }
                this.active = this.active < 0 ? (step > 0 ? 0 : count - 1) : (this.active + step + count) % count
                this.options()[this.active].scrollIntoView({ block: 'nearest' })
            })
        },
        choose() { if (this.open) this.options()[this.active]?.click() },
    }"
>
    <flux:input
        wire:model.live.debounce.300ms="{{ $model }}"
        icon="magnifying-glass"
        autocomplete="off"
        role="combobox"
        aria-autocomplete="list"
        aria-controls="{{ $listId }}"
        x-bind:aria-expanded="open.toString()"
        x-bind:aria-activedescendant="open && active >= 0 ? (options()[active]?.id ?? null) : null"
        x-on:focus="open = true"
        x-on:click="open = true"
        x-on:input="open = true; active = -1"
        x-on:blur="open = false; active = -1"
        x-on:keydown.down.prevent="move(1)"
        x-on:keydown.up.prevent="move(-1)"
        x-on:keydown.enter.prevent="choose()"
        x-on:keydown.escape="open = false; active = -1"
        :label="$label"
        :placeholder="$placeholder"
        data-test="{{ $listId }}-search"
    />

    <div
        x-ref="options"
        x-show="open"
        x-cloak
        x-on:mousedown.prevent
        id="{{ $listId }}"
        role="listbox"
        aria-label="{{ $listLabel }}"
        class="absolute inset-x-0 top-full z-20 mt-1 max-h-72 overflow-y-auto rounded-lg border border-zinc-200 bg-white p-1 shadow-lg dark:border-zinc-600 dark:bg-zinc-700"
    >
        {{ $slot }}
    </div>
</div>
