# Zeitzonen in FlyRes

Geprüft am 2026-12-14, rein lesend auf Produktion und auf der lokalen Kopie.

## Ergebnis

**Alle Zeiten stehen als deutsche Ortszeit (Europe/Berlin, mit Sommerzeit) in der Datenbank.**
Das ist durchgängig und stimmig.

| Ebene | Einstellung |
|---|---|
| PHP | `Europe/Berlin`, fest in `src/Kernel.php` gesetzt (seit `59b8068`) |
| MySQL Produktion | 8.0.36 auf **Windows**, `time_zone = SYSTEM` = „Mitteleuropäische Zeit" |
| MySQL lokal | 8.4, `time_zone = SYSTEM` = CET |

**Beleg:** Beim Storno schreibt PHP `cancelled_at` (DATETIME). Gleichzeitig setzt MySQL selbst
`changedDate` (TIMESTAMP, `ON UPDATE CURRENT_TIMESTAMP`). Beide Werte sind auf Produktion
sekundengenau gleich (Buchung 47940: 14:04:29 = 14:04:29). Bei neuen Buchungen gilt dasselbe für
`createdDate` und `changedDate`. Die Startzeiten liegen fast alle zwischen 9 und 18 Uhr, also in
Ortszeit. Keine Buchung fällt in die Stunde der Sommerzeit-Umstellung.

Damit ist der offene Punkt „Zeitzone" aus `docs/buchung-inhaber-plan.md` geklärt: `cancelled_at`
wird richtig in Ortszeit gespeichert.

## Spaltentypen

- **TIMESTAMP** (MySQL rechnet beim Speichern und Lesen über die Server-Zeitzone um):
  `fres_booking.itemstart/itemstop/createdDate/changedDate`,
  `fres_fi_availability.itemstart/itemstop`, `fres_note.createdDate/changedDate/validuntil`
- **DATETIME** (wird gespeichert wie geschrieben): `cancelled_at`, alle `deleted_at`,
  `fres_api_tokens.*`
- **DATE**: `fres_userlicences.validuntil`

## Restrisiken

1. **Abhängigkeit vom Windows-Server.** TIMESTAMP-Werte hängen an der Zeitzone des
   Datenbankservers. Stellt der Hoster den Server um (z. B. auf UTC) oder zieht die Datenbank auf
   einen anderen Server um, verschieben sich **alle** Buchungszeiten beim Lesen um 1–2 Stunden,
   ohne Fehlermeldung. Die Zeitzone pro Verbindung festzunageln (`SET time_zone='Europe/Berlin'`)
   geht nicht: Der Windows-MySQL hat keine Zeitzonen-Tabellen (`CONVERT_TZ(..., 'Europe/Berlin')`
   liefert NULL), und feste Offsets wie `+01:00` kennen keine Sommerzeit.
   → **Abhilfe:** TIMESTAMP-Spalten auf DATETIME umstellen (SQL-Skript). MySQL wandelt dabei mit
   der aktuellen Zone um, die Werte bleiben also die heute angezeigten Ortszeiten. Danach ist die
   Server-Zeitzone egal. `ON UPDATE CURRENT_TIMESTAMP` geht auch mit DATETIME. Das Mapping ist schon
   `datetime`, am Code ändert sich nichts. Nebeneffekt: Die Grenze von TIMESTAMP im Jahr 2038 fällt
   weg.
2. **`Sunrise_SunsetController::webView`** stellt mit `date_default_timezone_set('UTC')` die
   PHP-Zone für den Rest der Anfrage um. Das öffentliche Werkzeug schreibt nichts in die Datenbank,
   darum ist das heute harmlos. Neue Funktionen dürfen dieses Muster aber nicht übernehmen: lieber
   mit `DateTimeZone`-Objekten rechnen.

## Regel für neue Tabellen (Flugbuch, Abrechnung)

- Zeitpunkte als **DATETIME in Ortszeit Europe/Berlin**, wie der Bestand. Kein TIMESTAMP.
- Reine Kalendertage (Leistungsdatum, Rechnungsdatum, Fälligkeit) als **DATE**.
- Dauern (Flugzeit, Blockzeit) als ganze **Minuten (INT)**, nicht aus Uhrzeiten zusammengesetzt.
  Dann gibt es auch in der Nacht der Zeitumstellung keine Rechenfehler.
- Ob das Flugbuch Zeiten in UTC (luftfahrtüblich) oder in Ortszeit erfasst, wird beim
  Flugbuch-Projekt entschieden. Gespeichert wird in jedem Fall einheitlich.

## Umstellung auf DATETIME

✅ **Auf Produktion umgestellt am 2026-12-14, 22:21** (Skripte `sql/2026-12-datetime-1-pruefung.sql`
und `sql/2026-12-datetime-2-schema.sql`):

- Backup: `~/Downloads/flyres-prod-vor-datetime-2026-12-14_22-20.sql` (35 MB), per Restore-Test geprüft
  (42.752 Buchungen).
- Dauer der Umstellung: 2,3 Sekunden.
- Prüfsummen über alle Zeitwerte vorher und nachher **identisch**: 42.752 Buchungen,
  3.090 Schulungszeiten, 20 Pinnwand-Einträge. Keine angezeigte Uhrzeit hat sich verschoben.
- `doctrine:schema:validate` meldet danach weiter OK. Seiten und API laden normal.
- Am Code war nichts zu ändern, es gab keinen Upload. Nur ein Kommentar in
  `ModernSystemController` (Backup) wurde ergänzt; er fährt beim nächsten Upload mit.
- Restrisiko 1 ist damit erledigt: Keine Spalte hängt mehr an der Zeitzone des Datenbankservers.
