@props(['team', 'current'])

{{--
    Kopf und Reiter aller Seiten einer Gruppe (#83). Für Admins und
    Trainer_innen gleich; was Trainer_innen nicht dürfen, fehlt ihnen als Reiter.
    Jeder Reiter ist eine eigene Seite mit eigener Autorisierung.

    $current: members, paths, analytics, trainers oder settings.
--}}
<div class="space-y-4">
    <flux:button
        variant="ghost"
        size="sm"
        icon="arrow-left"
        :href="route('admin.groups.index')"
        wire:navigate
        data-test="back-to-groups-button"
    >
        {{ __('Groups') }}
    </flux:button>

    <div class="flex items-center gap-2">
        <flux:heading size="xl">{{ $team->name }}</flux:heading>

        @if ($team->isArchived())
            <flux:badge color="zinc" data-test="group-archived-badge">{{ __('Archived') }}</flux:badge>
        @endif
    </div>

    <div class="overflow-x-auto border-b border-zinc-200 dark:border-zinc-700">
        <flux:navbar aria-label="{{ __('Group') }}" data-test="group-tabs">
            <flux:navbar.item icon="users" :href="route('admin.groups.show', $team)" :current="$current === 'members'" wire:navigate>{{ __('Members') }}</flux:navbar.item>
            <flux:navbar.item icon="academic-cap" :href="route('admin.groups.paths', $team)" :current="$current === 'paths'" wire:navigate>{{ __('Learning paths') }}</flux:navbar.item>
            <flux:navbar.item icon="chart-bar" :href="route('admin.groups.analytics', $team)" :current="$current === 'analytics'" wire:navigate>{{ __('Analytics') }}</flux:navbar.item>
            @can('admin')
                <flux:navbar.item icon="identification" :href="route('admin.groups.trainers', $team)" :current="$current === 'trainers'" wire:navigate>{{ __('Group trainers') }}</flux:navbar.item>
                <flux:navbar.item icon="cog-6-tooth" :href="route('admin.groups.settings', $team)" :current="$current === 'settings'" wire:navigate>{{ __('Settings') }}</flux:navbar.item>
            @endcan
        </flux:navbar>
    </div>

    @if ($team->isArchived())
        <flux:callout icon="archive-box" data-test="group-archived-callout">
            <flux:callout.heading>{{ __('This year is archived') }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('It no longer counts towards the dashboard figures. Nothing was deleted: members, progress and analytics stay available.') }}
            </flux:callout.text>
        </flux:callout>
    @endif
</div>
