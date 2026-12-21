<?php

use App\Http\Controllers\Admin\DownloadInvitationsController;
use App\Http\Controllers\Admin\ExportLearningPathController;
use Illuminate\Support\Facades\Route;

/*
 * Admin-Bereich (Konzept g): bewusst ohne EnsureTeamMembership — der Admin
 * agiert global über alle Gruppen, seine Autorität kommt aus Gate::before
 * und nicht aus Team-Rollen. Trainer_innen benutzen dieselben Seiten
 * (`can:manage-groups`) und sehen dort nur, was ihre Gruppen betrifft (#83).
 * Die Middleware schützt das initiale Laden der Seiten; jede Livewire-Aktion
 * autorisiert zusätzlich einzeln.
 */
Route::prefix('admin')
    ->name('admin.')
    ->middleware(['auth', 'verified', 'can:manage-groups'])
    ->group(function () {
        // Seit S5.5 gibt es ein Admin-Dashboard — der Einstieg zeigt dorthin
        // statt mitten in die Inhaltsverwaltung (Review N4).
        Route::redirect('/', '/admin/dashboard');

        // Der Routenname `dashboard` bleibt dem Teilnehmer_innen-Dashboard (Login,
        // Sidebar und Team-Switcher hängen daran); Admins bekommen ihr eigenes
        // Ziel, auf das die Teilnehmer_innen-Seite sie weiterleitet (Entscheidung 8).
        Route::livewire('dashboard', 'pages::admin.dashboard')
            ->name('dashboard');

        Route::livewire('learning-paths', 'pages::admin.learning-paths.index')
            ->name('learning-paths.index');

        // Die Detailseite: Admins bearbeiten, Trainer_innen weisen ihren Gruppen zu.
        // Livewire prüft die Middleware auch bei jeder Aktion der Seite.
        Route::livewire('learning-paths/{learningPath}/{tab?}', 'pages::admin.learning-paths.edit')
            ->whereIn('tab', ['groups', 'settings'])
            ->middleware('can:assign,learningPath')
            ->name('learning-paths.edit');

        /*
         * Die Nutzerliste (S5.7.3) liegt bewusst **neben** den Gruppen und nicht
         * darunter: sie ist der einzige Weg zu einer Teilnehmer_in, der keiner Gruppe
         * angehört — genau der Zustand, den eine Gruppenlöschung hinterlässt.
         */
        Route::livewire('users', 'pages::admin.users.index')
            ->name('users.index');

        Route::livewire('groups', 'pages::admin.groups.index')
            ->name('groups.index');

        Route::livewire('groups/{team}', 'pages::admin.groups.show')
            ->name('groups.show');

        Route::livewire('groups/{team}/learning-paths', 'pages::admin.groups.paths')
            ->name('groups.paths');

        Route::livewire('groups/{team}/trainers', 'pages::admin.groups.trainers')
            ->middleware('can:admin')
            ->name('groups.trainers');

        Route::livewire('groups/{team}/settings', 'pages::admin.groups.settings')
            ->middleware('can:admin')
            ->name('groups.settings');

        /*
         * Die Auswertung hängt unter der Gruppe statt in einem eigenen
         * Sidebar-Bereich (Sprint-5-Entscheidung 2): der Admin denkt in
         * Gruppen, nicht in „Analytics".
         *
         * Der Drilldown-Parameter heißt `{member}`, obwohl das URL-Segment
         * „learners" lautet: scopeBindings leitet den Relationsnamen aus dem
         * Parameter ab (`member` → `Team::members()`), und ein_e Teilnehmer_in einer
         * fremden Gruppe ergibt damit 404 statt einer Seite mit
         * widersprüchlichem Kopf.
         */
        /*
         * Ein gewöhnlicher Controller statt einer Livewire-Seite: hier wird
         * eine Datei ausgeliefert, keine Oberfläche gerendert. Die Route
         * autorisiert zusätzlich über die TeamPolicy, weil die Middleware nur das
         * Betreten des Bereichs regelt.
         */
        Route::get('groups/{team}/invitations.csv', DownloadInvitationsController::class)
            ->name('groups.invitations');

        Route::livewire('groups/{team}/analytics', 'pages::admin.analytics.group')
            ->name('groups.analytics');

        Route::livewire('groups/{team}/learners/{member}/{tab?}', 'pages::admin.analytics.learner')
            ->whereIn('tab', ['attempts', 'weak-spots'])
            ->name('groups.learner')
            ->scopeBindings();
    });

// Inhalte bearbeiten: nur Admins.
Route::prefix('admin')
    ->name('admin.')
    ->middleware(['auth', 'verified', 'can:admin'])
    ->group(function () {
        Route::livewire('learning-paths/{learningPath}/review', 'pages::admin.learning-paths.review')
            ->name('learning-paths.review');

        Route::get('learning-paths/{learningPath}/export.json', ExportLearningPathController::class)
            ->name('learning-paths.export');

        Route::livewire('learning-paths/{learningPath}/lessons/{lesson}/{tab?}', 'pages::admin.lessons.edit')
            ->whereIn('tab', ['details'])
            ->name('lessons.edit')
            ->scopeBindings();

        Route::livewire('questions', 'pages::admin.questions.index')
            ->name('questions.index');

        // Vor der {question}-Route registriert, damit „create" nicht bindet
        Route::livewire('questions/create', 'pages::admin.questions.form')
            ->name('questions.create');

        Route::livewire('questions/{question}', 'pages::admin.questions.form')
            ->name('questions.edit');

        Route::livewire('quizzes', 'pages::admin.quizzes.index')
            ->name('quizzes.index');

        Route::livewire('quizzes/{quiz}/{tab?}', 'pages::admin.quizzes.edit')
            ->whereIn('tab', ['groups', 'settings'])
            ->name('quizzes.edit');

    });
