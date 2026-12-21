# Admin-Handbuch

Dieses Handbuch beschreibt die Arbeit im Adminbereich von LEARN. Begriffe in
Anführungszeichen stehen so auf dem Bildschirm. Es gibt drei Rollen: Admins,
Trainer_innen und Teilnehmer_innen.

## Rollen und Gruppen

- **Admins** sehen alle Gruppen und verwalten Inhalte, Gruppen und
  Nutzer. Den ersten Admin legst du auf der Kommandozeile an:
  `php artisan lapp:make-admin`. Weitere Admins legst du unter „Nutzer“ an
  (siehe [Nutzer verwalten](#nutzer-verwalten)).
- **Trainer_innen** betreuen die Gruppen, die ihnen ein Admin zuweist, und sehen
  nur diese. Was sie dürfen, steht unter [Trainer_innen](#trainer_innen).
- **Teilnehmer_innen** gehören genau einer Gruppe an. Sie sehen nur sichtbare und
  freigegebene Lernpfade, die ihrer Gruppe zugewiesen sind, und die Quizze, die
  ihrer Gruppe ausgegeben sind.

### Trainer_innen

In ihren Gruppen können Trainer_innen:

- Mitglieder und Auswertungen ansehen
- Teilnehmer_innen einladen, einzeln oder per Liste, Einladungen zurückziehen und
  Aktivierungslinks herunterladen
- Teilnehmer_innen aus der Gruppe entfernen; das Konto und der Fortschritt bleiben
- Passwort-Links für Teilnehmer_innen erstellen
- sichtbare und freigegebene Lernpfade zuweisen und wieder entfernen

Sie benutzen dieselben Seiten wie Admins und sehen dort nur, was ihre Gruppen
betrifft: unter „Nutzer“ die eigenen Teilnehmer_innen, unter „Lernpfade“ die
sichtbaren und freigegebenen Pfade mit Titel, Kurzbeschreibung und Lernzielen, aber
ohne die Lektionen. Konten löschen, Namen ändern, Gruppen anlegen oder einstellen
und Inhalte bearbeiten können nur Admins.

Ein Trainer-Konto legst du unter „Nutzer“ mit „Trainer_in anlegen“ an: Name, E-Mail,
Startpasswort und die Gruppen. Das geht nur mit einer Adresse, die noch kein Konto
hat. Später änderst du die Zuweisung unter „Nutzer“ mit „Gruppen zuweisen“ in der
Zeile des Kontos oder auf der Seite der Gruppe unter „Trainer_innen“; sie wirkt
sofort. Eine Gruppe kann mehrere Trainer_innen haben und
umgekehrt.

## Gruppe anlegen und Teilnehmer_innen einladen

Unter „Gruppen“ legst du mit „Neue Gruppe“ eine Gruppe an. Ihre Seite („Gruppe
verwalten“) hat die Reiter „Mitglieder“, „Lernpfade“, „Auswertung“ und für Admins
„Trainer_innen“ und „Einstellungen“. Unter „Mitglieder“ lädst du Teilnehmer_innen
ein:

- **„Teilnehmer_in einladen“** lädt eine einzelne E-Mail-Adresse ein, auf Wunsch
  gleich mit Namen.
- **„Liste importieren“** („Mehrere einladen“) lädt eine Adressliste als
  `.csv` oder `.txt`. Die erste Spalte ist die E-Mail-Adresse, die zweite der Name
  (`E-Mail;Name`, getrennt durch Semikolon); bleibt sie leer, gibt es keinen
  Namen. Eine Kopfzeile und weitere Spalten, etwa aus Excel, stören nicht. Achte
  darauf, dass in der zweiten Spalte der ganze Name steht und nicht nur der
  Vorname. „Liste prüfen“ zeigt zuerst Namen und Status jeder Zeile: welche
  eingeladen werden und welche nicht (ungültige Adresse oder ungültiger Name,
  doppelt, schon Mitglied, schon eingeladen). Erst „Jetzt einladen“ legt die
  Einladungen an. Ist jemand inzwischen beigetreten oder eingeladen worden,
  überspringt LEARN die Zeile und nennt sie mit dem Grund.

Jede Einladung verschickt eine Mail mit einem Aktivierungslink. Mit dem Link legt
die Person ihr Konto an. Hast du einen Namen angegeben, wählt sie nur noch ihr
Passwort und kann den Namen im Profil nicht selbst ändern; das steuerst du unter
[Nutzer verwalten](#nutzer-verwalten). Ohne Namen wählt sie ihn selbst. Hat die
Adresse schon ein Konto, bleibt dessen Name unverändert. Ein Link gilt **30 Tage**;
abgelaufene Einladungen löscht LEARN einmal täglich.

**Ohne Mailserver** lädst du mit **„Aktivierungslinks“** eine CSV-Datei mit den
Links der Gruppe herunter und verteilst sie selbst. Sie enthält auch die Namen.
LEARN erzeugt die Datei bei jedem Download neu, und zwar nur aus den offenen
Einladungen: Angenommene, abgelaufene und zurückgezogene fehlen, ohne offene
Einladungen enthält sie nur die Kopfzeile. Die Datei enthält gültige
Zugangslinks: Behandle sie wie eine Passwortliste, gib allen nur ihren eigenen
Link und lösche Kopien und Ausdrucke, sobald alle aktiviert sind.

Unter „Offene Einladungen“ stehen nur Einladungen, die noch angenommen werden
können; dieselbe Zahl zeigt die Gruppenübersicht. Mit „Einladung zurückziehen“
ziehst du eine Einladung zurück, ihr Link führt danach ins Leere.

### Gruppe pflegen

Unter „Einstellungen“ änderst du den Namen und diese Punkte:

- **Inaktivitäts-Schwelle:** Ab wie vielen Tagen ohne Aktivität die Auswertung
  Teilnehmer_innen als inaktiv meldet. Sie gilt je Gruppe.
- **„Gruppe archivieren“** nimmt eine abgeschlossene Gruppe aus den Kennzahlen des
  Dashboards. Gelöscht wird nichts, die Auswertung bleibt erreichbar, und
  „Gruppe wieder aufnehmen“ macht es rückgängig.
- **„Gruppe löschen“** verlangt die Eingabe des Gruppennamens. Die Konten der
  Teilnehmer_innen bleiben bestehen, außer du setzt ausdrücklich das Häkchen, sie
  mitzulöschen. Der Dialog nennt ihre Anzahl und bis zu zehn Namen. Ändert sich die
  Gruppe, während er offen ist, löscht LEARN nichts und zeigt den neuen Stand.

## Lernpfade importieren

Lernpfade entstehen als JSON-Datei, zum Beispiel mit dem Skill
[`learn-content`](../.ai/skills/learn-content/SKILL.md). So kommt eine Datei in
LEARN:

1. Unter „Lernpfade“ auf **„Lernpfad importieren“**.
2. Datei wählen (`.json` bis 2 MB oder ein ZIP aus einem Export mit Bildern) und
   **„Datei prüfen“**. Die Vorschau zeigt den Pfad oder die gefundenen Fehler; noch
   wird nichts angelegt.
3. **„Jetzt importieren“** legt den Pfad an.

Der Import legt **immer neu an**. Gibt es den Slug schon, auch im Papierkorb,
entsteht eine Kopie: Der Slug erhält vier zufällige Zeichen, der Titel den Zusatz
„(Kopie)“. Ein bestehender Pfad wird nie überschrieben. Ist die gewünschte Position
in der Reihenfolge besetzt, landet der Pfad am Ende.

Ein importierter Pfad ist immer **nicht sichtbar**, **nicht freigegeben** und
**keiner Gruppe zugewiesen**; auch sein Abschluss-Quiz ist nicht sichtbar.

## Prüfen, freigeben, sichtbar schalten

Teilnehmer_innen sehen einen Pfad nur, wenn er **freigegeben** und **sichtbar** ist und
**ihrer Gruppe zugewiesen** ist. Das sind getrennte Schritte:

1. **Freigabe:** In der Detailansicht des Pfades öffnest du die Freigabeansicht. Sie
   zeigt alle Lektionen und Fragen mit ihren Quellenbelegen (Quelle und Seite,
   Folie oder Abschnitt). Prüfe die Inhalte gegen die Quellen und bestätige mit
   **„Freigabe erteilen“**. Das geht nur, wenn jede Lektion und jede Frage einen
   Beleg hat und alle Quellen der Installation bekannt sind. Bis dahin nennt der
   Kasten oben, was fehlt, und „Nur offene Punkte“ blendet alles Erledigte aus.
   Über den Titel einer Lektion oder Frage oder über „Beleg ergänzen“ kommst du
   direkt zum Nachtragen; eine Frage führt mit „Zurück“ wieder zur Freigabe.
2. **Sichtbar schalten:** „Sichtbar schalten“ in der Liste oder in der
   Detailansicht. „Unsichtbar schalten“ nimmt den Pfad für alle wieder weg.
3. **Gruppen zuweisen:** in der Detailansicht unter „Gruppen“ (siehe
   [Lernpfade bearbeiten](#lernpfade-bearbeiten)) oder auf der
   Seite der Gruppe unter „Lernpfade“. Ohne Zuweisung sieht den Pfad
   niemand, auch wenn er sichtbar ist.
4. **Abschluss-Quiz sichtbar schalten:** Das Abschluss-Quiz hat einen eigenen
   Status. Schalte es unter „Quizze“ sichtbar, sonst sehen die Teilnehmer_innen den Pfad
   ohne Quiz.

Ändert sich nach der Freigabe der Inhalt eines Pfades, erscheint das Badge **„Seit
Freigabe geändert“**. Die Freigabe bleibt bestehen; prüfe die Änderung und erteile
die Freigabe bei Bedarf neu. Reihenfolge, Sichtbarkeit und die Freigabe selbst
zählen nicht als Änderung. „Freigabe zurückziehen“ nimmt die Freigabe weg.

## Lernpfade bearbeiten

Die Detailansicht eines Pfades hat drei Reiter: **„Lektionen“** (Start),
**„Gruppen“** und **„Einstellungen“**. Oben stehen für alle Reiter Freigabe,
Sichtbar schalten, Exportieren und Aktualisierung hochladen.

- **Pfad** (Reiter „Einstellungen“, mit „Speichern“ unter dem Formular; dort auch
  der Schalter für Problem-Meldungen und „Lernpfad löschen“): Titel, Slug, Kurzbeschreibung, Lernziele, Schwierigkeit, geschätzte
  Dauer, Bestehensgrenze. Den Slug siehst du nur: Er entsteht beim Anlegen oder Import,
  steht in jedem Link auf den Pfad und in der Content-Datei und lässt sich danach nicht
  mehr ändern. Ein neuer Titel lässt ihn unverändert.
- **Lektionen:** anlegen, umbenennen, per Ziehen sortieren, löschen. Die
  Zwischen-Checks einer gelöschten Lektion wandern in den Fragen-Pool des Pfades.
- **Blöcke** einer Lektion („Blöcke bearbeiten“): Markdown-Text, Callout, Aufgabe
  zum Aufklappen, Code, Diagramm (Mermaid), Bild oder Video, Glossar,
  Abschnittstrenner. Im Reiter „Inhalt“ stehen die Blöcke so, wie Teilnehmer_innen
  sie sehen; „Bearbeiten“ öffnet das Formular eines Blocks, „Block speichern“
  schließt es wieder. Es ist immer nur ein Formular offen, und vor dem Wechsel
  fragt die Seite, ob ungespeicherte Änderungen verworfen werden sollen. Titel und
  Quellenbelege der Lektion stehen im Reiter „Details“. Bilder lädst du im
  Blockformular hoch.
- **Quellenbelege** je Lektion und je Frage: Quelle und genau eine Fundstelle.
- **Gruppen:** Einen sichtbaren Pfad sehen nur die zugewiesenen Gruppen; ohne
  Zuweisung sieht ihn niemand. Im Reiter „Gruppen“ weist du einzelne Gruppen mit „Zuweisen“ zu und nimmst
  sie mit „Entfernen“ wieder heraus; „Allen Gruppen zuweisen“ weist alle laufenden
  Gruppen auf einmal zu, archivierte nicht. Die Änderung gilt sofort. Nimmst du eine
  Gruppe heraus, bleibt der Fortschritt ihrer Teilnehmer_innen erhalten und ist wieder da,
  sobald du sie erneut zuweist. Ist ein Pfad sichtbar, aber keiner Gruppe
  zugewiesen, weist ein Hinweis über den Reitern darauf hin. In der Liste „Lernpfade“ zeigt ein
  Badge, wie vielen Gruppen ein Pfad zugewiesen ist, oder „Keine Gruppe“; auf der
  Seite einer Gruppe stehen die freigegebenen Pfade, die ihr zugewiesen sind. Neue
  Gruppen bekommen nichts automatisch. Wird die einzige zugewiesene Gruppe
  gelöscht, sieht den Pfad niemand mehr. Zuweisungen gehören nicht zum Export.

Oben in der Detailansicht steht dauerhaft ein Hinweis, wenn ein erneuter Upload des
exportierten Pfades scheitern würde, etwa an einer fehlenden Quellenangabe. Die
einzelnen Probleme klappst du dort auf.

Unter „Fragen“ liegt der **Fragen-Pool**. Eine Frage mit Lektion ist ein
**Zwischen-Check** und erscheint in der Lektion; eine Frage ohne Lektion ist eine
**Pool-Frage** des Pfades. Fragetypen: eine richtige Antwort, mehrere richtige
Antworten, Wahr oder Falsch. Jede Frage braucht eine Begründung, die Teilnehmer_innen nach
einer falschen Antwort sehen.

Die Reihenfolge der Pfade änderst du in der Liste „Lernpfade“ per Ziehen. Das
Suchfeld über der Liste filtert nach Titel und Zusammenfassung, ohne auf
Groß- und Kleinschreibung zu achten. Der Schalter „Mit offenen Meldungen“ zeigt nur
Pfade, zu denen noch unbearbeitete Meldungen vorliegen. Suchbegriff und Schalter
stehen in der Adresse und bleiben beim Neuladen erhalten. Solange gesucht oder
gefiltert wird, lässt sich die Reihenfolge nicht ändern; der Papierkorb wird nicht
mitgefiltert.

### Meldungen von Teilnehmer_innen

Neben jedem Block und jeder Frage finden Teilnehmer_innen ein Fahnen-Symbol, über das
sie ein Problem melden: „Fachlich falsch“, „Unverständlich“ oder „Darstellung
fehlerhaft“, bei Fragen zusätzlich „Mehrdeutig“ und „Lösung falsch“, dazu optional
ein Text. Bei Fragen steht dabei, wo sie gemeldet wurden: in der Lektion, in der
Übung oder im Quiz.

Meldungen sind **immer anonym**: LEARN speichert weder Namen noch Gruppe und zeigt
nur das Datum, nicht die Uhrzeit. Wird ein Block oder eine Frage gelöscht, sind auch
ihre Meldungen weg; sonst bleiben sie stehen, auch erledigte.

Wo Meldungen offen sind, zeigt ein rotes Badge mit der Anzahl: in der Liste
„Lernpfade“, an den Lektionen eines Pfades, in der Quizliste, in der Fragenliste und
an jedem Block im Lektionseditor. Ein Klick auf das Badge am Block öffnet rechts die
Meldungen dieses Blocks; „Meldungen (n)“ oben im Lektionseditor zeigt alle Meldungen
der Lektion, nach Block gruppiert. Meldungen zu Fragen öffnest du im Fragenformular
über das Badge oder das Fahnen-Symbol oben. Dort setzt du „Erledigt“ oder „Nicht
relevant“, optional mit Notiz; „Wieder öffnen“ macht das rückgängig. Abgeschlossene
Meldungen sind ausgeblendet, bis du sie unten im Flyout einblendest. Wurde der Block
oder die Frage nach der Meldung bearbeitet, steht „Seit der Meldung geändert“ dabei.
In der Fragenliste filtert der Schalter „Mit offenen Meldungen“.

Im Pfad schaltest du mit „Teilnehmer_innen können Probleme melden“ die Meldungen für
diesen Pfad ab oder wieder an. Die Änderung gilt sofort und zählt nicht als
Inhaltsänderung. Admins sehen das Fahnen-Symbol nie; sie korrigieren direkt im
Editor.

## Quizze

Unter „Quizze“ gibt es zwei Arten:

- **Abschluss-Quiz:** gehört zu genau einem Pfad, höchstens eines je Pfad. Es nimmt
  nur **Pool-Fragen des eigenen Pfades** auf, keine Zwischen-Checks und keine Fragen
  anderer Pfade. Teilnehmer_innen sehen es, wenn sie den Pfad sehen und das Quiz sichtbar ist.
- **Freies Quiz:** stellt Fragen aus beliebigen Pfaden zusammen. Du schaltest es
  sichtbar und gibst es mit „An Gruppen ausgeben“ bestimmten Gruppen aus; Teilnehmer_innen finden es unter „Üben“.

Über der Liste suchst du im Quiztitel und grenzt mit „Lernpfade“ auf einen oder
mehrere Pfade ein. Ein Quiz erscheint, sobald eine seiner Fragen aus einem der
gewählten Pfade stammt; Abschluss-Quizze erscheinen bei ihrem Pfad auch ohne Fragen.
Suche und Auswahl stehen in der Adresse und bleiben beim Neuladen erhalten.

Die Seite eines Quiz hat drei Reiter. Unter **„Fragen“** suchst du Pool-Fragen,
grenzt sie nach Lernpfad und Typ ein und fügst sie mit Enter oder Klick hinzu;
darunter ziehst du die Quiz-Fragen in die gewünschte Reihenfolge. **„Gruppen“**
gibt es nur bei freien Quizzen, dort gibst du das Quiz aus. Unter
**„Einstellungen“** änderst du Titel, Art, Bestehensgrenze und „Fragen mischen“
(Reihenfolge je Versuch neu) und löschst das Quiz.

Daneben stellen sich Teilnehmer_innen unter „Üben“ selbst **Übungsquizze** aus zufälligen
Fragen freigegebener Pfade zusammen. Die gehören ihnen allein und erscheinen nicht in
deiner Quizliste; ihre Antworten fließen aber in die Auswertung der Schwachstellen.

## Exportieren und Papierkorb

- **„Exportieren“** lädt einen Pfad als JSON herunter, mit hochgeladenen Bildern als
  ZIP. Gibt es Hindernisse für einen erneuten Upload, nennt LEARN sie vorher;
  herunterladen kannst du trotzdem („Trotzdem herunterladen“). Alle Pfade auf einmal
  exportiert `php artisan lapp:content:export --all`.
- **Meldungen im Export:** Hat ein Pfad Meldungen, fragt der Export, welche
  mitkommen: „Ohne Meldungen“, „Nur offene Meldungen“ (vorgewählt) oder „Alle
  Meldungen“. Sie stehen in der Datei direkt am Block bzw. an der Frage, mit
  Kategorie, Text, Status, Datum und deiner Notiz, nie mit Namen. So kannst du den
  Pfad samt Meldungen überarbeiten lassen. Auf der Kommandozeile:
  `--feedback=open` oder `--feedback=all`; ohne die Option exportiert LEARN keine
  Meldungen. Lädst du eine solche Datei über „Lernpfad importieren“ hoch, entsteht
  ein neuer Pfad ohne Meldungen.
- **„Aktualisierung hochladen“** (Pfeil nach oben auf der Bearbeitungsseite) spielt
  einen überarbeiteten Export in denselben Pfad zurück. LEARN erkennt Lektionen,
  Blöcke und Fragen an ihren Schlüsseln, auch wenn sie umsortiert wurden; Einträge
  ohne Schlüssel kommen neu dazu, Einträge, die in der Datei fehlen, werden
  entfernt. Die Datei muss ein Export dieses Pfades sein (gleicher Name, mit
  Schlüsseln, keine Einträge anderer Pfade), sonst ändert LEARN nichts und nennt
  den Grund. Vor dem Schreiben zeigt die Vorschau, was neu, geändert, verschoben
  und entfernt wird. Hängen an entfernten Einträgen Meldungen, Antworten oder
  Abschlüsse, musst du das ausdrücklich bestätigen. Gespeicherte Ergebnisse
  bleiben: Alte Antworten und bestandene Quizze werden nicht neu bewertet, eine
  neue Lektion ist für alle offen. Meldungen, die in der Datei von „offen“ auf
  „erledigt“ oder „nicht relevant“ stehen, übernimmt LEARN mit Notiz und dir als
  Bearbeiter_in; andere Statuswechsel und neue Meldungen aus der Datei nicht. Der
  Pfad wird danach wieder zum Entwurf, seine Freigabe ist zurückgesetzt, die
  Gruppenzuweisungen bleiben. Prüfe und veröffentliche ihn erneut.
- **Löschen** verschiebt einen Pfad in den Papierkorb („Gelöschte Lernpfade“). Von
  dort holst du ihn mit „Wiederherstellen“ zurück, er landet am Ende der
  Reihenfolge. **„Endgültig löschen“** entfernt ihn samt Lektionen, Fragen, Quiz und
  den Versuchen und Antworten der Teilnehmer_innen; LEARN zeigt vorher, wie viel daran hängt.

## Auswertung

- **Dashboard:** oben die Zahl der Teilnehmer_innen, die in den letzten sieben Tagen
  aktiv waren. Darunter **„Zu erledigen“**: offene Meldungen (zu Pfaden und, getrennt, zu
  Fragen ohne Lernpfad; Pfade im Papierkorb zählen nicht), sichtbare, aber nicht
  freigegebene oder seit der Freigabe geänderte Pfade, Einladungen, die in drei Tagen ablaufen oder in
  den letzten 14 Tagen ohne Beitritt abgelaufen sind (eine neue Einladung derselben
  Adresse erledigt das), und inaktive Teilnehmer_innen je Gruppe. Jeder Eintrag führt
  dorthin, wo du ihn erledigst. Trainer_innen sehen nur die Einladungen und Inaktiven
  ihrer Gruppen. Ganz unten **„Deine Gruppen“** mit einer Zeile je laufender Gruppe;
  der Name öffnet ihre Auswertung. Archivierte Gruppen zählen nicht mit.
- **Auswertung einer Gruppe:** Lesefortschritt je Pfad (nur die Pfade, die die
  Gruppe sieht), Verteilung der Teilnehmer_innen nach Lesefortschritt, Abschluss-Quizze mit
  Bestehensquote, ausgegebene freie Quizze und inaktive Teilnehmer_innen. Die Bestehensquote zählt alle Mitglieder der
  Gruppe, nicht nur die, die angetreten sind.
- **Auswertung einzelner Teilnehmer_innen:** in den Reitern „Lernpfade“,
  „Quiz-Versuche“ und „Schwachstellen“. Schwachstellen sind die Fragen, die die Person am häufigsten falsch beantwortet.

Alle Zahlen werden beim Aufruf aus den Lernergebnissen berechnet, ändern sich also
sofort mit den Inhalten. LEARN speichert nur Lernergebnisse: abgeschlossene
Lektionen, Quizversuche und Antworten. Klicks, Seitenaufrufe und Verweildauer
erfasst es nicht.

## Nutzer verwalten

Unter „Nutzer“ findest du alle Konten mit Gruppe und letzter Aktivität. Ein Konto
löschst du nach Eingabe des Namens endgültig, samt Fortschritt, Versuchen und
Passkeys. Inhalte, die die Person angelegt hat, bleiben erhalten. Zwei Konten lassen
sich hier nicht löschen: dein eigenes (das geht in den Kontoeinstellungen) und das
des letzten Admins, damit sich niemand aussperrt. Derselbe Schutz gilt in den
Kontoeinstellungen: Bist du der letzte Admin, siehst du dort statt „Account
löschen“ einen Hinweis.

Mit „Name bearbeiten“ korrigierst du den Namen jedes Kontos. Bei Teilnehmer_innen
legt die Checkbox „Name von Teilnehmer_in änderbar“ fest, ob die Person ihn im
Profil selbst ändern darf. Sie folgt nur deiner Auswahl, eine Namensänderung allein
ändert sie nicht. Wurde der Name bei der Einladung vorgegeben, ist sie zunächst aus.

Hat jemand das Passwort vergessen, erzeugst du mit „Passwort-Link“ (Schlüssel-Symbol)
einen Link, mit dem die Person selbst ein neues Passwort wählt; du erfährst es nie.
Der Link erscheint nach der Bestätigung einmal zum Kopieren und gilt **24 Stunden**,
gib ihn nur an diese Person weiter. Ist ein Mailserver eingerichtet, bekommt sie
zusätzlich die normale Mail zum Zurücksetzen; der Dialog sagt dir, ob eine Mail
ging. Das bisherige Passwort gilt, bis der Link benutzt wird, und ein neuer Link
macht den vorherigen ungültig. Mit dem neuen Passwort werden alle anderen Sitzungen
des Kontos abgemeldet, Passkeys und Zwei-Faktor-Anmeldung bleiben. Das geht für alle Konten, nicht für dein eigenes Konto (das Passwort
änderst du in den Einstellungen). Kommt kein Admin mehr hinein, gibt
`php artisan lapp:password-link <E-Mail>` auf dem Server den Link aus.

Mehrere Teilnehmer_innen löschst du gemeinsam: Hake sie in der Liste an oder wähle über
das Kästchen im Tabellenkopf alle Teilnehmer_innen der aktuellen Seite, dann „Ausgewählte
löschen“. Der Dialog nennt bis zu zehn Namen und die Summe der erledigten Lektionen
und Quizversuche, bestätigt wird mit der Anzahl. Die Auswahl gilt nur für die
aktuelle Seite; Gruppe und Suche helfen beim Eingrenzen, und ein Filter- oder
Seitenwechsel leert sie. Admins und Trainer_innen lassen sich nicht anhaken, sie
löschst du einzeln.

Mit „Administrator erstellen“ legst du einen weiteren Admin an: Name, E-Mail
und ein Startpasswort, das du ihm mitteilst. Er meldet sich damit an und ändert es
in den Einstellungen. Das Formular legt nur neue Konten an; gehört die Adresse
schon einer anderen Person, lehnt es sie ab. Ein bestehendes Konto zum Admin machen
kann nur `php artisan lapp:make-admin` auf der Kommandozeile.
