<?php

use App\Actions\Content\CollectContentSources;
use App\Actions\Content\ValidateContentFile;
use Tests\Support\ContentFileFixture;
use Tests\Support\ContentSourceFixture;

afterEach(function () {
    ContentSourceFixture::clean();
});

/**
 * Die Validator-Fixture als Schema-Version 2 mit passendem Quellenblock.
 *
 * @return array<string, mixed>
 */
function contentVersionTwo(): array
{
    $collect = new CollectContentSources;
    $registry = ContentSourceFixture::registry();

    return [
        'schema_version' => 2,
        ...ContentFileFixture::valid(),
        'sources' => $collect->fromRegistry($registry, ['it-osi', 'scriptum']),
    ];
}

/**
 * @param  array<string, mixed>  $content
 * @param  array<string, array<string, mixed>>|null  $registry
 * @param  list<string>|null  $knownSourceIds
 * @return array<string, mixed>
 */
function validateContent(array $content, ?array $registry = null, ?array $knownSourceIds = null): array
{
    return app(ValidateContentFile::class)->handleContents(
        json_encode($content, JSON_THROW_ON_ERROR),
        'pfad.json',
        $registry,
        $knownSourceIds,
    );
}

test('a file without schema_version is read as version 1', function () {
    $content = ContentFileFixture::valid();

    expect(validateContent($content))->toBe($content)
        ->and(app(ValidateContentFile::class)->schemaVersionOf($content))->toBe(1);
});

test('an explicit version 1 is accepted', function () {
    expect(validateContent(['schema_version' => 1, ...ContentFileFixture::valid()]))
        ->toHaveKey('schema_version', 1);
});

test('a version newer than the installation is rejected before any structure rule', function () {
    // Ohne `lessons` scheiterte die Datei sonst an einer Strukturregel, die
    // den eigentlichen Grund verdeckt.
    validateContent(['schema_version' => 6, 'slug' => 'zukunft']);
})->throws(RuntimeException::class, 'pfad.json: schema_version: Schema-Version 6 ist neuer als diese Installation unterstützt (bis 5).');

test('a malformed schema version is rejected', function (mixed $version) {
    validateContent(['schema_version' => $version, ...ContentFileFixture::valid()]);
})->with([
    'string' => '1',
    'float' => 1.5,
    'zero' => 0,
    'bool' => true,
])->throws(RuntimeException::class, 'schema_version: Die Schema-Version muss eine ganze Zahl ab 1 sein.');

test('version 1 does not allow a sources block', function () {
    validateContent([...ContentFileFixture::valid(), 'sources' => []]);
})->throws(RuntimeException::class, 'sources: Unerwartetes Feld.');

test('a version 2 file with a matching sources block is valid without and with registry', function () {
    $content = contentVersionTwo();

    expect(validateContent($content))->toBe($content)
        ->and(validateContent($content, ContentSourceFixture::registry()))->toBe($content);
});

test('version 2 requires the sources block', function () {
    $content = contentVersionTwo();
    unset($content['sources']);

    validateContent($content);
})->throws(RuntimeException::class, 'pfad.json: sources:');

test('version 2 rejects broken sources blocks', function (Closure $mutate, string $path) {
    $content = contentVersionTwo();
    $mutate($content);

    expect(fn () => validateContent($content))->toThrow(RuntimeException::class, "pfad.json: {$path}");
})->with([
    'doppelte source_id' => [function (array &$content): void {
        $content['sources'][] = $content['sources'][0];
    }, 'sources.'],
    'unbekannter Typ' => [function (array &$content): void {
        $content['sources'][0]['kind'] = 'buch';
    }, 'sources.0.kind'],
    'unerwartetes Feld' => [function (array &$content): void {
        $content['sources'][0]['extract_path'] = 'doc/ressource/extract/x.txt';
    }, 'sources.0'],
    'Webquelle ohne URL' => [function (array &$content): void {
        $content['sources'][0]['kind'] = 'web';
        $content['sources'][0]['url'] = null;
    }, 'sources.0.url'],
    'Quellenangabe ohne Eintrag im Block' => [function (array &$content): void {
        $content['sources'] = array_values(array_filter(
            $content['sources'],
            fn (array $source): bool => $source['source_id'] !== 'it-osi',
        ));
    }, 'questions.0.source_reference.0.source_id'],
    'Locator passt nicht zum Typ im Block' => [function (array &$content): void {
        $content['questions'][0]['source_reference'] = [['source_id' => 'it-osi', 'page' => 4]];
    }, 'questions.0.source_reference.0.page'],
    'ungenutzter Eintrag' => [function (array &$content): void {
        $content['sources'][] = [...$content['sources'][0], 'source_id' => 'nie-verwendet'];
    }, 'sources.2.source_id'],
]);

test('a sources entry that differs from the registry is only rejected with registry', function () {
    $content = contentVersionTwo();
    $content['sources'][1]['title'] = 'Anderer Titel';

    expect(validateContent($content))->toBe($content)
        ->and(fn () => validateContent($content, ContentSourceFixture::registry()))
        ->toThrow(RuntimeException::class, 'sources.1.title: Die Quelle scriptum weicht im Feld title von der Quellen-Registry ab.');
});

test('version 1 without registry checks the source ids only when known ids are given', function () {
    $content = ContentFileFixture::valid();

    expect(validateContent($content))->toBe($content)
        ->and(validateContent($content, knownSourceIds: ['scriptum', 'it-osi']))->toBe($content)
        ->and(fn () => validateContent($content, knownSourceIds: ['scriptum']))
        ->toThrow(RuntimeException::class, 'questions.0.source_reference.0.source_id: Quellenangabe 1 verweist auf eine Quelle, die diese Installation nicht kennt.');
});

test('known source ids do not apply to version 2', function () {
    $content = contentVersionTwo();

    expect(validateContent($content, knownSourceIds: []))->toBe($content);
});

/**
 * Die Fixture als Schema-Version 4 mit einem Schlüssel an jeder Art von Eintrag.
 *
 * @return array<string, mixed>
 */
function contentVersionFourWithKeys(): array
{
    $content = [...contentVersionTwo(), 'schema_version' => 4];
    $content['lessons'][0]['key'] = '01a25b19-0000-7000-8000-000000000001';
    $content['lessons'][0]['blocks'][0]['key'] = '01a25b19-0000-7000-8000-000000000002';
    $content['lessons'][0]['questions'][0]['key'] = '01a25b19-0000-7000-8000-000000000003';
    $content['lessons'][0]['questions'][0]['options'][0]['key'] = '01a25b19-0000-7000-8000-000000000004';
    $content['questions'][0]['key'] = '01a25b19-0000-7000-8000-000000000005';
    $content['questions'][0]['options'][0]['key'] = '01a25b19-0000-7000-8000-000000000006';

    return $content;
}

test('a version 4 file with keys on lessons, blocks, questions and options is valid', function () {
    $content = contentVersionFourWithKeys();

    expect(validateContent($content))->toBe($content);
});

test('version 3 does not allow a key', function () {
    $content = [...contentVersionTwo(), 'schema_version' => 3];
    $content['lessons'][0]['key'] = '01a25b19-0000-7000-8000-000000000001';

    validateContent($content);
})->throws(RuntimeException::class, 'pfad.json: lessons.0:');

test('version 4 rejects a key that is not a uuid', function (mixed $key) {
    $content = contentVersionFourWithKeys();
    $content['lessons'][0]['blocks'][0]['key'] = $key;

    validateContent($content);
})->with([
    'freier Text' => 'block-1',
    'Zahl' => 1,
    'null' => null,
])->throws(RuntimeException::class, 'pfad.json: lessons.0.blocks.0.key:');

test('version 4 rejects a key used twice anywhere in the file', function () {
    $content = contentVersionFourWithKeys();
    $content['questions'][1]['key'] = $content['lessons'][0]['questions'][0]['key'];

    validateContent($content);
})->throws(RuntimeException::class, 'pfad.json: questions.1.key: Der Schlüssel 01a25b19-0000-7000-8000-000000000003 steht schon bei lessons.0.questions.0.key.');

/**
 * Eine Meldung, wie der Export sie schreibt.
 *
 * @return array<string, mixed>
 */
function exportedReport(string $key, ?string $context = 'quiz'): array
{
    return [
        'key' => $key,
        'category' => 'unclear',
        'context' => $context,
        'message' => 'Die zweite Option ist missverständlich.',
        'status' => 'open',
        'reported_at' => '2026-12-01',
        'resolution_note' => null,
    ];
}

/**
 * Die Fixture als Schema-Version 5 mit Meldungen an Block, Zwischen-Check und Pool-Frage.
 *
 * @return array<string, mixed>
 */
function contentVersionFiveWithFeedback(): array
{
    $content = [...contentVersionFourWithKeys(), 'schema_version' => 5];
    $content['lessons'][0]['blocks'][0]['feedback'] = [exportedReport('01a25b19-0000-7000-8000-000000000011', null)];
    $content['lessons'][0]['questions'][0]['feedback'] = [exportedReport('01a25b19-0000-7000-8000-000000000012', 'lesson')];
    $content['questions'][0]['feedback'] = [
        exportedReport('01a25b19-0000-7000-8000-000000000013'),
        [...exportedReport('01a25b19-0000-7000-8000-000000000014', 'practice'), 'status' => 'resolved', 'resolution_note' => 'Option umformuliert.'],
    ];

    return $content;
}

test('a version 5 file with feedback on blocks and questions is valid', function () {
    $content = contentVersionFiveWithFeedback();

    expect(validateContent($content))->toBe($content);
});

test('version 4 does not allow feedback', function () {
    $content = contentVersionFourWithKeys();
    $content['questions'][0]['feedback'] = [exportedReport('01a25b19-0000-7000-8000-000000000013')];

    validateContent($content);
})->throws(RuntimeException::class, 'pfad.json: questions.0:');

test('version 5 rejects broken feedback', function (Closure $mutate, string $path) {
    $content = contentVersionFiveWithFeedback();
    $mutate($content);

    expect(fn () => validateContent($content))->toThrow(RuntimeException::class, "pfad.json: {$path}");
})->with([
    'unbekannte Kategorie' => [function (array &$content): void {
        $content['questions'][0]['feedback'][0]['category'] = 'langweilig';
    }, 'questions.0.feedback.0.category'],
    'unbekannter Status' => [function (array &$content): void {
        $content['questions'][0]['feedback'][0]['status'] = 'done';
    }, 'questions.0.feedback.0.status'],
    'Datum mit Uhrzeit' => [function (array &$content): void {
        $content['questions'][0]['feedback'][0]['reported_at'] = '2026-12-01 10:00:00';
    }, 'questions.0.feedback.0.reported_at'],
    'Ort an einem Block' => [function (array &$content): void {
        $content['lessons'][0]['blocks'][0]['feedback'][0]['context'] = 'lesson';
    }, 'lessons.0.blocks.0.feedback.0.context'],
    'Schlüssel fehlt' => [function (array &$content): void {
        unset($content['questions'][0]['feedback'][0]['key']);
    }, 'questions.0.feedback.0.key'],
    'Feld für eine Person' => [function (array &$content): void {
        $content['questions'][0]['feedback'][0]['resolved_by'] = 1;
    }, 'questions.0.feedback.0'],
    'Pflichtfeld fehlt' => [function (array &$content): void {
        unset($content['questions'][0]['feedback'][0]['resolution_note']);
    }, 'questions.0.feedback.0.resolution_note'],
    'Schlüssel einer Frage an einer Meldung' => [function (array &$content): void {
        $content['questions'][0]['feedback'][0]['key'] = $content['questions'][0]['key'];
    }, 'questions.0.feedback.0.key: Der Schlüssel'],
]);
