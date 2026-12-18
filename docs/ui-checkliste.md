# Oberflächen-Checkliste (modernes Web)

Ergänzt `docs/modern-design.md` (wie es aussieht) um die Frage **„Versteht ein Mensch es auf Anhieb?“**.
Entstanden aus Martins Korrekturen (Stand 2026-12-18). Jede neue Korrektur wird hier eine neue Regel.

## Drei Stufen der Prüfung

1. **Regeltest** `tests/Integration/Ui/UiRulesTest.php` – klickt sich vom Dashboard durch alle erreichbaren Seiten
   (Admin mit allen Rechten, Daten in allen Bereichen) und prüft die messbaren Regeln U01–U14. Bericht:
   `var/reports/ui-befunde.md`. Bekannte Befunde stehen in `tests/Integration/Ui/ui-befunde-bekannt.txt`; der Test
   schlägt nur bei **neuen** an. Nach dem Beheben: `UI_BEFUNDE_AKTUALISIEREN=1 php bin/phpunit --filter UiRulesTest`.
2. **Aufgaben-Tests** (`tests/Integration/Ui/*TaskTest.php`) – eine echte Aufgabe nur über sichtbare Beschriftungen
   lösen, Klicks/Eingaben zählen (Budget), nach jedem Abschicken eine Rückmeldung verlangen, prüfen ob der nächste
   Schritt angeboten wird. Bericht: `var/reports/ui-aufgaben.md`. Mit `UI_SNAP=1` liegen die Seiten zusätzlich unter
   `var/reports/ui-snap/` für die Sichtprüfung.
3. **Sichtprüfung vor der Übergabe** – jede neue/geänderte Seite einmal als Erstnutzer ansehen (Fragen unten).

## Grundsätze (aus Martins Korrekturen)

| # | Grundsatz | Beispiel aus der Praxis |
|---|---|---|
| G1 | **Ein Weg pro Ziel.** Nichts doppelt anbieten. | Zurück-Knöpfe neben Menü/Reitern/Pfadzeile entfernt |
| G2 | **Nur zeigen, was hilft.** Keine Zahlen, Abzeichen oder Hinweise ohne Nutzen. | Nummern und Zähler im Menü entfernt |
| G3 | **Nur anbieten, was fachlich passt.** | Kein „E-Rechnung (XML)“ beim Lieferschein |
| G4 | **Eingabe so, wie Menschen denken.** Einheiten und Begriffe aus dem Alltag. | Preise als € je Stunde brutto statt € je Minute netto |
| G5 | **Gleiche Sache = gleicher Name, überall.** | „Reserviert für“, „nicht geflogen“, „archivieren“ statt „löschen“ |
| G6 | **Sagen, was passiert – vorher.** Knöpfe mit Verb und Gegenstand, bei Folgen eine Vorschau. | „Geld eingegangen?“ mit „Was passiert“, „Abschließen & PDF“ |
| G7 | **Der nächste Schritt ist sichtbar.** Nach einer Aktion: Rückmeldung + Weg zum nächsten Schritt. | – (neu, aus dem Aufgaben-Test) |
| G8 | **Probleme früh zeigen, nicht erst am Ende.** | – (neu: fehlende Anschrift erst beim Abschließen) |
| G9 | **Nichts geht verloren.** Archivieren/inaktiv statt löschen, Rückfrage vor Folgenreichem, Rückgängig wo möglich. | Löschmodell, Flugbuch-Mülltonne mit Rückgängig |
| G10 | **Wenig Text, keine Technik.** Kein Fachjargon (XML, CII, IDs), keine Rohwerte, kurze Sätze. | Altsystem statt FSM |
| G11 | **Seltenes und Gefährliches tritt zurück.** Die Hauptaktion steht vorne, Löschen/Zurücksetzen hinten oder im Untermenü. | – |
| G12 | **Man bleibt im Ablauf.** Eine Aktion führt nicht unerwartet in einen anderen Bereich. | – (neu: nach „Abschließen“ landet man im Belegarchiv) |

## Messbare Regeln (Regeltest)

| Regel | Prüft | Grundsatz |
|---|---|---|
| U01 | Seite hat Karteireiter (`ph.tabs`) | Design |
| U02 | kein eigener Zurück-Knopf | G1 |
| U03 | neben „… speichern“ steht „Abbrechen“ | G9 |
| U04 | jedes Eingabefeld hat eine Beschriftung (Platzhalter allein reicht nicht; Suchfeld mit Lupe ausgenommen) | G6 |
| U05 | Knöpfe haben Text oder Tooltip, keine Allerweltswörter („OK“, „Los“, „Weiter“) | G6 |
| U06 | Löschen/Stornieren/Zurücksetzen fragt nach (confirm oder aufklappende Bestätigung) | G9 |
| U07 | Umlaute statt Umschrift („für“ statt „fuer“) | G10 |
| U08 | keine technischen/englischen Begriffe, keine Rohwerte („entwurf“, „school“) in Tabellen | G10 |
| U09 | keine Eingabe „pro Minute“ | G4 |
| U10 | keine Emoji (Linien-Icons aus `_icons.html.twig`) | Design |
| U11 | kein Link führt ins Leere (404/500) | G1 |
| U12 | höchstens 6 Aktionen in einer Zeile | G11 |
| U13 | knappe Leermeldungen nennen den nächsten Schritt | G7 |
| U14 | keine Zahlen im Menü | G2 |

## Fragen der Sichtprüfung (Stufe 3)

1. Was ist hier die Aufgabe – erkenne ich sie in 5 Sekunden?
2. Was klicke ich zuerst? Ist die Hauptaktion die auffälligste?
3. Was passiert, wenn ich mich vertue – kann ich es zurücknehmen?
4. Weiß ich nach dem Klick, dass es geklappt hat und wie es weitergeht?
5. Steht etwas da, das ich nicht brauche oder nicht verstehe?
6. Heißt alles so wie auf den anderen Seiten?
