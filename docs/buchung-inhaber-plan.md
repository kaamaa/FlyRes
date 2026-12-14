# Umsetzungsplan – Inhaber, Ersteller, Änderung und Storno von Reservierungen

**Stand:** 2026-12-13 · Vorbereitung für das Abrechnungssystem (`FlyRes_Implementierungsplan_2026-12-08.pdf`,
Abschnitte 04/05: Codebefunde und Storno-Metadaten)
**Status:** Phasen 1–5 umgesetzt und **am 2026-12-13 auf Produktion umgestellt**. Phase 6 folgt später.
**Vorbild:** Vorgehen wie beim Löschmodell (`docs/loeschmodell-plan.md`): SQL-Skripte, DB vor Code,
Übernahme vor und nach dem Deploy, Vergleich alt/neu.

---

## Ziel

Jede Reservierung beantwortet eindeutig und mit sprechenden Namen:

| Frage | Neues Feld | Anzeige |
|---|---|---|
| Wem gehört die Reservierung? (fliegt bzw. zahlt) | `owner_user_id` | „Reserviert für" |
| Wer hat sie angelegt? | `created_by_user_id` | „Angelegt von" |
| Wer hat zuletzt geändert? | `updated_by_user_id` | „Zuletzt geändert von" |
| Wer hat storniert, und wann? | `cancelled_by_user_id`, `cancelled_at` | „Storniert von … am …" |

Für die spätere Abrechnung zählt der **Inhaber**. Ersteller, Änderer und Storno dienen der
Nachvollziehbarkeit, etwa bei Stornogebühren oder Rückfragen.

---

## Leitentscheidungen (abgestimmt 2026-12-13)

- **Sprechende Namen**, englisch, klein, mit Unterstrich (Konvention aus dem Implementierungsplan).
  Das irreführende `createdByUserID`, das heute den *Inhaber* enthält, wird abgelöst.
- **Inhaber heißt `owner`**, nicht `pilot`, weil bei Wartungsbuchungen niemand fliegt.
- **Altdaten: nichts erfinden.**
  - `owner_user_id` ← `createdByUserID` (das war schon bisher die Bedeutung).
  - `created_by_user_id` bleibt bei Altbuchungen **leer**, die Anzeige lautet „unbekannt". Wer eine
    Altbuchung wirklich angelegt hat, weiß niemand mehr.
  - `updated_by_user_id` ← `changedByUserID` (gleiche Bedeutung, nur sauber benannt).
  - `cancelled_at` und `cancelled_by_user_id` bleiben bei Altstornos **leer**. `changedDate` ist kein
    Storno-Zeitpunkt, denn die frühere Massen-Umschreibung auf `user_geloescht` hat es überschrieben.
- **Storno und Änderung** werden im selben Schritt erledigt: eine Tabelle, eine Migration, dieselben
  Codestellen.
- **Übergangsweise** werden `createdByUserID` (= Inhaber) und `changedByUserID` weiter mitgepflegt.
  So bleibt der Rückweg auf den alten Code offen. Danach werden sie entfernt (Phase 6).

---

## Bestandsaufnahme (Code, 2026-12-13)

- **Ein Schreibweg:** Web-Formular (`reserve.html.twig`), Storno im Web (`booking.html.twig`) und PWA
  speichern alle über `src/Controller/Api/BookingController.php`:
  - `create()` setzt den Inhaber, und nur Admins dürfen für andere buchen.
  - `applyAndValidate()` regelt den Inhaberwechsel beim Bearbeiten (`createdForUserId`) und setzt
    `changedByUserID`.
  - `delete()` ruft `Bookings::DeleteBooking()` auf, das nur `status = 'storniert'` setzt.
- **59 Stellen in 7 Dateien** lesen das Feld, fast alle in der Bedeutung *Inhaber*:
  - `src/Entities/Bookings.php`: Berechtigung (Z. ~400), Fluglehrer-Konflikt (~463), Listenfilter
    (~650/656), FI-Plan (~774), Mail-Inhalte (~1009, 1112, 1140–1182), Mail-Empfänger (~1255/1257)
  - `src/Controller/ModernPreviewController.php`: Dashboard („meine Buchungen", ~100–117), Statistik
    (Top-Piloten, aktive Piloten, ~326–370), Buchungsformular (~1045), Flugzeug löschen (~1870)
  - `src/Controller/Api/BookingController.php`: Anlegen, Bearbeiten, JSON-Ausgabe `owner` (~275, 377)
  - `templates/modern/reserve.html.twig`: Auswahl „Reserviert für" (`name="createdbyuserid"`)
  - `src/Entity/FresBooking.php`: Mapping
  - **Prüfen:** `src/Resources/config/doctrine/metadata/orm/FresBooking.orm.xml` und `src/hints`,
    vermutlich Altlasten ohne Wirkung
- `fres_booking.changedDate` hat `ON UPDATE CURRENT_TIMESTAMP` und ändert sich bei jedem UPDATE. Für
  die Übernahme gilt deshalb `changedDate = changedDate`, wie beim Löschmodell für Notizen.
- `fres_booking.createdDate` und `itemstart` haben den Default `0000-00-00`. Das Schema-Skript muss
  wie beim Löschmodell `NO_ZERO_DATE` für die eigene Verbindung lockern.
- **API-Kompatibilität:** Die PWA und die FlutterFlow-App (Bearer-Token) lesen das JSON-Feld `owner`
  und senden `createdForUserId`. Diese Namen bleiben **unverändert**, neue Angaben kommen nur dazu.

---

## Phase 1 · Neue Felder (SQL, additiv)

**Skript:** `sql/2026-12-buchung-inhaber-1-schema.sql`, wiederholbar, ohne Stored Procedure

```sql
ALTER TABLE fres_booking
  ADD COLUMN owner_user_id        INT      NULL,
  ADD COLUMN created_by_user_id   INT      NULL,
  ADD COLUMN updated_by_user_id   INT      NULL,
  ADD COLUMN cancelled_at         DATETIME NULL,
  ADD COLUMN cancelled_by_user_id INT      NULL,
  ADD INDEX idx_client_owner_start (clientid, owner_user_id, itemstart);
```

- Zunächst überall `NULL` erlaubt. `owner_user_id NOT NULL` kommt erst in Phase 6, wenn sicher alle
  Schreibwege den Wert setzen.
- Der neue Index ersetzt später den alten Index auf `createdByUserID` (Dashboard, „meine Buchungen",
  Statistik).

## Phase 2 · Altdaten übernehmen (SQL, idempotent)

**Skripte:**
- `sql/2026-12-buchung-inhaber-2-pruefung.sql`: liest nur, zählt offene, übernommene und
  widersprüchliche Fälle.
- `sql/2026-12-buchung-inhaber-3-backfill.sql`

| Feld | Übernahme | Bedingung (wiederholbar) |
|---|---|---|
| `owner_user_id` | `= createdByUserID` | `WHERE owner_user_id IS NULL` |
| `updated_by_user_id` | `= changedByUserID` | `WHERE updated_by_user_id IS NULL AND changedByUserID IS NOT NULL` |
| `created_by_user_id` | **bleibt leer** | – |
| `cancelled_*` | **bleibt leer** | – |

- Jedes UPDATE mit `changedDate = changedDate`.
- In einer Transaktion. Auf Prod wird die Übernahme **vor und nach** dem Code-Deploy ausgeführt, damit
  auch Buchungen erfasst werden, die der alte Code in der Zwischenzeit angelegt oder geändert hat.

## Phase 3 · Schreiben umstellen (`Api/BookingController`, `Bookings`, `FresBooking`)

- **Entity `FresBooking`:** neue Felder mappen. Das alte Feld bekommt einen deutlichen Kommentar
  „Alt: enthält den Inhaber, nur noch mitgepflegt". Damit der Übergang nicht verwirrt, wird es im
  PHP-Code nicht mehr direkt gelesen (siehe Phase 4).
- **Anlegen:** `owner_user_id` = gewählter Inhaber, `created_by_user_id` = angemeldeter Nutzer.
  Mitgepflegt wird `createdByUserID = owner_user_id`.
- **Bearbeiten:** `updated_by_user_id` = angemeldeter Nutzer, mitgepflegt `changedByUserID`. Beim
  Inhaberwechsel wird `owner_user_id` neu gesetzt, `created_by_user_id` bleibt.
- **Stornieren:** `cancelled_at` = jetzt, `cancelled_by_user_id` = angemeldeter Nutzer, Status wie
  bisher `storniert`. Ein zweites Stornieren überschreibt nichts.
- Alle Zeitstempel in derselben Zeitzone wie die übrigen Buchungszeiten (siehe „Offen").

## Phase 4 · Lesen umstellen

Alle rund 59 Stellen lesen den Inhaber über `owner_user_id` bzw. `getOwnerUserId()`: Berechtigungen,
Filter, Statistik, Mail-Empfänger, Fluglehrer-Konflikt, Dashboard. Das reine Umbenennen ändert nichts
am Verhalten. Das wird wie beim Löschmodell per Vergleich alt/neu belegt.

## Phase 5 · Anzeige

- **Buchungsdetails** (`booking.html.twig`): „Reserviert für X · angelegt von Y am Z" (bei Altdaten
  „angelegt von: unbekannt"). Dazu „Zuletzt geändert von W am …" und bei Stornos „Storniert von V am …".
- ~~Historie~~ entfällt: Die Historie zeigt nur aktive Buchungen, stornierte erscheinen dort nicht.
- **API:** zusätzlich `createdBy`, `cancelledAt` und `cancelledBy`. „Geändert von" gab es bereits als
  `changedBy`. `owner` und `reservedFor` bleiben.
- **Mails:** vorerst **unverändert** (Empfehlung). „Angelegt von" kann später in die Mail-Vorlage.
- Design gemäß `docs/modern-design.md`.

### Umsetzung 2026-12-13 (Phasen 1–5)

- **SQL:** Schema, Prüfung und Übernahme lokal ausgeführt. Ergebnis: 42.746 Inhaber, 12.796
  „geändert von", 0 Konflikte. Der zweite Lauf hat 0 Zeilen geändert, `changedDate` aller Buchungen
  ist unverändert. Die Übernahme gleicht auch **abweichende** Werte an, damit der zweite Lauf auf Prod
  Änderungen des alten Codes zwischen den Läufen nachzieht.
- **`FresBooking`:** neue Felder. `setOwnerUserId()` und `setUpdatedByUserId()` pflegen die alten
  Spalten automatisch mit, und die alten Getter/Setter sind **entfernt**. So kann kein Code das
  irreführende Feld mehr lesen. `markCancelled()` überschreibt ein vorhandenes Storno nicht.
- **Schreiben:** `Api/BookingController` (Anlegen, Bearbeiten, Inhaberwechsel, Stornieren) und
  `Bookings::DeleteBooking()`.
- **Lesen:** alle Stellen in `Bookings` und `ModernPreviewController` (DQL `b.ownerUserId`, SQL
  `owner_user_id`). Im Buchungsformular heißt das Feld jetzt `owner_user_id`, an die API geht es
  weiter als `createdForUserId`.
- **Anzeige:** Fußzeile der Buchungsdetails sowie die API-Felder `createdBy`, `cancelledBy` und
  `cancelledAt`. Die Mails sind unverändert.
- **Zeitzone geklärt:** PHP läuft auf Prod in Europe/Berlin. Das zeigt der Zeitstempel des
  Server-Backups, 13:16:57 bei Abruf 13:17 Ortszeit. Nur lokal läuft PHP in UTC.
- `src/hints` und `FresBooking.orm.xml` sind Notizen aus der Anfangszeit ohne Wirkung, das Mapping
  läuft über Attribute.

**Vergleich alt/neu.** Grundlage ist das Prod-Backup von 15:17 mit Löschmodell, „alt" ist `4a5fecb`
(= Prod). Der Mailversand war aus.
- 69 Routen × 4 Rollen. Unterschiede gibt es nur bei:
  - Buchungsdetails (neue Fußzeile)
  - API-Details (neue Felder hinten angehängt)
  - Buchungsformular (Feldname)
  - Umgebung: System-Logdatei sowie Stacktrace-Pfade auf den 403-Seiten
- **Schreibtests** mit identischen Abläufen (Pilot bucht selbst, Admin bucht für andere,
  Inhaberwechsel, Storno durch Pilot und Admin, doppeltes Storno, App-Token):
  - Antwortcodes und IDs identisch
  - alte Spalten identisch
  - **Mail-Empfänger identisch**, ausgelesen aus dem Profiler
  - Neue Felder wie erwartet: Inhaber, angelegt von, geändert von, storniert von. Ein zweites Storno
    behält den ersten Zeitpunkt.
- **Altverhalten behoben (auf Martins Wunsch, 2026-12-13):** Stornierte Buchungen zeigten in der
  Detailansicht weiter „Bearbeiten" und „Stornieren", und ein erneutes Stornieren verschickte die
  Storno-Mail noch einmal. Jetzt prüft `Bookings::IsBookingActive()` zentral, mit derselben Statusliste
  wie `ACTIVE_STATUS_*`:
  - **Detailansicht:** keine Buttons, stattdessen ein Hinweis („storniert am … von …" bzw. „nicht mehr
    aktiv, weil Nutzer/Flugzeug damals gelöscht").
  - **API** `PATCH`/`DELETE`: HTTP 409 `not_active` mit passender Meldung, es geht keine Mail raus.
  - **Bearbeiten-Seite:** leitet zur Detailansicht weiter.
  - **PWA:** `canEdit=false`.
  - Aktive Buchungen verhalten sich unverändert. Getestet mit storniert, `user_geloescht`, aktiv und
    frisch storniert, dazu die PWA-Ansicht.

## Phase 6 · Aufräumen (später, nach stabiler Laufzeit)

- `createdByUserID` und `changedByUserID` nicht mehr mitpflegen und per SQL entfernen. Den alten
  Index auf `createdByUserID` entfernen.
- `owner_user_id` auf `NOT NULL` setzen.
- Eigener, kleiner Deploy mit Backup.

---

## Tests

Vergleich alt/neu mit derselben Backup-Kopie, wie am 2026-12-13, mit **Mailversand aus**
(`MAILER_DSN=null://null`):
- Alle Seiten und APIs in den Rollen Pilot, Fluglehrer, Admin und Global-Admin: Inhalt identisch,
  außer den neuen Anzeigen.
- **Pilot bucht selbst:** Inhaber und Ersteller sind der Pilot.
- **Admin bucht für Pilot:** Inhaber ist der Pilot, Ersteller der Admin. Die Berechtigungen des
  Piloten bleiben wie bisher.
- **Inhaberwechsel beim Bearbeiten:** Der Inhaber ist neu, der Ersteller bleibt, „geändert von" ist
  gesetzt.
- **Storno** durch Inhaber, Fluglehrer und Admin: `cancelled_*` ist gesetzt, ein zweites Stornieren
  ändert nichts.
- **PWA und Bearer-Token-API:** Anlegen, Ändern und Stornieren funktionieren, `owner` ist unverändert.
- **Mail-Empfänger** sind unverändert. Das wird per Mail-Protokoll im Null-Transport geprüft.
- Dashboard-Statistik (Top-Piloten, aktive Piloten): Zahlen identisch.
- Die Übernahme ändert beim zweiten Lauf 0 Zeilen, und `changedDate` bleibt unverändert.

---

## Produktiv-Umstellung (Ablauf)

1. Backup der Prod-DB und Restore-Test.
2. Schema-Skript (additiv, der alte Code läuft weiter).
3. Prüf-Skript, Zahlen notieren.
4. Übernahme.
5. Code-Upload (Martin), `var/cache/prod` leeren, PHP-FPM neu starten.
6. Übernahme noch einmal ausführen, dann Prüf-Skript. Danach eine Testbuchung mit echtem Login.

✅ **Auf Produktion umgestellt am 2026-12-13** (vorher lief `4a5fecb`):
- Backup um 17:48: `flyres-prod-vor-buchung-inhaber-2026-12-13_17-48.sql`, per Restore-Test geprüft.
- Schema und Übernahme: 42.746 Inhaber, 12.796 „geändert von", 0 Konflikte. Die
  `changedDate`-Prüfsumme über alle Buchungen ist vorher und nachher identisch.
- Code-Upload (6 Dateien) und `var/cache/prod` durch Martin. Die zweite Übernahme hat 0 Zeilen
  geändert.
- Danach kam die Vereinheitlichung „Reserviert für" (`fc4eef9`) mit Web, ICS und PWA. Der PWA-Build ist
  live und byte-identisch mit dem lokalen Build.
- **OPcache-Reset ist auf Prod nicht nötig.** Martin macht ihn nie, und Änderungen greifen trotzdem.
  Nötig ist nur das Leeren von `var/cache/prod`.

**Nachkontrolle 2026-12-14** (lesend auf Produktion): 6 neue Buchungen seit der Umstellung, alle mit
„angelegt von". 4 davon hat ein Admin für andere angelegt. Die 4 Änderungen haben „geändert von",
die 1 Stornierung hat „storniert von/am", und die alten Felder sind synchron.

**Rückfall:** Das Schema ist additiv, und die alten Felder werden weiter gepflegt. Die Dateien des
Vorgängerstands hochladen und den Cache leeren reicht.

---

## Offen / zu klären bei der Umsetzung

- ✅ **Zeitzone geklärt am 2026-12-14** (siehe `docs/zeitzonen.md`): alles Ortszeit Europe/Berlin, `cancelled_at` passt.
  Ursprüngliche Notiz: Lokal schreibt PHP UTC, MySQL liefert Ortszeit. Der Prod-Server meldet
  „Mitteleuropäische Zeit". Vor Phase 3 prüfen, in welcher Zone `itemstart` und `createdDate` auf Prod
  tatsächlich stehen, und `cancelled_at` genauso speichern.
- **`src/hints` und `FresBooking.orm.xml`:** prüfen, ob sie noch etwas bewirken, sonst ignorieren.

## Nicht im Umfang

- Neues Statusmodell mit Enum und „nicht geflogen" (eigener Schritt, Punkt 3 der Vorbereitungsliste).
- Stornogründe als Auswahlliste, `cancellation_reason_id` laut Implementierungsplan. Kann später
  ergänzt werden, das Feld für den Zeitpunkt ist dann schon da.
- Zusammenführen doppelter Nutzerkonten.
- Pinnwand (`fres_note`) hat ebenfalls `createdByUserID`, bleibt aber unverändert.
