# Flugzeug- und Lizenztypen nur noch inaktiv

**Stand:** 2026-12-14 · mit Martin abgestimmt, lokal umgesetzt und geprüft.
Ergänzt `docs/flugzeug-inaktiv-plan.md`: Einheitlich gilt „inaktiv statt löschen".

## Entscheidung

- **Flugzeugtypen** und **Lizenztypen** werden nicht mehr gelöscht, nur noch **inaktiv** gesetzt.
  Inaktive Typen lassen sich reaktivieren.
- Technisch ist „inaktiv" bei Typen das vorhandene Kennzeichen `is_deleted`. Alle Auswahllisten
  filtern es schon, deshalb ist das risikoärmer als ein neuer Status. Die bisher gelöschten Typen
  (Flugzeugtyp 5 und 9, Lizenztyp 5 und 12) erscheinen dadurch als inaktiv.
- **Nutzer** bleiben wie sie sind: „gelöscht" ist dort wiederherstellbar, im Ergebnis also dasselbe.
- **D-EASX** (Nr. 28) bekommt den Typ von D-ESGP (Nr. 12, Bristell B23), weil es die gleiche
  Maschine ist (Martin). Vorher hing es am Platzhalter-Typ 9 „Unbekannt".

## Regeln

| | Inaktiv setzen nur, wenn … | Wirkung |
|---|---|---|
| Flugzeugtyp | kein **aktives Flugzeug** den Typ hat | nicht mehr wählbar für Flugzeuge; vorhandene behalten ihn |
| Lizenztyp | kein **aktiver Flugzeugtyp** ihn verlangt, über alle Mandanten, weil Lizenztypen global sind | nicht mehr neu eintragbar; vorhandene Lizenzen bleiben gültig und sichtbar |
| Flugzeug | (neu) aktiv nur mit **aktivem Typ** | verhindert aktive Flugzeuge mit inaktivem Typ |

Bei Verstoß erscheint eine Fehlermeldung mit der Liste der betroffenen Flugzeuge bzw. Flugzeugtypen.

## Umsetzung

- Listen der Flugzeugtypen und Lizenztypen: Filter „Anzeigen" mit Aktive, Inaktive und Alle sowie
  der Anzahl. Inaktive Einträge sind markiert.
- Formulare: Feld „Aktiv" statt Löschen-Knopf. Die Routen `/web/flugzeugtyp/loeschen` und
  `/web/lizenztyp/loeschen` sind entfallen, ebenso `Licenses::DeleteAircraftType()` und
  `Licensetype::SetLicensetypeToInactive()`.
- Flugzeug-Formular: Ein inaktiver Typ eines bestehenden Flugzeugs wird weiter angezeigt, mit dem
  Zusatz „(inaktiv)".
- Auswahl von Lizenztypen (Typ-Anforderungen, Lizenz-Formular): Zusatz „(inaktiv)" statt
  „(gelöscht)".
- Das Aufräum-Werkzeug für Lizenztypen in der Diagnose hat schon deaktiviert statt gelöscht. Nur der
  Text wurde angepasst.

## Skripte

1. `sql/2026-12-typen-inaktiv-1-pruefung.sql`: nur lesend. Zählt aktive und inaktive Typen und zeigt
   D-EASX/D-ESGP. Zwei Abfragen müssen leer sein: aktive Flugzeuge mit inaktivem Typ und aktive Typen
   mit inaktiver Lizenz-Anforderung.
2. `sql/2026-12-typen-inaktiv-2-daten.sql`: D-EASX → Typ 12 und Duplikat D-ESGP Nr. 31 entfernen
   (keine Buchung, abgestimmt mit Martin). Wiederholbar.

## Geprüft (lokal)

- Skript: D-EASX 9 → 12, sonst keine Änderung, beide Prüfabfragen leer.
- Abläufe:
  - Lizenztyp SPL, von 5 aktiven Typen verlangt → inaktiv abgelehnt mit Liste.
  - Ungenutzter Lizenztyp → inaktiv und wieder aktiv.
  - Typ C42 mit 2 aktiven Flugzeugen → abgelehnt.
  - Typ WT9, nur inaktive Flugzeuge → inaktiv. Das Formular von D-MTNR zeigt den Typ mit
    „(inaktiv)", und das Aktivieren von D-MTNR wird abgelehnt.
  - Die Lösch-Routen liefern 404.
  - Der Ausgangszustand ist wiederhergestellt.
- **Vergleich alt/neu** (`67b0608`, Prod-Backup 13.12. 23:35): Unterschiede gibt es nur an den
  beabsichtigten Stellen (Filter, Status-Feld, Karten ohne Löschen-Knopf). Schreibabläufe und
  Mail-Empfänger sind identisch.

## Produktion

✅ **Am 2026-12-14 umgestellt:**
- Code-Upload durch Martin (Flugzeuge inaktiv und Typen inaktiv). Die alten Lösch-Routen antworten
  auf Produktion mit 404.
- Backup 20:03: `flyres-prod-vor-typen-inaktiv-2026-12-14_20-03.sql`, per Restore-Test geprüft
  (19 Tabellen, 42.752 Buchungen, 26 Fremdschlüssel).
- D-EASX hat jetzt Typ 12. Das Duplikat D-ESGP Nr. 31 (0 Buchungen) ist entfernt. Anzahl und
  Prüfsumme der Buchungen sind unverändert.
- Danach muss `var/cache/prod` geleert werden, weil der Second-Level-Cache die Flugzeuge noch im
  alten Zustand hält.

## Offen
- Typ 12 heißt „B23 912 iS". Martin kann ihn bei Bedarf in „Bristell B23" umbenennen.
