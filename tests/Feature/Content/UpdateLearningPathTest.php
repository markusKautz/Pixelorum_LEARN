<?php

use App\Actions\Content\ExportLearningPath;
use App\Actions\Content\ImportLearningPath;
use App\Actions\Content\UpdateLearningPath;
use App\Actions\Content\ValidateContentFile;
use App\Enums\FeedbackScope;
use App\Enums\PathStatus;
use App\Enums\ReportStatus;
use App\Enums\ReviewStatus;
use App\Exceptions\LearningPathUpdateChangedException;
use App\Models\ContentSource;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\LessonCompletion;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionResponse;
use App\Models\QuizAttempt;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ContentFileFixture;

function pathToUpdate(): LearningPath
{
    ContentSource::factory()->create(['source_id' => 'scriptum', 'title' => 'Scriptum']);
    ContentSource::factory()->slides()->create(['source_id' => 'it-osi', 'title' => 'IT-OSI-Folien']);

    return app(ImportLearningPath::class)->create(ContentFileFixture::valid());
}

/**
 * @return array<string, mixed>
 */
function exportedForUpdate(LearningPath $path, FeedbackScope $feedback = FeedbackScope::None): array
{
    return json_decode(app(ExportLearningPath::class)->handle($path->fresh(), $feedback)['json'], true);
}

/**
 * Die Datei läuft durch dieselbe Prüfung wie beim Upload.
 *
 * @param  array<string, mixed>  $content
 * @return array<string, mixed>
 */
function validatedForUpdate(array $content): array
{
    return app(ValidateContentFile::class)->handleContents(json_encode($content, JSON_THROW_ON_ERROR), 'update.json', null);
}

/**
 * @param  array<string, mixed>  $content
 * @return array<string, mixed>
 */
function planUpdate(LearningPath $path, array $content): array
{
    return app(UpdateLearningPath::class)->plan($path->fresh(), validatedForUpdate($content))->toArray();
}

/**
 * @param  array<string, mixed>  $content
 */
function applyUpdate(LearningPath $path, array $content, bool $confirmRemovals = false, ?User $admin = null): LearningPath
{
    $data = validatedForUpdate($content);
    $fingerprint = app(UpdateLearningPath::class)->plan($path->fresh(), $data)->fingerprint();

    return app(UpdateLearningPath::class)->handle($path->fresh(), $data, $admin ?? User::factory()->admin()->create(), $fingerprint, $confirmRemovals);
}

/**
 * @return array<string, string>
 */
function contentTimestamps(LearningPath $path): array
{
    $lessonIds = $path->lessons()->pluck('id');
    $questionIds = Question::where('learning_path_id', $path->id)->pluck('id');

    return collect()
        ->merge(Lesson::whereIn('id', $lessonIds)->pluck('updated_at', 'content_key'))
        ->merge(LessonBlock::whereIn('lesson_id', $lessonIds)->pluck('updated_at', 'content_key'))
        ->merge(Question::whereIn('id', $questionIds)->pluck('updated_at', 'content_key'))
        ->merge(QuestionOption::whereIn('question_id', $questionIds)->pluck('updated_at', 'content_key'))
        ->put('path', $path->fresh()->updated_at)
        ->map(fn ($timestamp): string => (string) $timestamp)
        ->all();
}

test('an unchanged export updates nothing but status and review', function () {
    $path = pathToUpdate();
    $path->forceFill([
        'status' => PathStatus::Published,
        'review_status' => ReviewStatus::Verified,
        'verified_at' => now(),
        'verified_by' => User::factory()->admin()->create()->id,
    ])->save();
    $content = exportedForUpdate($path);
    $before = contentTimestamps($path);

    expect(planUpdate($path, $content))->toMatchArray(['hasChanges' => false, 'removesData' => false]);

    $this->travel(1)->hour();
    $updated = applyUpdate($path, $content);

    expect(contentTimestamps($path))->toBe($before)
        ->and($updated->status)->toBe(PathStatus::Draft)
        ->and($updated->review_status)->toBe(ReviewStatus::Unreviewed)
        ->and($updated->verified_at)->toBeNull()
        ->and($updated->verified_by)->toBeNull();
});

test('new lessons, blocks and questions are added and keep their file keys', function () {
    $path = pathToUpdate();
    $completion = LessonCompletion::factory()->create(['lesson_id' => $path->lessons()->sole()->id]);
    $content = exportedForUpdate($path);
    $content['lessons'][0]['blocks'][] = ['position' => 2, 'type' => 'markdown', 'content' => ['body' => 'Neuer Absatz.']];
    $content['lessons'][] = [
        'position' => 2,
        'title' => 'Zweite Lektion',
        'source_reference' => [['source_id' => 'scriptum', 'page' => 13]],
        'blocks' => [['position' => 1, 'type' => 'markdown', 'content' => ['body' => 'Mehr Inhalt.']]],
        'questions' => [],
    ];

    $plan = planUpdate($path, $content);

    expect(collect($plan['entries'])->map(fn (array $entry): string => "{$entry['kind']}:{$entry['change']}")->all())
        ->toBe(['block:new', 'lesson:new', 'block:new']);

    applyUpdate($path, $content);

    expect($path->lessons()->orderBy('position')->pluck('title')->all())->toBe(['Erste Lektion', 'Zweite Lektion'])
        ->and($path->lessons()->where('position', 1)->sole()->blocks()->count())->toBe(2)
        ->and($completion->fresh())->not->toBeNull();
});

test('reordered entries keep their reports, answers and quiz order', function () {
    $path = pathToUpdate();
    [$first, $second] = Question::where('learning_path_id', $path->id)->whereNull('lesson_id')->orderBy('position')->get()->all();
    $report = ProblemReport::factory()->forQuestion($first)->create();
    $response = QuestionResponse::factory()->create(['question_id' => $first->id]);
    $content = exportedForUpdate($path);
    $content['questions'][0]['position'] = 2;
    $content['questions'][1]['position'] = 1;
    $content['quiz']['question_positions'] = [2, 1];

    expect(collect(planUpdate($path, $content)['entries'])->pluck('change')->all())->toBe(['moved', 'moved']);

    applyUpdate($path, $content);

    expect($first->fresh()->position)->toBe(2)
        ->and($second->fresh()->position)->toBe(1)
        ->and($report->fresh()->question_id)->toBe($first->id)
        ->and($response->fresh())->not->toBeNull()
        ->and($path->finalQuiz->questions()->pluck('questions.id')->all())->toBe([$first->id, $second->id]);
});

test('a changed question names the answers that stay saved', function () {
    $path = pathToUpdate();
    $question = $path->lessons()->sole()->questions()->sole();
    QuestionResponse::factory()->count(2)->create(['question_id' => $question->id]);
    $content = exportedForUpdate($path);
    $content['lessons'][0]['questions'][0]['prompt'] = 'Ist die neue Aussage richtig?';

    $plan = planUpdate($path, $content);

    expect($plan['entries'])->toHaveCount(1)
        ->and($plan['entries'][0])->toMatchArray(['kind' => 'question', 'change' => 'changed', 'details' => ['2 Antworten bleiben gespeichert.']]);

    $this->travel(1)->hour();
    applyUpdate($path, $content);

    expect($question->fresh()->prompt)->toBe('Ist die neue Aussage richtig?')
        ->and($question->fresh()->updated_at->isAfter(now()->subMinute()))->toBeTrue()
        ->and(QuestionResponse::where('question_id', $question->id)->count())->toBe(2);
});

test('a removed entry with data is only removed after confirmation', function () {
    $path = pathToUpdate();
    $block = $path->lessons()->sole()->blocks()->sole();
    ProblemReport::factory()->forBlock($block)->create();
    $content = exportedForUpdate($path);
    $content['lessons'][0]['blocks'][0]['content'] = ['body' => 'Ersetzt.'];
    unset($content['lessons'][0]['blocks'][0]['key']);

    $plan = planUpdate($path, $content);

    expect($plan['removesData'])->toBeTrue()
        ->and(collect($plan['entries'])->firstWhere('change', 'removed')['details'])->toBe(['1 Meldung wird entfernt (1 offen).']);

    expect(fn () => applyUpdate($path, $content))->toThrow(RuntimeException::class, 'Bestätige zuerst die Entfernungen.');
    expect($block->fresh())->not->toBeNull();

    applyUpdate($path, $content, confirmRemovals: true);

    expect($block->fresh())->toBeNull()
        ->and($path->lessons()->sole()->blocks()->sole()->content)->toBe(['body' => 'Ersetzt.']);
});

test('a removed lesson takes its completions and leaves moved entries in place', function () {
    $path = pathToUpdate();
    $content = exportedForUpdate($path);
    $oldLesson = $path->lessons()->sole();
    LessonCompletion::factory()->create(['lesson_id' => $oldLesson->id]);
    $content['lessons'][0]['key'] = null;
    unset($content['lessons'][0]['key']);
    $content['lessons'][0]['title'] = 'Neue Lektion';

    $plan = planUpdate($path, $content);

    expect(collect($plan['entries'])->firstWhere('kind', 'lesson')['change'])->toBe('new')
        ->and(collect($plan['entries'])->where('change', 'removed')->pluck('details')->flatten()->all())->toBe(['1 Abschluss wird entfernt.']);

    applyUpdate($path, $content, confirmRemovals: true);

    $newLesson = $path->lessons()->sole();

    expect($oldLesson->fresh())->toBeNull()
        ->and(LessonCompletion::count())->toBe(0)
        ->and($newLesson->blocks()->count())->toBe(1)
        ->and($newLesson->questions()->count())->toBe(1);
});

test('group assignments and passed attempts survive an update', function () {
    $path = pathToUpdate();
    $team = Team::factory()->create();
    $path->teams()->attach($team);
    $attempt = QuizAttempt::factory()->passed()->create(['quiz_id' => $path->finalQuiz->id]);
    $content = exportedForUpdate($path);
    $content['questions'][] = [
        'position' => 3,
        'type' => 'boolean',
        'prompt' => 'Neue Pool-Frage?',
        'explanation' => 'Neu.',
        'source_reference' => [['source_id' => 'scriptum', 'page' => 12]],
        'options' => [
            ['position' => 1, 'label' => 'Wahr', 'is_correct' => true],
            ['position' => 2, 'label' => 'Falsch', 'is_correct' => false],
        ],
    ];
    $content['quiz']['question_positions'] = [1, 2, 3];

    expect(planUpdate($path, $content)['pathChanges'])->toBe(['Abschluss-Quiz']);

    applyUpdate($path, $content);

    expect($path->teams()->pluck('teams.id')->all())->toBe([$team->id])
        ->and($attempt->fresh()->passed)->toBeTrue()
        ->and($path->finalQuiz->questions()->count())->toBe(3);
});

test('a file that is not an export of this path changes nothing', function (Closure $break, string $message) {
    $path = pathToUpdate();
    $content = $break(exportedForUpdate($path));

    expect(fn () => planUpdate($path, $content))->toThrow(RuntimeException::class, $message);
})->with([
    'anderer Slug' => [fn (array $content): array => [...$content, 'slug' => 'anderer-pfad'], 'gehört zum Lernpfad „anderer-pfad“'],
    'ohne Schlüssel' => [fn (array $content): array => [...replaceKeys($content, fn (): null => null), 'schema_version' => 3], 'trägt keine Schlüssel'],
    'kein eigener Schlüssel' => [fn (array $content): array => replaceKeys($content, fn (): string => (string) Str::uuid7()), 'enthält keinen Eintrag dieses Lernpfades'],
]);

test('a file with a key of another path changes nothing', function () {
    $path = pathToUpdate();
    $other = LessonBlock::factory()->create();
    $content = exportedForUpdate($path);
    $content['lessons'][0]['blocks'][0]['key'] = $other->content_key;

    expect(fn () => planUpdate($path, $content))->toThrow(RuntimeException::class, 'Einträge eines anderen Lernpfades');
});

test('closing an open report in the file closes it for the uploading admin', function () {
    $path = pathToUpdate();
    $report = ProblemReport::factory()->forBlock($path->lessons()->sole()->blocks()->sole())->create();
    $content = exportedForUpdate($path, FeedbackScope::Open);
    $content['lessons'][0]['blocks'][0]['feedback'][0]['status'] = 'resolved';
    $content['lessons'][0]['blocks'][0]['feedback'][0]['resolution_note'] = 'Absatz umformuliert.';
    $admin = User::factory()->admin()->create();

    expect(planUpdate($path, $content)['reports'])->toHaveCount(1);

    applyUpdate($path, $content, admin: $admin);

    expect($report->fresh())
        ->status->toBe(ReportStatus::Resolved)
        ->resolution_note->toBe('Absatz umformuliert.')
        ->resolved_by->toBe($admin->id)
        ->resolved_at->not->toBeNull();
});

test('report changes outside decision 8 are listed and not applied', function (Closure $arrange, string $reason) {
    $path = pathToUpdate();
    $block = $path->lessons()->sole()->blocks()->sole();
    $question = $path->lessons()->sole()->questions()->sole();
    $content = $arrange(exportedForUpdate($path), $block, $question);

    $plan = planUpdate($path, $content);

    expect($plan['reports'])->toBe([])
        ->and(collect($plan['skippedReports'])->pluck('reason')->all())->toBe([$reason]);
})->with([
    'wieder offen' => [function (array $content, LessonBlock $block): array {
        $report = ProblemReport::factory()->forBlock($block)->resolved()->create();
        $content['lessons'][0]['blocks'][0]['feedback'] = [feedbackEntry($report, 'open')];

        return $content;
    }, 'Eine abgeschlossene Meldung wird nicht wieder geöffnet.'],
    'anderer Eintrag' => [function (array $content, LessonBlock $block, Question $question): array {
        $report = ProblemReport::factory()->forQuestion($question)->create();
        $content['lessons'][0]['blocks'][0]['feedback'] = [feedbackEntry($report, 'resolved')];

        return $content;
    }, 'Die Meldung gehört zu einem anderen Eintrag.'],
    'unbekannt' => [function (array $content): array {
        $content['lessons'][0]['blocks'][0]['feedback'] = [[...feedbackEntry(ProblemReport::factory()->make(['content_key' => (string) Str::uuid7()]), 'resolved')]];

        return $content;
    }, 'Die Meldung ist unbekannt.'],
]);

test('an update refuses to write when the path changed since the preview', function () {
    $path = pathToUpdate();
    $content = exportedForUpdate($path);
    $content['title'] = 'Neuer Titel';
    $data = validatedForUpdate($content);
    $fingerprint = app(UpdateLearningPath::class)->plan($path->fresh(), $data)->fingerprint();

    ProblemReport::factory()->forBlock($path->lessons()->sole()->blocks()->sole())->create();
    $content['lessons'][0]['blocks'][0]['content'] = ['body' => 'Anders.'];
    unset($content['lessons'][0]['blocks'][0]['key']);
    $data = validatedForUpdate($content);

    expect(fn () => app(UpdateLearningPath::class)->handle($path->fresh(), $data, User::factory()->admin()->create(), $fingerprint, true))
        ->toThrow(LearningPathUpdateChangedException::class);
    expect($path->fresh()->title)->toBe('Test Content Path');
});

test('an update refuses to write when only the path changed and the preview would read the same', function (Closure $edit) {
    $path = pathToUpdate();
    $content = exportedForUpdate($path);
    $content['title'] = 'Titel aus der Datei';
    $content['lessons'][0]['blocks'][0]['content'] = ['body' => 'Text aus der Datei.'];
    $data = validatedForUpdate($content);
    $plan = app(UpdateLearningPath::class)->plan($path->fresh(), $data);

    $edit($path->fresh());
    $before = exportedForUpdate($path);

    // Die Anzeige allein verrät die Bearbeitung nicht.
    expect(app(UpdateLearningPath::class)->plan($path->fresh(), $data))
        ->pathChanges->toBe($plan->pathChanges)
        ->entries->toBe($plan->entries);

    expect(fn () => app(UpdateLearningPath::class)->handle($path->fresh(), $data, User::factory()->admin()->create(), $plan->fingerprint(), true))
        ->toThrow(LearningPathUpdateChangedException::class);
    expect(exportedForUpdate($path))->toEqual($before);
})->with([
    'title' => [fn (LearningPath $path) => $path->update(['title' => 'Zwischendurch geändert'])],
    'block' => [fn (LearningPath $path) => $path->lessons()->first()->blocks()->first()->update(['content' => ['body' => 'Zwischendurch geändert.']])],
]);

test('an update refuses to write when only the file changed since the preview', function () {
    $path = pathToUpdate();
    $content = exportedForUpdate($path);
    $fingerprint = app(UpdateLearningPath::class)->plan($path->fresh(), validatedForUpdate([...$content, 'title' => 'Erste Fassung']))->fingerprint();

    expect(fn () => app(UpdateLearningPath::class)->handle($path->fresh(), validatedForUpdate([...$content, 'title' => 'Zweite Fassung']), User::factory()->admin()->create(), $fingerprint, true))
        ->toThrow(LearningPathUpdateChangedException::class);
    expect($path->fresh()->title)->toBe('Test Content Path');
});

test('an update sees edits made while the caller still holds the old path', function () {
    $path = pathToUpdate()->fresh();
    $data = validatedForUpdate([...exportedForUpdate($path), 'title' => 'Titel aus der Datei']);
    $fingerprint = app(UpdateLearningPath::class)->plan($path, $data)->fingerprint();

    LearningPath::find($path->id)->update(['title' => 'Zwischendurch geändert']);

    expect(fn () => app(UpdateLearningPath::class)->handle($path, $data, User::factory()->admin()->create(), $fingerprint, true))
        ->toThrow(LearningPathUpdateChangedException::class);
});

test('saving without a change keeps the preview valid', function () {
    $path = pathToUpdate();
    $data = validatedForUpdate([...exportedForUpdate($path), 'title' => 'Titel aus der Datei']);
    $fingerprint = app(UpdateLearningPath::class)->plan($path->fresh(), $data)->fingerprint();

    $this->travel(5)->minutes();
    $path->fresh()->touch();

    app(UpdateLearningPath::class)->handle($path->fresh(), $data, User::factory()->admin()->create(), $fingerprint, true);

    expect($path->fresh()->title)->toBe('Titel aus der Datei');
});

/**
 * @return array<string, mixed>
 */
function feedbackEntry(ProblemReport $report, string $status): array
{
    return [
        'key' => $report->content_key,
        'category' => $report->category->value,
        'context' => null,
        'message' => null,
        'status' => $status,
        'reported_at' => '2026-12-01',
        'resolution_note' => null,
    ];
}

/**
 * Every `key` replaced; `null` drops it.
 */
function replaceKeys(mixed $value, Closure $newKey): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $result = [];

    foreach ($value as $name => $child) {
        if ($name === 'key') {
            $key = $newKey();

            if ($key !== null) {
                $result['key'] = $key;
            }

            continue;
        }

        $result[$name] = replaceKeys($child, $newKey);
    }

    return $result;
}

/**
 * @param  array<string, mixed>  $content
 */
function updateFile(array $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent('update.json', json_encode($content, JSON_THROW_ON_ERROR));
}

test('the editor offers the update upload and shows the preview before writing', function () {
    $path = pathToUpdate();
    $content = exportedForUpdate($path);
    $content['title'] = 'Überarbeiteter Pfad';

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.learning-paths.edit', ['learningPath' => $path])
        ->assertSeeHtml('data-test="update-path-button"');

    $component = Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.learning-paths.update-path-modal', ['learningPath' => $path])
        ->set('file', updateFile($content))
        ->call('previewFile')
        ->assertHasNoErrors()
        ->assertSee('Geändert: Titel');

    expect($path->fresh()->title)->toBe('Test Content Path');

    $component->call('applyUpdate')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.learning-paths.edit', ['learningPath' => $path->slug]));

    expect($path->fresh()->title)->toBe('Überarbeiteter Pfad');
});

test('the dialog asks to confirm removals with data before writing', function () {
    $path = pathToUpdate();
    $block = $path->lessons()->sole()->blocks()->sole();
    ProblemReport::factory()->forBlock($block)->create();
    $content = exportedForUpdate($path);
    unset($content['lessons'][0]['blocks'][0]['key']);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.learning-paths.update-path-modal', ['learningPath' => $path])
        ->set('file', updateFile($content))
        ->call('previewFile')
        ->assertSeeHtml('data-test="update-path-confirm-removals"')
        ->call('applyUpdate')
        ->assertHasErrors(['file'])
        ->set('confirmRemovals', true)
        ->call('applyUpdate')
        ->assertHasNoErrors();

    expect($block->fresh())->toBeNull();
});

test('the dialog names why a file does not fit and writes nothing', function () {
    $path = pathToUpdate();

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.learning-paths.update-path-modal', ['learningPath' => $path])
        ->set('file', updateFile([...exportedForUpdate($path), 'slug' => 'anderer-pfad']))
        ->call('previewFile')
        ->assertHasErrors(['file'])
        ->assertSet('preview', []);
});

test('apprentices cannot preview or apply an update', function () {
    $path = pathToUpdate();

    Livewire::actingAs(User::factory()->create())
        ->test('pages::admin.learning-paths.update-path-modal', ['learningPath' => $path])
        ->set('file', updateFile(exportedForUpdate($path)))
        ->call('previewFile')
        ->assertForbidden();
});
