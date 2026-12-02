<?php

use App\Models\LearningPath;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

/**
 * Ein freies Quiz mit je einer Pool-Frage aus den genannten Pfaden.
 */
function quizWithQuestionsFrom(string $title, LearningPath ...$paths): Quiz
{
    $quiz = Quiz::factory()->create(['title' => $title]);

    foreach ($paths as $index => $path) {
        $quiz->questions()->attach(Question::factory()->create(['learning_path_id' => $path->id])->id, ['position' => $index + 1]);
    }

    return $quiz;
}

/**
 * @return list<int>
 */
function listedQuizIds(mixed $component): array
{
    return $component->instance()->quizzes->pluck('id')->sort()->values()->all();
}

test('the search matches the quiz title regardless of case', function () {
    $hit = Quiz::factory()->create(['title' => 'Netzwerke Wiederholung']);
    Quiz::factory()->create(['title' => 'Datenbanken']);

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.quizzes.index')
        ->set('search', 'NETZWERK');

    expect(listedQuizIds($component))->toBe([$hit->id]);
});

test('the path filter shows quizzes with questions from any chosen path', function () {
    $netze = LearningPath::factory()->create();
    $datenbanken = LearningPath::factory()->create();
    $sicherheit = LearningPath::factory()->create();

    $onlyNetze = quizWithQuestionsFrom('Nur Netze', $netze);
    $mixed = quizWithQuestionsFrom('Gemischt', $netze, $datenbanken);
    $onlyDatenbanken = quizWithQuestionsFrom('Nur Datenbanken', $datenbanken);
    $other = quizWithQuestionsFrom('Sicherheit', $sicherheit);
    $empty = Quiz::factory()->create(['title' => 'Leer']);

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.quizzes.index')
        ->set('pathFilter', [$netze->id]);

    expect(listedQuizIds($component))->toBe([$onlyNetze->id, $mixed->id]);

    $component->set('pathFilter', [$netze->id, $datenbanken->id]);

    expect(listedQuizIds($component))->toBe([$onlyNetze->id, $mixed->id, $onlyDatenbanken->id])
        ->not->toContain($other->id, $empty->id);
});

test('a final quiz belongs to its path even without questions', function () {
    $path = LearningPath::factory()->create();
    $final = Quiz::factory()->pathFinal($path)->create();

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.quizzes.index')
        ->set('pathFilter', [$path->id]);

    expect(listedQuizIds($component))->toBe([$final->id]);
});

test('search and path filter combine', function () {
    $netze = LearningPath::factory()->create();
    $hit = quizWithQuestionsFrom('Netze Probe', $netze);
    quizWithQuestionsFrom('Netze Probe', LearningPath::factory()->create());
    quizWithQuestionsFrom('Wiederholung', $netze);

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.quizzes.index')
        ->set('search', 'probe')
        ->set('pathFilter', [$netze->id]);

    expect(listedQuizIds($component))->toBe([$hit->id]);
});

test('search and path filter are taken from the url', function () {
    $netze = LearningPath::factory()->create();
    $hit = quizWithQuestionsFrom('Netze Probe', $netze);
    quizWithQuestionsFrom('Netze Probe', LearningPath::factory()->create());

    $component = Livewire::actingAs($this->admin)
        ->withQueryParams(['q' => 'probe', 'paths' => [$netze->id]])
        ->test('pages::admin.quizzes.index')
        ->assertSet('search', 'probe');

    expect(listedQuizIds($component))->toBe([$hit->id]);
});

test('a filter without hits says so', function () {
    Quiz::factory()->create(['title' => 'Datenbanken']);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.quizzes.index')
        ->set('search', 'gibt es nicht')
        ->assertSee('Keine Quizze gefunden.')
        ->assertDontSee('Noch keine Quizze.');
});
