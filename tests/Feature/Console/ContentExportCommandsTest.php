<?php

use App\Actions\Content\CollectContentSources;
use App\Actions\Content\ImportLearningPath;
use App\Actions\Content\ValidateContentFile;
use App\Models\LearningPath;
use App\Models\ProblemReport;
use Illuminate\Support\Facades\File;
use Tests\Support\ContentFileFixture;
use Tests\Support\ContentSourceFixture;

beforeEach(function () {
    $this->exportDirectory = storage_path('framework/testing/content-export-'.getmypid());
});

afterEach(function () {
    File::deleteDirectory($this->exportDirectory);
    ContentFileFixture::clean();
    ContentSourceFixture::clean();
});

test('a single path is exported into the target directory', function () {
    ContentSourceFixture::store();
    app(ImportLearningPath::class)->create(ContentFileFixture::valid());

    $this->artisan('lapp:content:export', ['slug' => 'test-content-path', '--dir' => $this->exportDirectory])
        ->assertSuccessful();

    $exported = json_decode(File::get("{$this->exportDirectory}/test-content-path.json"), true);

    expect($exported['schema_version'])->toBe(5)
        ->and(array_column($exported['sources'], 'source_id'))->toBe(['it-osi', 'scriptum']);
});

test('the export takes reports only with the feedback option', function (?string $option, array $expectedStatuses) {
    ContentSourceFixture::store();
    $path = app(ImportLearningPath::class)->create(ContentFileFixture::valid());
    $block = $path->lessons()->sole()->blocks()->sole();
    ProblemReport::factory()->forBlock($block)->create(['created_at' => '2026-12-01 09:00:00']);
    ProblemReport::factory()->forBlock($block)->resolved()->create(['created_at' => '2026-12-02 09:00:00']);

    $this->artisan('lapp:content:export', array_filter([
        'slug' => 'test-content-path',
        '--dir' => $this->exportDirectory,
        '--feedback' => $option,
    ]))->assertSuccessful();

    $block = json_decode(File::get("{$this->exportDirectory}/test-content-path.json"), true)['lessons'][0]['blocks'][0];

    expect(array_column($block['feedback'] ?? [], 'status'))->toBe($expectedStatuses);
})->with([
    'ohne Option' => [null, []],
    'open' => ['open', ['open']],
    'all' => ['all', ['open', 'resolved']],
]);

test('the export rejects an unknown feedback option', function () {
    $this->artisan('lapp:content:export', ['--all' => true, '--dir' => $this->exportDirectory, '--feedback' => 'names'])
        ->expectsOutputToContain('--feedback muss none, open oder all sein.')
        ->assertFailed();
});

test('--all exports every live path and skips the trash', function () {
    LearningPath::factory()->create(['slug' => 'lebend']);
    LearningPath::factory()->create(['slug' => 'geloescht'])->delete();

    $this->artisan('lapp:content:export', ['--all' => true, '--dir' => $this->exportDirectory])
        ->assertSuccessful();

    expect(File::files($this->exportDirectory))->toHaveCount(1)
        ->and(File::exists("{$this->exportDirectory}/lebend.json"))->toBeTrue();
});

test('a trashed path is exported when named explicitly', function () {
    LearningPath::factory()->create(['slug' => 'geloescht'])->delete();

    $this->artisan('lapp:content:export', ['slug' => 'geloescht', '--dir' => $this->exportDirectory])
        ->assertSuccessful();

    expect(File::exists("{$this->exportDirectory}/geloescht.json"))->toBeTrue();
});

test('warnings are printed but do not fail the export', function () {
    // Ein Pfad ohne Lektionen und Abschlussquiz ist so nicht hochladbar.
    LearningPath::factory()->create(['slug' => 'leer']);

    $this->artisan('lapp:content:export', ['slug' => 'leer', '--dir' => $this->exportDirectory])
        ->expectsOutputToContain('leer.json:')
        ->assertSuccessful();
});

test('the export command needs either a slug or --all', function (array $arguments, string $output) {
    $this->artisan('lapp:content:export', $arguments)
        ->expectsOutputToContain($output)
        ->assertFailed();
})->with([
    'nichts' => [[], 'Entweder einen Slug oder --all angeben.'],
    'beides' => [['slug' => 'x', '--all' => true], 'Entweder einen Slug oder --all angeben.'],
    'unbekannter Slug' => [['slug' => 'gibt-es-nicht'], 'Lernpfad nicht gefunden: gibt-es-nicht'],
]);

test('the upgrade turns a version 1 file into a grounded current file', function () {
    ContentSourceFixture::bind();
    $file = ContentFileFixture::write(ContentFileFixture::valid(), 'upgrade');
    $before = File::get($file);

    $this->artisan('lapp:content:upgrade', ['file' => [$file]])->assertSuccessful();

    $after = File::get($file);
    $content = json_decode($after, true);

    expect($content['schema_version'])->toBe(5)
        ->and(array_keys($content))->toBe([
            'schema_version', 'slug', 'title', 'summary', 'objectives', 'position', 'difficulty',
            'estimated_minutes', 'pass_threshold', 'status', 'sources', 'lessons', 'questions', 'quiz',
        ])
        ->and(array_column($content['sources'], 'source_id'))->toBe(['it-osi', 'scriptum'])
        ->and($content['sources'][0])->not->toHaveKeys(['path', 'extract_path'])
        ->and(app(ValidateContentFile::class)->handle($file, ContentSourceFixture::registry()))->toBe($content);

    // Nur eingefügt, nichts umformatiert: Ohne die neuen Zeilen bleibt der
    // alte Text übrig.
    $removed = preg_replace('/^    "schema_version": 5,\n/m', '', $after);
    $removed = preg_replace('/^    "sources": \[\n.*?^    \],\n/ms', '', $removed);

    expect($removed)->toBe($before);

    $this->artisan('lapp:content:upgrade', ['file' => [$file]])
        ->expectsOutputToContain('Bereits aktuell')
        ->assertSuccessful();
});

test('an invalid file is left untouched by the upgrade', function () {
    ContentSourceFixture::bind();
    $content = ContentFileFixture::valid();
    $content['lessons'][0]['source_reference'] = [['source_id' => 'scriptum', 'page' => 999]];
    $file = ContentFileFixture::write($content, 'upgrade-invalid');
    $before = File::get($file);

    $this->artisan('lapp:content:upgrade', ['file' => [$file]])->assertFailed();

    expect(File::get($file))->toBe($before);
});

test('the upgrade only raises the version number of a version 2, 3 or 4 file', function (int $version) {
    ContentSourceFixture::bind();
    $collect = new CollectContentSources;
    $content = [
        'schema_version' => $version,
        ...ContentFileFixture::valid(),
        'sources' => $collect->fromRegistry(ContentSourceFixture::registry(), ['it-osi', 'scriptum']),
    ];
    $file = ContentFileFixture::write($content, 'upgrade-v2');
    $before = File::get($file);

    $this->artisan('lapp:content:upgrade', ['file' => [$file]])->assertSuccessful();

    expect(File::get($file))->toBe(str_replace("\"schema_version\": {$version},", '"schema_version": 5,', $before));
})->with([2, 3, 4]);
