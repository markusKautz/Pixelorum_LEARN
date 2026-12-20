@props(['expanded' => false])

{{--
    Ein Eintrag der Aufklappliste. Startet zugeklappt, mit `expanded` offen; x-id liefert eine
    eindeutige ID, über die Überschrift (aria-controls) und Inhalt
    zusammenfinden.
--}}
<div
    x-data="{ open: @js((bool) $expanded) }"
    x-id="['accordion-content']"
    {{ $attributes }}
>
    {{ $slot }}
</div>
