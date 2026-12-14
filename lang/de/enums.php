<?php

/*
|--------------------------------------------------------------------------
| Enum-Labels
|--------------------------------------------------------------------------
|
| Namespaced Keys je Enum (statt flacher Keys in de.json): Case-Namen wie
| "Draft", "Custom" oder "Markdown" sind zu generisch für den globalen,
| namensraumlosen Key-Space von de.json und könnten anderswo im UI eine
| andere Übersetzung brauchen.
|
*/

return [

    'question_type' => [
        'single' => 'Einfachauswahl',
        'multiple' => 'Mehrfachauswahl',
        'boolean' => 'Wahr/Falsch',
    ],

    'quiz_kind' => [
        'path_final' => 'Abschluss-Quiz',
        'custom' => 'Freies Quiz',
        'practice' => 'Übungsquiz',
    ],

    'path_status' => [
        'draft' => 'Nicht sichtbar',
        'published' => 'Sichtbar',
    ],

    'review_status' => [
        'unreviewed' => 'Ungeprüft',
        'verified' => 'Geprüft',
    ],

    'lesson_block_type' => [
        'markdown' => 'Fließtext',
        'accordion' => 'Aufklappbereich',
        'callout' => 'Hinweisbox',
        'code_snippet' => 'Code-Beispiel',
        'diagram' => 'Diagramm',
        'media' => 'Medien',
        'glossary' => 'Glossar',
        'section_break' => 'Abschnitt',
    ],

    'progress_status' => [
        'not_started' => 'Nicht begonnen',
        'in_progress' => 'In Arbeit',
        'completed' => 'Abgeschlossen',
    ],

    'report_category' => [
        'factually_wrong' => 'Fachlich falsch',
        'unclear' => 'Unverständlich',
        'display_broken' => 'Darstellung fehlerhaft',
        'ambiguous' => 'Mehrdeutig',
        'wrong_solution' => 'Lösung falsch',
    ],

    'report_status' => [
        'open' => 'Offen',
        'resolved' => 'Erledigt',
        'dismissed' => 'Nicht relevant',
    ],

    'report_context' => [
        'lesson' => 'Lektion',
        'practice' => 'Übung',
        'quiz' => 'Quiz',
    ],

    'feedback_scope' => [
        'none' => 'Ohne Meldungen',
        'open' => 'Nur offene Meldungen',
        'all' => 'Alle Meldungen',
    ],

];
