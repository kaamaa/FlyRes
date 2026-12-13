# Umsetzungsplan – Neues Löschmodell

**Stand:** 2026-12-13 · Grundlage: `FlyRes_Implementierungsplan_2026-12-08.pdf`, Abschnitt 05/06 (Status- und Löschmodell)
**Status:** abgestimmt, **noch nicht umgesetzt** – Start erst nach Freigabe.
**Umgebung:** Entwicklung lokal (ServBay, MySQL 8.4) auf Kopie des Server-Backups vom 2026-12-13.
Produktion läuft auf **MySQL 8.0** → alle SQL-Skripte müssen 8.0-kompatibel sein.

---

## Leitentscheidungen

- **Nichts mehr überschreiben.** Löschen eines Benutzers oder Flugzeugs ändert **keine** Buchungen,
  **keine** Lizenzen und **nicht** den Login-Namen.
- **Historisches bleibt historisch.** Bestehende Werte `user_geloescht`, `flugzeug_geloescht` und
  umbenannte Logins `geloescht_<Datum>_<Name>` bleiben unverändert stehen. Es wird nichts rekonstruiert
  oder erfunden.
- **Löschen = eigenes Feld**, getrennt vom fachlichen Status: `is_deleted`, `deleted_at`, `deleted_by`.
- **Gelöschte Benutzer sind wiederherstellbar** – auch die alten (rückwirkende Umstellung).
- **Zukünftige Buchungen eines gelöschten Benutzers bleiben stehen**, ohne Hinweis im Kalender.
- **Flugzeug löschen nur, wenn keine zukünftigen Buchungen bestehen.**
  *Abgelöst am 2026-12-13: Flugzeuge werden nur noch inaktiv gesetzt, siehe `docs/flugzeug-inaktiv-plan.md`.*
  **Inaktiv (außer Betrieb)** darf Buchungen behalten – Regel gilt nur fürs Löschen.
- **Buchungen bekommen kein Löschfeld.** Sie werden nur storniert (`status = 'storniert'`).
- **Gelöschte/gesperrte Benutzer fliegen auch aus einer laufenden Sitzung.**

---

## Bestandsaufnahme (Server-Backup 2026-12-13)

| Befund | Wert |
|---|---|
| Engines | alle 19 Tabellen InnoDB, **keine** Fremdschlüssel |
| Buchungen `user_geloescht` / `flugzeug_geloescht` | 14.757 / 6.712 – alle in der Vergangenheit, Originalstatus verloren |
| Buchungen `user_geloescht` bei **aktivem** Benutzer | 224 (vermutlich reaktivierte Nutzer) – bleiben historisch |
| Gelöschte Konten | 592 (476 + 116 zusätzlich gesperrt) |
| davon umbenannt `geloescht_TT.MM.JJJJ_HH:MM_<Name>` | 413 – Muster bei allen gültig, nie gekürzt (max. 51 Zeichen) |
| davon **nicht** umbenannt (Altlöschungen) | 179 – Login unverändert, Löschdatum unbekannt |
| Original-Login heute wieder aktiv vergeben | 6 |
| Original-Login mehrfach gelöscht | 1 |
| Eindeutigkeit Login | Unique-Index `(clientid, username)` |
| Lizenzen `geloescht` | 1.595 von 3.250 (nicht unterscheidbar: einzeln gelöscht vs. mit Benutzer) |
| Flugzeuge | `0` = 8, `inactive` = 6, `geloescht` = 8 |
| Flugzeug-Löschfunktion | **existiert im aktuellen Code nicht** (nur aktiv/inaktiv) → neu bauen |

---

## Offene Entscheidungen (vor Start klären)

1. **Login-Name gelöschter Benutzer bleibt reserviert?**
   Ohne Umbenennung greift der Unique-Index: ein neuer Benutzer kann den Namen eines gelöschten nicht
   bekommen. *Empfehlung:* ja, reserviert lassen; beim Anlegen freundlicher Hinweis
   „Dieser Name gehört einem gelöschten Konto – möchtest du es wiederherstellen?".
2. **Alte umbenannte Logins zurückbenennen?**
   *Empfehlung:* **nein** bei der Migration (6 Konflikte, 1 Dublette). Der Original-Login wird erst
   **beim Wiederherstellen** aus dem Muster gelesen; bei Konflikt muss der Admin einen Namen wählen.
3. **`status = 'geloescht'` bei neuen Löschungen weiter mitschreiben?**
   *Empfehlung:* ja, **übergangsweise** (nur am Datensatz selbst, nicht an Buchungen/Lizenzen) –
   dann kann der alte Code jederzeit zurückgespielt werden. Wahrheit ist `is_deleted`.
   Entfernen in einem späteren Schritt.

---

## Phase 1 · Sitzungsprüfung (unabhängig, zuerst)

**Ziel:** Gelöschte **und** gesperrte Benutzer werden bei der nächsten Anfrage abgemeldet.

Heute endet eine laufende Sitzung nur, weil der Login umbenannt wird (Symfony erkennt den geänderten
Identifier). `UserRepository::find()` prüft den Status nicht; bei Sperre bleibt die Sitzung bestehen.

| Datei | Änderung |
|---|---|
| `src/Security/FresUserProvider.php` (neu) | Eigener User-Provider statt Doctrine-`entity`-Provider: `refreshUser()` wirft bei gelöschtem/gesperrtem Nutzer → Symfony meldet ab. (Nicht `EquatableInterface`, weil das Symfonys Prüfung von Passwort/Rollen/Identifier ersetzen würde.) |
| `config/packages/security.yaml` | `app_user_provider` → `id: App\Security\FresUserProvider`. |

✅ **Umgesetzt 2026-12-13**, lokal getestet (inkl. Gegentest mit alter Konfiguration).

Login-Formular, Remember-Me (`UserRepository::loadUserByIdentifier`), Token-Ausgabe
(`TokenController`) und Bearer-Anfragen (`BearerTokenAuthenticator`) prüfen bereits – dort nur auf
`Users::isDeleted()` umstellen (Phase 4).

**Prod:** reiner Code-Deploy, keine DB-Änderung.

---

## Phase 2 · Neue Felder (SQL, additiv)

**Skript:** `sql/2026-12-loeschmodell-1-schema.sql`

Tabellen: `fres_accounts`, `fres_aircraft`, `fres_aircrafttype`, `fres_userlicences`,
`fres_licencetype`, `fres_note`.

```sql
ALTER TABLE fres_accounts
  ADD COLUMN is_deleted  TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN deleted_at  DATETIME   NULL,
  ADD COLUMN deleted_by  INT        NULL,
  ADD INDEX  idx_clientid_is_deleted (clientid, is_deleted);
-- analog für die übrigen fünf Tabellen
```

- Rein **additiv** – der bisherige Code läuft mit den neuen Spalten unverändert weiter.
- MySQL 8.0 kennt kein `ADD COLUMN IF NOT EXISTS` → Skript läuft **genau einmal**; vorher
  Prüf-Query im Skriptkopf (`information_schema.COLUMNS`), die zeigt, ob es schon gelaufen ist.
- `fres_fi_availability` bleibt bei `status = 'geloescht'` (keine Stammdaten, außerhalb des Umfangs).
- Wiederholbar über `information_schema` + `PREPARE`, **ohne** Stored Procedure. Das Skript braucht
  dadurch kein `CREATE ROUTINE`-Recht.
- **Altlast `0000-00-00`:** `fres_userlicences.validuntil` hat diesen Default. Der strikte Modus von
  MySQL 8 lehnt sonst jedes `ALTER` ab. Das Skript schaltet deshalb `NO_ZERO_DATE` und
  `NO_ZERO_IN_DATE` **nur für die eigene Verbindung** ab.

✅ **Umgesetzt 2026-12-13**, lokal zweimal ausgeführt (zweiter Lauf: alles übersprungen). Alter Code
läuft unverändert (Login, Sitzung, Benutzer anlegen getestet).

---

## Phase 3 · Altdaten übernehmen (SQL, idempotent)

**Skripte:**
- `sql/2026-12-loeschmodell-2-pruefung.sql` – nur `SELECT`s: erwartete Anzahlen je Tabelle/Fall
  (Dry-Run; Ergebnis vor und nach Phase 3 vergleichen).
- `sql/2026-12-loeschmodell-3-backfill.sql` – die Übernahme.

Regeln:

| Tabelle / Fall | Übernahme |
|---|---|
| Accounts, umbenannt (413) | `is_deleted = 1`, `deleted_at = STR_TO_DATE(<Datum aus Login>, '%d.%m.%Y_%H:%i')` |
| Accounts, nicht umbenannt (179) | `is_deleted = 1`, `deleted_at = NULL` |
| Flugzeuge, Flugzeugtypen, Lizenzen, Lizenztypen, Notizen mit `status = 'geloescht'` | `is_deleted = 1`, `deleted_at = NULL` |
| `deleted_by` | immer `NULL` (unbekannt – nichts erfinden) |
| Buchungen | **keine Änderung** |
| `status`-Spalten | **keine Änderung** (bleiben als Historie) |

- Jedes `UPDATE` mit `WHERE is_deleted = 0 AND status = 'geloescht'` → **beliebig oft
  wiederholbar**, ändert beim zweiten Lauf nichts.
- Die Daten werden zweimal übernommen: vor dem Code-Deploy und **noch einmal danach**. So kommen auch
  Löschungen dazu, die der alte Code in der Zwischenzeit gemacht hat.
- `fres_note.changedDate` hat `ON UPDATE CURRENT_TIMESTAMP`. Der Backfill setzt die Spalte deshalb auf
  ihren eigenen Wert, sonst würde das Änderungsdatum der Notizen verfälscht.
- Alles läuft in **einer Transaktion**.

✅ **Umgesetzt 2026-12-13**, lokal ausgeführt:

| Tabelle | übernommen |
|---|---|
| fres_accounts | 592 (413 mit `deleted_at` aus dem Login, 179 ohne) |
| fres_aircraft | 8 |
| fres_aircrafttype | 0 |
| fres_userlicences | 1.595 |
| fres_licencetype | 2 |
| fres_note | 9 |

Zweiter Lauf: 0 Zeilen. Buchungsstatus und `changedDate` der Notizen sind vorher/nachher identisch.
`deleted_at` liegt zwischen 2021-05-09 und 2026-11-09.

---

## Phase 4 · Löschen ohne Überschreiben

| Datei | Änderung |
|---|---|
| `src/Entity/*` (6 Entities) | Felder `isDeleted`, `deletedAt`, `deletedBy` mappen. |
| `src/Entities/Users.php` `DeleteUser()` | Nur noch Flags setzen (+ `status = 'geloescht'` übergangsweise). **Entfernt:** `DeleteAllBookingsForAUser`, `DeleteAllLicencesForAUser`, Umbenennung. API-Tokens weiter löschen. |
| `src/Entities/Users.php` `isDeleted()` | Prüft `is_deleted`. |
| `src/Entities/Bookings.php` `DeleteAllBookingsForAUser()` | Entfernen (keine Aufrufer mehr). |
| `src/Entities/Licenses.php` `DeleteAllLicencesForAUser()` | Entfernen. `DeleteLicence()`, `DeleteAircraftType()` → Flags. |
| `src/Entities/Licensetype.php`, `src/Entities/Notes.php` | Löschen → Flags. |
| **neu:** Flugzeug löschen (`ModernPreviewController` + `Planes.php`) | Nur wenn **keine zukünftigen aktiven Buchungen**; sonst Hinweis mit Liste der offenen Buchungen. Inaktiv-Schalter bleibt ohne Prüfung. |
| Benutzer anlegen (`ModernPreviewController.php:~2132`) | Bei Namenskonflikt mit gelöschtem Konto passenden Hinweis zeigen (s. Entscheidung 1). |

Alles pro Vorgang in **einer Transaktion**.

✅ **Umgesetzt 2026-12-13.** Abweichungen und Ergänzungen:
- Felder als gemeinsames Trait `src/Entity/SoftDeletableTrait.php` (`markDeleted()`, `restoreDeleted()`).
- Pro Vorgang wird nur noch **ein** Datensatz geändert. Damit reicht der normale `flush()`, eine
  zusätzliche Transaktion ist nicht nötig.
- **Lizenzen gelöschter Nutzer** bleiben aktiv stehen. Damit sie nicht in Admin-Listen und
  Kennzahlen auftauchen, gibt es den Filter `Licenses::ACCOUNT_NOT_DELETED_DQL`. Er greift im
  Dashboard (ablaufende Lizenzen, Kennzahl), in der Lizenzliste und in der Lizenztypen-Nutzung. Dort
  zählen solche Lizenzen als „früher". Auf den Altdaten ändert sich nichts: 0 aktive Lizenzen bei
  gelöschten Nutzern.
- Einen automatischen Versand von Lizenz-Ablaufmails gibt es nicht. Lizenz-Mails gehen nur beim
  Bearbeiten raus.
- `Users::isDeleted()` prüft jetzt `is_deleted`. **Folge für Prod:** Der Backfill muss vor dem
  Code-Deploy gelaufen sein.

Getestet über die echten Formulare mit temporären lokalen Daten:
- Nutzer löschen → Buchung, Lizenz und Login bleiben unverändert, `deleted_by` ist gesetzt,
  Anmeldung gesperrt.
- Login-Konflikt → freundlicher Hinweis.
- Flugzeug mit offener Buchung → abgelehnt mit Liste. Nach Storno → gelöscht, Buchung unverändert.
- Notiz löschen setzt die Felder.

---

## Phase 5 · Wiederherstellen (Benutzer)

- Neue Aktion im modernen Web (Benutzerliste: Filter „gelöschte anzeigen", Button „Wiederherstellen").
- Setzt `is_deleted = 0`, `deleted_at/by = NULL`, `status = '0'`.
- **Alte Konten:** Login aus dem Muster `geloescht_…_<Name>` zurückholen; bei Konflikt Admin um neuen
  Namen bitten.
- **Hinweis an den Admin:** Lizenzen alter Konten von Hand prüfen (wurden früher mitgelöscht).
  Alte Buchungen bleiben `user_geloescht`.
- Passwort bleibt; Sperre (`islocked`) bleibt unverändert.
- Design gemäß `docs/modern-design.md`.

✅ **Umgesetzt 2026-12-13.**
- **Ansicht „Gelöschte":** Option im Filter der Benutzerliste, als Server-Ansicht
  `/web/nutzer?anzeige=geloescht`. Zuletzt gelöschte stehen oben, Konten mit unbekanntem Datum am Ende.
- **Aktion:** `modern_user_restore` (`POST /web/nutzer/wiederherstellen`). Bei einem Login-Konflikt
  erscheint `user_restore.html.twig` mit einem Feld für einen neuen Namen.
- **Danach:** Weiterleitung ins Benutzer-Formular mit Hinweis. Bei alten Konten kommt der Lizenz-Hinweis
  dazu, bei gesperrten Konten der Hinweis „weiterhin gesperrt".
- **Helfer** in `Users`: `GetOriginalUsername()`, `HasOldDeletedLogin()`, `GetAllDeletedUsers()`,
  `RestoreUser()`. Das Audit-Log schreibt `user.restore`.
- **Getestet** mit temporären lokalen Konten:
  - neu gelöscht → wiederhergestellt, Anmeldung möglich
  - alt umbenannt → Original-Login zurück, Lizenz-Hinweis
  - Konflikt → Rückfrage, dann mit neuem Namen
  - aktives Konto „wiederherstellen" → 404

---

## Phase 6 · Filter zentralisieren

Status- und Löschfilter stehen heute als Text in etwa 19 Dateien. Sie kommen an eine zentrale Stelle:
Konstanten bzw. Methoden je Entity, z. B. `Users::NOT_DELETED_DQL` und `Planes::ACTIVE_DQL`.

| Datei | Treffer (ca.) |
|---|---|
| `src/Controller/ModernPreviewController.php` | 33 |
| `src/Controller/ModernSystemController.php` | 15 |
| `src/Entities/Users.php` | 14 |
| `src/Entities/Planes.php` | 11 |
| `src/Entities/Licenses.php` | 10 |
| `src/Service/LicenceTypeUsageProvider.php` | 8 |
| `src/Entities/Bookings.php` | 6 |
| `src/Entities/Notes.php` | 4 |
| `src/Controller/Api/FleetController.php` | 3 |
| `src/Controller/Api/AvailabilityController.php` | 2 |
| `src/Repository/FresApiTokenRepository.php`, `src/Entities/Licensetype.php` | je 2 |
| `src/Security/BearerTokenAuthenticator.php` | 1 |
| Templates (`emails/bookingmail`, `emails/licencemail`, `modern/system`, `modern/licencetype_usage`, `modern/help`) | je 1–2 |

**Wichtig:** Der Buchungsfilter (`Bookings::ACTIVE_STATUS_*`) bleibt **fachlich gleich**. Alte
`user_geloescht`/`flugzeug_geloescht` werden weiter ausgeblendet, neue Buchungen gelöschter Benutzer
bleiben aktiv. `FleetController` und `AvailabilityController` nutzen dann die zentrale Konstante.

Vor dem Umstellen prüfen: Gehen Buchungs- oder Lizenzmails noch an gelöschte Benutzer?

✅ **Umgesetzt 2026-12-13.**
- **Zentrale Filter** in `src/Entities/SoftDelete.php`: `notDeleted('b')` erzeugt `b.isDeleted = false`
  (DQL), `notDeletedSql('a')` erzeugt `a.is_deleted = 0` (SQL). Alle Lösch-Filter der sechs Tabellen
  laufen darüber, in `Users`, `Planes`, `Notes`, `Licenses`, `ModernPreviewController`,
  `ModernSystemController` und `LicenceTypeUsageProvider`. Prüfungen auf Objektebene nutzen
  `->isDeleted()`.
- Die **Buchungsfilter** in `FleetController`, `AvailabilityController` und der Mandantenübersicht
  nutzen jetzt `Bookings::ACTIVE_STATUS_DQL`.
- Die **Lizenztyp-Löschung** in der System-Diagnose setzt `is_deleted`, `deleted_at` und `deleted_by`.
- Die **Karteileichen-Bereinigung** ist ausgebaut, auf Wunsch von Martin. Sie hätte die bewusst
  stehen gelassenen Lizenzen gelöschter Nutzer überschrieben. Eine Oberfläche dafür gab es bereits
  nicht mehr.
- **Mails:** Verteilerlisten filtern gelöschte Nutzer. Wird eine noch bestehende Buchung eines
  gelöschten Nutzers geändert, geht die Buchungsmail weiterhin an ihn, wie an jeden Buchungsinhaber.
- **Vergleich vorher/nachher:** 20 zentrale Seiten und APIs liefern identischen Inhalt. Dazu gehören
  Dashboard, Nutzer, Lizenzen, Flugzeuge, System, Reservieren, Verfügbarkeit und Flotte. Die Tests
  der Phasen 1, 4 und 5 laufen grün.
- **Bewusst unverändert:** `fres_fi_availability` (eigener Status) und die Lizenztyp-Auswahl in den
  Formularen, die schon vorher ungefiltert war.

---

## Tests (lokal, vor Prod)

- Benutzer löschen → kann sich nicht anmelden (Web, Remember-Me, App/Token); **laufende Sitzung wird
  beendet**; Buchungen und Lizenzen unverändert; Login unverändert.
- Gesperrter Benutzer → laufende Sitzung wird beendet.
- Benutzer wiederherstellen (neu gelöscht / alt umbenannt / alt nicht umbenannt / Namenskonflikt).
- Flugzeug mit zukünftiger Buchung löschen → abgelehnt mit Hinweis; ohne → gelöscht.
- Flugzeug inaktiv setzen mit zukünftigen Buchungen → erlaubt.
- Zahlenabgleich: aktive Slots je Flugzeug/Fluglehrer vor und nach Umstellung identisch.
- Mandantentrennung: Löschen/Wiederherstellen nur im eigenen Mandanten.
- Backfill zweimal laufen lassen → zweiter Lauf ändert 0 Zeilen.

---

## Produktiv-Umstellung (Ablauf)

Reihenfolge ist entscheidend: **Datenbank vor Code**, weil Doctrine die neuen Spalten sonst nicht findet.

1. **Backup** der Produktionsdatenbank (wie heute: SQL-Backup ziehen) und **Restore lokal testen**.
2. Generalprobe: Frisches Prod-Backup lokal einspielen und die Schritte 3–7 komplett durchspielen.
3. `sql/2026-12-loeschmodell-1-schema.sql` auf Prod (additiv, alter Code läuft weiter).
4. `sql/2026-12-loeschmodell-2-pruefung.sql` auf Prod → Zahlen notieren. Das Skript braucht die neuen
   Spalten und läuft deshalb erst **nach** Schritt 3 (in der Generalprobe am 2026-12-13 bemerkt).
5. `sql/2026-12-loeschmodell-3-backfill.sql` auf Prod.
6. Code-Deploy → `var/cache/prod` leeren → **OPcache-Reset (PHP-FPM-Neustart)**.
7. Backfill **erneut** ausführen (fängt Löschungen zwischen 5 und 6 ab) → Prüf-Skript, Zahlen
   abgleichen.
8. Smoke-Test (`golive-tester`-Agent).

✅ **Auf Produktion umgestellt am 2026-12-13** (vorher lief `78b39d6`):
- Backup um 15:17: `flyres-prod-vor-loeschmodell-2026-12-13_15-17.sql`, lokal per Restore-Test geprüft.
- Schema, Prüfung und Übernahme: 592 Konten (413 mit Datum), 1.595 Lizenzen, 8 Flugzeuge, 9 Notizen,
  2 Lizenztypen, 0 Konflikte. Die Zahlen sind identisch mit der Generalprobe.
- Code-Upload, `var/cache/prod` geleert und PHP-FPM neu gestartet hat Martin übernommen. Die neuen
  Routen sind live, die entfernte Karteileichen-Route liefert 404.
- Die zweite Übernahme hat 0 Zeilen geändert, zwischendurch gab es also keine Löschungen. Der
  Buchungsstatus ist unverändert.

**Rückfall:** Schema ist additiv, `status`-Werte bleiben erhalten und werden übergangsweise weiter
gepflegt. Alter Code kann daher ohne DB-Rückbau zurückgespielt werden.
Spalten bleiben einfach stehen.

---

## Nicht im Umfang

- Neues numerisches Statusmodell für Buchungen (Enum, `HISTORICAL_UNKNOWN` …) – eigener Schritt.
- DSGVO-Anonymisierung gelöschter Konten – eigene Entscheidung.
- Fremdschlüssel einführen.
- ~~`fres_fi_availability`~~ – am 2026-12-13 nachgezogen (Aufräumen B2, `sql/2026-12-aufraeumen-*.sql`).

---

## Nachtrag: Aufräumen B2–B5 (2026-12-13)

- **B2:** Die Schulungszeiten der Fluglehrer (`fres_fi_availability`) laufen auf dem Löschmodell.
- **B3:** Gelöschte Lizenztypen sind in Formularen ausgeblendet.
- **B4:** Alle Tabellen nutzen `utf8mb4_unicode_ci`.
- **B5:** Tote Dateien sind entfernt.
- Commits `9d911ac` und `3de1694`, SQL `sql/2026-12-aufraeumen-*.sql`.

✅ **Auf Produktion umgestellt am 2026-12-13:**
- Backup 18:12: `flyres-prod-vor-aufraeumen-2026-12-13_18-12.sql`, per Restore-Test geprüft.
- 321 Schulungszeiten übernommen, 0 Konflikte. Rollen (948) und Flugzeugtyp-Anforderungen (61) sind
  unverändert.
- Upload (4 Dateien) und `var/cache/prod` durch Martin. Die zweite Übernahme hat 0 Zeilen geändert.
- **Später:** Doctrine beschreibt `FRes_aircraftType2Licences` doppelt, als Entity und als JoinTable.
  Die App stört das nicht, aber `doctrine:schema:update` bricht daran ab. Das gab es schon vorher.

## Nachtrag: Nulldaten bereinigt (A2, 2026-12-13)

- Unbegrenzt gültige Lizenzen haben jetzt `validuntil = NULL` statt des Platzhalters
  `0000-01-01`/`0000-00-00`. Die Vorgabewerte `0000-00-00` bei Buchungen und Pinnwand sind entfernt.
  Commit `5b80a76`, SQL `sql/2026-12-nulldatum-*.sql`.
- ✅ **Auf Produktion umgestellt am 2026-12-13:**
  - Backup 18:22: `flyres-prod-vor-nulldatum-2026-12-13_18-22.sql`.
  - 547 Lizenzen umgestellt, die zweite Übernahme hat 0 Zeilen geändert. Die `changedDate`-Prüfsumme
    der Buchungen ist unverändert.
  - Code-Upload inklusive `src/Kernel.php` (Zeitzone Europe/Berlin fest im Kernel).
- Ab jetzt brauchen SQL-Skripte den `sql_mode`-Umweg (`NO_ZERO_DATE`) nicht mehr.
