# Flugzeuge nur noch inaktiv

**Stand:** 2026-12-13 · mit Martin abgestimmt, lokal umgesetzt und geprüft.
Löst den Teil „Flugzeug löschen" aus `docs/loeschmodell-plan.md` ab.

## Entscheidung

- Flugzeuge werden **nicht mehr gelöscht**, nur noch **inaktiv** gesetzt. Seit dem Löschmodell blieb
  beim Löschen ohnehin alles erhalten. Der einzige Unterschied war, dass ein gelöschtes Flugzeug aus
  der Verwaltung verschwand und sich nicht zurückholen ließ.
- **Inaktiv setzen nur ohne zukünftige Buchungen.** Sonst würden sie aus den Ansichten verschwinden
  und sich nicht mehr bearbeiten lassen. Das war vorher eine Lücke, denn geprüft wurde nur beim
  Löschen.
- Alle bisher gelöschten Flugzeuge werden inaktiv. Das gilt auch für den Platzhalter Nr. 14
  „Unbekanntes Flugzeug (vor 2013 entfernt)".
- **D-EBZU** war doppelt angelegt (Nr. 19 und 20, identisch). Nr. 20 hat keine Buchung und keinen
  anderen Verweis und wird entfernt. Das ist die einzige physische Löschung.
- Für die Abrechnung wichtig: Flugzeuge verschwinden nie, Preise und Flüge können an ihnen hängen.

## Umsetzung

- **Flugzeugliste:** Filter „Anzeigen" mit Aktive (Standard), Inaktive und Alle, plus Anzahl.
- **Formular:** Der Knopf „Flugzeug löschen" entfällt, ebenso die Route `/web/flugzeug/loeschen`,
  `aircraftDelete()` und `Planes::DeletePlane()`. Wer aktiv → inaktiv setzt, während noch offene
  Buchungen bestehen, bekommt eine Fehlermeldung mit Liste wie früher beim Löschen.
- **Mandantenübersicht** zählt nur die aktive Flotte (ASW: 6 statt vorher 11, darin 5 inaktive).
- Alte Buchungen behalten ihren Status, auch das alte `flugzeug_geloescht`.

## Skripte

1. `sql/2026-12-flugzeug-inaktiv-1-pruefung.sql`: nur lesend. Zählt Flugzeuge, Buchungen je Flugzeug,
   offene Buchungen auf nicht aktiven Flugzeugen und eine Prüfsumme der Buchungen.
2. `sql/2026-12-flugzeug-inaktiv-2-daten.sql`: gelöschte Flugzeuge → inaktiv, Nr. 20 entfernen.
   Wiederholbar.

Reihenfolge: 1 → 2 → 1. Das Skript ist abwärtskompatibel, der alte Code zeigt die Flugzeuge einfach
als inaktiv an. Danach erfolgt der Code-Upload.

## Geprüft (lokal)

- Vorher 9 gelöscht und 6 inaktiv, nachher 0 gelöscht und 14 inaktiv, das Duplikat ist entfernt.
  Buchungsanzahl (42.746) und Prüfsumme sind unverändert. Ein zweiter Lauf ändert nichts.
- Abläufe:
  - Filter: 6 aktiv, 12 inaktiv, 18 alle.
  - Das Formular früher gelöschter Flugzeuge öffnet.
  - Die Lösch-Route liefert 404.
  - D-EASH mit 5 offenen Buchungen → inaktiv abgelehnt mit Liste.
  - Testflugzeug: inaktiv, Name ändern und reaktivieren funktionieren.
- **Vergleich alt/neu** (`141fd9f`): Unterschiede gibt es nur an den beabsichtigten Stellen
  (Flugzeugliste, Formular-Hinweis, Mandanten-Zählung). Schreibabläufe und Mail-Empfänger sind
  identisch.

## Produktion

✅ **Datenbank am 2026-12-13 umgestellt:**
- Backup 23:35: `flyres-prod-vor-flugzeug-inaktiv-2026-12-13_23-35.sql`, per Restore-Test geprüft
  (19 Tabellen, 42.748 Buchungen, 26 Fremdschlüssel).
- Vorher 9 gelöscht und 6 inaktiv, nachher 0 gelöscht und 14 inaktiv, das Duplikat ist entfernt.
  Die Prüfsumme der Buchungen ist unverändert.
- Code-Upload durch Martin, live seit 2026-12-14 (die Lösch-Route antwortet mit 404).

## Hinweis

D-EASX (Nr. 28) und der Platzhalter Nr. 14 verweisen auf den Platzhalter-Typ 9 „Unbekannt". Den
echten Typ von D-EASX kennen wir nicht. Solange das Flugzeug inaktiv bleibt, ist das egal. Vor einer
Reaktivierung muss im Formular ein Typ gewählt werden.

## Offen

- Flugzeugtypen und Lizenztypen haben weiter „Löschen". Ob dort dieselbe Logik gelten soll, wird
  später entschieden.
