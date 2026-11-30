<?php

use App\Models\LearningPath;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

test('the search matches title, slug and summary', function () {
    $byTitle = LearningPath::factory()->create(['title' => 'Netzwerktechnik', 'slug' => 'netze', 'summary' => null]);
    $bySlug = LearningPath::factory()->create(['title' => 'Grundlagen', 'slug' => 'netzwerk-grundlagen', 'summary' => null]);
    $bySummary = LearningPath::factory()->create(['title' => 'Routing', 'slug' => 'routing', 'summary' => 'Wege durchs Netzwerk']);
    $other = LearningPath::factory()->create(['title' => 'Datenbanken', 'slug' => 'datenbanken', 'summary' => 'SQL und Normalformen']);

    $ids = Livewire::actingAs($this->admin)
        ->test('pages::admin.learning-paths.index')
        ->set('search', 'netzwerk')
        ->instance()->paths->pluck('id')->all();

    expect($ids)->toContain($byTitle->id, $bySlug->id, $bySummary->id)
        ->not->toContain($other->id);
});

test('the search ignores upper and lower case', function () {
    $path = LearningPath::factory()->create(['title' => 'datenbanken']);

    $ids = Livewire::actingAs($this->admin)
        ->test('pages::admin.learning-paths.index')
        ->set('search', 'DATENBANK')
        ->instance()->paths->pluck('id')->all();

    expect($ids)->toBe([$path->id]);
});

test('a percent sign in the search is no wildcard', function () {
    $wildcardHit = LearningPath::factory()->create(['title' => '100 Fragen Praxis']);

    $ids = Livewire::actingAs($this->admin)
        ->test('pages::admin.learning-paths.index')
        ->set('search', '100%Praxis')
        ->instance()->paths->pluck('id')->all();

    expect($ids)->not->toContain($wildcardHit->id);
});

test('a search without hits says so', function () {
    LearningPath::factory()->create(['title' => 'Netzwerktechnik']);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.learning-paths.index')
        ->set('search', 'Quantenphysik')
        ->assertSee(__('No learning paths found.'))
        ->assertDontSee(__('No learning paths yet.'));
});

test('the search term is taken from the url', function () {
    $path = LearningPath::factory()->create(['title' => 'Netzwerktechnik']);
    LearningPath::factory()->create(['title' => 'Datenbanken']);

    $ids = Livewire::withQueryParams(['q' => 'netz'])
        ->actingAs($this->admin)
        ->test('pages::admin.learning-paths.index')
        ->assertSet('search', 'netz')
        ->instance()->paths->pluck('id')->all();

    expect($ids)->toBe([$path->id]);
});

test('sorting is offered only without a search', function () {
    LearningPath::factory()->create(['title' => 'Netzwerktechnik']);

    $component = Livewire::actingAs($this->admin)->test('pages::admin.learning-paths.index');

    $component->assertSeeHtml('wire:sort="sortPaths"')
        ->assertDontSeeHtml('data-test="path-sort-hint"');

    $component->set('search', 'netz')
        ->assertDontSeeHtml('wire:sort="sortPaths"')
        ->assertDontSeeHtml('wire:sort:handle')
        ->assertSeeHtml('data-test="path-sort-hint"');
});

test('sorting is rejected while a search is active', function () {
    $first = LearningPath::factory()->create(['title' => 'Netzwerktechnik', 'position' => 1]);
    $second = LearningPath::factory()->create(['title' => 'Datenbanken', 'position' => 2]);
    $third = LearningPath::factory()->create(['title' => 'Netzwerksicherheit', 'position' => 3]);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.learning-paths.index')
        ->set('search', 'netz')
        ->call('sortPaths', $third->id, 0);

    expect($first->refresh()->position)->toBe(1)
        ->and($second->refresh()->position)->toBe(2)
        ->and($third->refresh()->position)->toBe(3);
});
