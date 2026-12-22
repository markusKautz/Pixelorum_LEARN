<?php

use Livewire\Component;

/**
 * Seite „Über" (S6.5): Urheberbezeichnung nach § 19 UrhG, Lizenzhinweis,
 * Link zum Quelltext (§ 13 AGPL) und wer das Projekt betreut,
 * erreichbar über das Nutzermenü statt über einen Footer.
 */
new class extends Component {
    public function render(): mixed
    {
        return $this->view()->title(__('About :app', ['app' => config('app.name')]));
    }
}; ?>

<section class="mx-auto w-full max-w-2xl space-y-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('About :app', ['app' => config('app.name')]) }}</flux:heading>
        <div class="mt-2 space-y-2" data-test="about-description">
            <flux:text>
                {{ __(':app is a lean learning platform for training groups and their trainers. The content is checked against sources and approved, and practice focuses on your own weak spots.', ['app' => config('app.name')]) }}
            </flux:text>
            <flux:text>
                {{ __(':app is meant to support learning, not to monitor it: it stores what you have learned, not where you click.', ['app' => config('app.name')]) }}
            </flux:text>
            <flux:text data-test="about-reports">
                {{ __('When you report a problem with a section or a question, the report is saved without your name and without your group. It is deleted together with the section or question. Please do not write personal details into the message.') }}
            </flux:text>
        </div>
    </div>

    <flux:separator variant="subtle" />

    <dl class="space-y-4">
        <div data-test="about-author">
            <dt><flux:text class="text-sm">{{ __('Author') }}</flux:text></dt>
            <dd><flux:heading>{{ __('Developed by :name', ['name' => 'Markus Kautz']) }}</flux:heading></dd>
        </div>

        <div data-test="about-license">
            <dt><flux:text class="text-sm">{{ __('Licence') }}</flux:text></dt>
            <dd>
                <flux:heading>© 2026 Markus Kautz</flux:heading>
                <flux:text>{{ __('Free software under the GNU Affero General Public License v3.0 or later (AGPL-3.0-or-later).') }}</flux:text>
                <flux:text>{{ __('The names and logos of LEARN and Pixelorum are excluded from the licence.') }}</flux:text>
                <flux:link href="{{ config('lapp.license_url') }}" external class="text-sm" data-test="about-license-link">{{ __('Licence text') }}</flux:link>
            </dd>
        </div>

        <div data-test="about-source">
            <dt><flux:text class="text-sm">{{ __('Source code') }}</flux:text></dt>
            <dd><flux:link href="{{ config('lapp.source_url') }}" external>{{ config('lapp.source_url') }}</flux:link></dd>
        </div>

        <div data-test="about-maintainer">
            <dt><flux:text class="text-sm">{{ __('Maintained by') }}</flux:text></dt>
            <dd class="space-y-2">
                <flux:heading>Pixelorum Webentwicklung e.U.</flux:heading>
                {{-- Schriftzug im Export fest dunkelgrau; die helle Datei tauscht nur diese Farbe (wie bei <x-app-wordmark>). --}}
                <img src="{{ asset('images/logo-pixelorum.svg') }}" alt="Pixelorum Webentwicklung" class="h-12 w-auto dark:hidden" />
                <img src="{{ asset('images/logo-pixelorum-dark.svg') }}" alt="Pixelorum Webentwicklung" class="hidden h-12 w-auto dark:block" />
            </dd>
        </div>
    </dl>
</section>
