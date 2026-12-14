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

- Twig-Änderungen mit `php bin/console lint:twig <datei>` prüfen; danach
  `php bin/console cache:clear --env=dev`.
- PHP-Lint: `php -l <datei>`.
- Unit-Tests: `php bin/phpunit` (bzw. `composer test`) – schnell, ohne Datenbank.
- **Niemals `doctrine:schema:update --force`** (auch nicht lokal auf Prod-Kopien). Das Doctrine-Mapping
  weicht bewusst von der DB ab (Indizes/Fremdschlüssel nur in der DB; einige Beziehungen faelschlich
  als OneToOne gemappt → das Tool wuerde u. a. UNIQUE-Indizes anlegen, dann haette jeder Pilot nur
  noch eine Lizenz). `--dump-sql` nur zum Ansehen. Schemaänderungen immer als SQL-Skript in `sql/`.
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
