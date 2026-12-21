<?php

use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\LessonCompletion;
use App\Models\ProblemReport;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

test('an admin landing on the dashboard is sent to the admin dashboard', function () {
    $this->actingAs($this->admin)
        ->get(route('dashboard'))
        ->assertRedirect(route('admin.dashboard'));
});

test('an apprentice keeps the learner dashboard', function () {
    $learner = User::factory()->apprentice()->create();

    $this->actingAs($learner)
        ->get(learnRoute('dashboard', $learner))
        ->assertOk()
        ->assertSee('Das sind deine Lernpfade.');
});

test('the learner dashboard greets by the full name', function () {
    $learner = User::factory()->apprentice()->create(['name' => 'Muster Anna']);

    $this->actingAs($learner)
        ->get(learnRoute('dashboard', $learner))
        ->assertOk()
        ->assertSee('Hallo Muster Anna!');
});

test('the admin dashboard greets by the full name', function () {
    $this->admin->update(['name' => 'Muster Anna']);

    $this->actingAs($this->admin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('Hallo Muster Anna!');
});

test('an apprentice is forbidden on the admin dashboard', function () {
    $learner = User::factory()->apprentice()->create();

    $this->actingAs($learner)
        ->get(route('admin.dashboard'))
        ->assertForbidden();

    Livewire::actingAs($learner)
        ->test('pages::admin.dashboard')
        ->assertForbidden();
});

test('the admin dashboard shows no learner grid', function () {
    $path = LearningPath::factory()->published()->verified()->create(['title' => 'Netzwerkgrundlagen']);
    Lesson::factory()->for($path)->create();

    $this->actingAs($this->admin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertDontSee('Das sind deine Lernpfade.')
        ->assertSee('So steht deine Gruppe da.');
});

test('the cohort overview sums up all groups', function () {
    $first = Team::factory()->create(['name' => 'Lehrjahr 1']);
    $second = Team::factory()->create(['name' => 'Lehrjahr 2']);

    User::factory()->apprentice($first)->create();
    User::factory()->apprentice($first)->create();
    User::factory()->apprentice($second)->create();

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertOk();

    expect($component->instance()->summaries)->toHaveCount(2)
        ->and($component->instance()->learnerCount)->toBe(3);
});

test('the cohort overview counts apprentices active this week', function () {
    $this->travelTo(now()->setTime(9, 0));

    $path = LearningPath::factory()->published()->verified()->create();
    $lesson = Lesson::factory()->for($path)->create();

    // Zwei Gruppen mit *verschiedenen* Inaktivitäts-Schwellen: das Fenster der
    // Karte ist fix (ACTIVE_WINDOW_DAYS), die Schwellen dürfen es nicht biegen.
    $group = Team::factory()->create(['inactivity_threshold_days' => 30]);
    $other = Team::factory()->create(['inactivity_threshold_days' => 3]);

    $recent = User::factory()->apprentice($group)->create();
    $stale = User::factory()->apprentice($other)->create();
    User::factory()->apprentice($other)->create(); // war noch nie aktiv

    LessonCompletion::factory()->create([
        'user_id' => $recent->id,
        'lesson_id' => $lesson->id,
        'completed_at' => now()->subDays(3),
    ]);

    LessonCompletion::factory()->create([
        'user_id' => $stale->id,
        'lesson_id' => $lesson->id,
        'completed_at' => now()->subDays(9),
    ]);

    $component = Livewire::actingAs($this->admin)->test('pages::admin.dashboard');

    expect($component->instance()->activeCount)->toBe(1)
        ->and($component->instance()->learnerCount)->toBe(3)
        ->and($component->instance()->activePercent)->toBe(33);
});

test('an archived year drops out of the cohort figures', function () {
    $this->travelTo(now()->setTime(9, 0));

    $path = LearningPath::factory()->published()->verified()->create();
    $lesson = Lesson::factory()->for($path)->create();

    $running = Team::factory()->create(['name' => 'Lehrjahr 3']);
    $finished = Team::factory()->archived()->create(['name' => 'Lehrjahr 1']);

    User::factory()->apprentice($running)->create();
    $alumnus = User::factory()->apprentice($finished)->create();

    // Gestern noch aktiv — zählt trotzdem nicht, die Gruppe ist abgeschlossen.
    LessonCompletion::factory()->create([
        'user_id' => $alumnus->id,
        'lesson_id' => $lesson->id,
        'completed_at' => now()->subDay(),
    ]);

    $component = Livewire::actingAs($this->admin)->test('pages::admin.dashboard');

    expect($component->instance()->summaries)->toHaveCount(1)
        ->and($component->instance()->learnerCount)->toBe(1)
        ->and($component->instance()->activeCount)->toBe(0);
});

test('the admin dashboard works without any group', function () {
    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertOk();

    expect($component->instance()->learnerCount)->toBe(0)
        ->and($component->instance()->activeCount)->toBe(0)
        ->and($component->instance()->activePercent)->toBe(0);
});

test('the sidebar points the admin dashboard entry at the admin dashboard', function () {
    $this->actingAs($this->admin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee(route('admin.dashboard'), escape: false);
});

test('the admin dashboard stays within its query budget', function () {
    $path = LearningPath::factory()->published()->verified()->create();
    Lesson::factory()->for($path)->count(3)->create();

    foreach (range(1, 4) as $index) {
        $group = Team::factory()->create(['name' => "Gruppe {$index}"]);

        User::factory()->apprentice($group)->create();
        User::factory()->apprentice($group)->create();
    }

    $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();

    expect($queries)->toBeLessThan(20);
});

test('each running group gets a row that leads to its analytics', function () {
    $running = Team::factory()->create(['name' => 'Lehrjahr 3']);
    Team::factory()->archived()->create(['name' => 'Lehrjahr 1']);
    User::factory()->apprentice($running)->create();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertSeeHtml('href="'.route('admin.groups.analytics', $running).'"')
        ->assertSee('Lehrjahr 3')
        ->assertDontSee('Lehrjahr 1');
});

test('with nothing to do the dashboard says so', function () {
    Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertSeeHtml('data-test="todos-done"');
});

test('the to-do list names what needs attention and links to where it is fixed', function () {
    $this->travelTo(now()->setTime(9, 0));

    $group = Team::factory()->create(['name' => 'Lehrjahr 4']);
    // Alltäglich und deshalb bewusst keine Aufgaben: Pfade und freie Quizze ohne Gruppe.
    $orphan = LearningPath::factory()->published()->verified()->create(['title' => 'Ohne Gruppe']);
    $unverified = LearningPath::factory()->published()->create(['title' => 'Nicht geprüft']);
    $unverified->teams()->attach($group);
    $quiz = Quiz::factory()->published()->create(['title' => 'Freies Quiz']);
    ProblemReport::factory()->create();
    TeamInvitation::factory()->for($group)->expiresIn(2)->create();
    TeamInvitation::factory()->for($group)->create(['expires_at' => now()->subDays(3)]);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertDontSeeHtml('data-test="todos-done"')
        ->assertSeeHtml('data-test="todo-reports"')
        ->assertSeeHtml('href="'.route('admin.learning-paths.index', ['reports' => 1]).'"')
        ->assertDontSeeHtml('href="'.route('admin.learning-paths.edit', ['learningPath' => $orphan, 'tab' => 'groups']).'"')
        ->assertSeeHtml('href="'.route('admin.learning-paths.review', ['learningPath' => $unverified]).'"')
        ->assertDontSeeHtml('href="'.route('admin.quizzes.edit', ['quiz' => $quiz, 'tab' => 'groups']).'"')
        ->assertSeeHtml('data-test="todo-invitations-expiring"')
        ->assertSeeHtml('data-test="todo-invitations-expired"')
        ->assertSee('Lehrjahr 4: 1');
});

test('open reports are counted where they can be handled', function () {
    $path = LearningPath::factory()->published()->verified()->create();
    ProblemReport::factory()->forQuestion(Question::factory()->for($path)->create())->create();
    ProblemReport::factory()->forQuestion(Question::factory()->for($path)->create())->resolved()->create();

    $free = Question::factory()->create(['prompt' => 'Freie Frage mit Meldung']);
    ProblemReport::factory()->forQuestion($free)->create();

    $trashed = LearningPath::factory()->published()->verified()->create();
    ProblemReport::factory()->forQuestion(Question::factory()->for($trashed)->create())->create();
    $trashed->delete();

    $dashboard = fn () => Livewire::actingAs($this->admin)->test('pages::admin.dashboard');

    $dashboard()
        ->assertSee('1 offene Meldung von Teilnehmer_innen')
        ->assertSeeHtml('data-test="todo-question-reports"')
        ->assertSee('1 offene Meldung zu Fragen ohne Lernpfad')
        ->assertSeeHtml('href="'.route('admin.questions.edit', ['question' => $free]).'"')
        ->assertSee('Freie Frage mit Meldung');

    expect(Livewire::actingAs($this->admin)->test('pages::admin.learning-paths.index')
        ->set('withOpenReports', true)->instance()->paths->modelKeys())->toBe([$path->id]);

    $trashed->restore();

    $dashboard()->assertSee('2 offene Meldungen von Teilnehmer_innen');
});

test('reports on questions without a path alone still make a to-do', function () {
    ProblemReport::factory()->forQuestion(Question::factory()->create())->create();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertDontSeeHtml('data-test="todo-reports"')
        ->assertSeeHtml('data-test="todo-question-reports"')
        ->assertDontSeeHtml('data-test="todos-done"');
});

test('every reported question without a path stays reachable from the dashboard', function () {
    $questions = Question::factory()->count(6)->create();
    $questions->each(fn (Question $question) => ProblemReport::factory()->forQuestion($question)->create());
    ProblemReport::factory()->forQuestion($questions->first())->create();

    $html = Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertSee('7 offene Meldungen zu Fragen ohne Lernpfad')
        ->assertSeeHtml('href="'.route('admin.questions.index', ['reports' => 1]).'"')
        ->html();

    $linked = $questions->filter(fn (Question $question): bool => str_contains($html, 'href="'.route('admin.questions.edit', ['question' => $question]).'"'));

    expect($linked)->toHaveCount(5)
        ->and(substr_count($html, 'href="'.route('admin.questions.edit', ['question' => $questions->first()]).'"'))->toBe(1);

    $listed = Livewire::withQueryParams(['reports' => 1])
        ->actingAs($this->admin)
        ->test('pages::admin.questions.index')
        ->instance()->questions->pluck('id');

    expect($listed->sort()->values()->all())->toBe($questions->modelKeys());
});

test('an expired invitation drops off once the person is invited again', function () {
    $group = Team::factory()->create();
    TeamInvitation::factory()->for($group)->create(['email' => 'anna@example.com', 'expires_at' => now()->subDays(3)]);
    TeamInvitation::factory()->for($group)->expiresIn(10)->create(['email' => 'anna@example.com']);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertDontSeeHtml('data-test="todo-invitations-expired"');
});

test('a path changed since its verification shows up as a to-do', function () {
    $path = LearningPath::factory()->published()->verified()->create(['verified_at' => now()->subDay()]);
    $path->teams()->attach(Team::factory()->create());
    Lesson::factory()->for($path)->create();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertSeeHtml('data-test="todo-paths-changed"');
});

test('a trainer sees only the to-dos of their own groups and none of the content ones', function () {
    $own = Team::factory()->create(['name' => 'Eigene Gruppe']);
    $trainer = User::factory()->trainer($own)->create();
    $foreign = Team::factory()->create(['name' => 'Fremde Gruppe']);

    LearningPath::factory()->published()->verified()->create();
    ProblemReport::factory()->create();
    TeamInvitation::factory()->for($own)->expiresIn(1)->create();
    TeamInvitation::factory()->for($foreign)->expiresIn(1)->create();

    Livewire::actingAs($trainer)
        ->test('pages::admin.dashboard')
        ->assertDontSeeHtml('data-test="todo-reports"')
        ->assertDontSeeHtml('data-test="todo-paths-changed"')
        ->assertSee('Eigene Gruppe: 1')
        ->assertDontSee('Fremde Gruppe');
});
