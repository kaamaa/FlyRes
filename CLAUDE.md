# FlyRes – Projekt-Hinweise für Claude

Flugschul-Reservierungssystem, mandantenfähig (Symfony 6.4, PHP 8.4, Doctrine).
Zwei Frontends: klassisch + **modernes Web** (`templates/modern/`, Routen `/web/*`) und
iPhone-**PWA** (Vue 3 in `frontend/src/`, Build nach `public/mobile/`).

## Design-Konventionen (modernes Web) – VERBINDLICH

Alle Seiten unter `templates/modern/` folgen **`docs/modern-design.md`**. Kurzfassung:

- **Kopfzeile:** immer Karteireiter über `_pagehead.html.twig` (`ph.tabs([...])`), Block
  `pagehead` leer überschreiben. Einzel-Seiten = Solo-Reiter (Titel).
- **Aufbau:** `.fr-panel` → `.fr-phead` (Zeile 1: Suche/Filter/Navigation) →
  `.fr-pactions` (Zeile 2: Aktionsbuttons **links**) → `.fr-pbody` (Inhalt).
- **Filter** als Dropdowns (`.fr-fl`), nicht als Chips.
- **Buttons:** einheitlich `.fr-btn` (App-Blau, weiß). Löschen = `.fr-btn.del` (blau + roter
  Rand). Abbrechen direkt neben Speichern. Aktionszeile bei Formularen oben (Submit per
  `form="…"`-Attribut).
- **Icons:** nur Linien-Icons aus `_icons.html.twig` (`icon.ic('…')`), keine Emoji.
- **Ton:** „du", freundlich/unterstützend.

Details, Beispiele und die Begründung stehen in **`docs/modern-design.md`** – bei Design-
Arbeit an modernen Seiten dort nachsehen.

## Arbeitsweise

- **Code-Dokumentation (verbindlich):** Jede Funktion/Methode bekommt einen kurzen Kommentar auf **Deutsch**,
  was sie macht – kurz, präzise, auf den Punkt (bei einfachen Gettern/Settern eine Zeile `/** Liefert … */`).
  Jede Klasse bekommt oben einen kurzen Kommentar zu ihrem Zweck. Gilt für PHP, Tests, JS/Vue und Skripte.
- Twig-Änderungen mit `php bin/console lint:twig <datei>` prüfen; danach
  `php bin/console cache:clear --env=dev`.
- PHP-Lint: `php -l <datei>`.
- Tests: `php bin/phpunit` (bzw. `composer test`). Unit-Tests ohne DB, dazu Datenbank-Tests in
  `tests/Integration/` (Buchungs-API, Mandantentrennung, Rauchtest aller Seiten, Mapping). Diese laufen
  gegen eine lokale Test-DB `flyres_test`, die bei jedem Lauf aus dem Mapping neu gebaut wird. Jeder
  Test wird zurückgerollt. Konfiguration in `.env.test.local` (`TEST_DATABASE_URL`, nicht im Repo).
  `tests/bootstrap.php` lässt nur `localhost` und Namen auf `_test` zu und erzwingt
  `MAILER_DSN=null://null`. Achtung: `.env` zeigt auf Produktion und darf in Tests nie greifen.
  Neue DB-Tests erben von `tests/DatabaseTestCase.php` (Helfer für Mandant/Nutzer/Flugzeug/API).
- Mapping und Datenbank sind deckungsgleich (seit 2026-12-14): `php bin/console doctrine:schema:validate
  --env=dev` muss bei „Database" **OK** melden. Neue Indizes gehören als `#[ORM\Index]` ins Entity,
  Fremdschlüssel auf reinen ID-Spalten in `src/Doctrine/SchemaForeignKeys.php`, sonst schlägt der
  Abgleich an. Beziehungen nie als OneToOne mappen, wenn es mehrere geben kann (→ ManyToOne).
- **Trotzdem niemals `doctrine:schema:update --force`** auf echten Datenbanken. `--dump-sql` nur zum
  Ansehen bzw. als Entwurf. Schemaänderungen immer als SQL-Skript in `sql/` (DB vor Code).
- Vor jeder Produktiv-Umstellung: Vergleich alt/neu mit `tools/vergleich/vergleich.sh`
  (Prod-Stand gegen Arbeitsstand auf einer Backup-Kopie, inkl. Mail-Empfänger) – siehe
  `tools/vergleich/README.md`.
- Nach einem Upload: `tools/smoke/smoke.sh` (bzw. Agent `golive-tester`) – lesender Check ohne Anmeldung
  gegen Produktion (Erreichbarkeit, Schutz, CSRF, entfernte Routen, CSS/PWA-Assets).
- Deploy: Dateien per Plesk/FTP hochladen, danach `var/cache/prod` leeren (gilt für Templates,
  CSS und PHP-Klassen – ein OPcache-Reset/PHP-FPM-Neustart ist nicht nötig). Datenbank-
  Änderungen als SQL-Skript in `sql/` **vor** dem Code-Upload. PWA → `cd frontend && npm run build`,
  `public/mobile/` hochladen.
- Commits enden mit `Co-Authored-By: Claude Opus 4.8 <noreply@anthropic.com>`.
