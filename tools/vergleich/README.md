# Vergleich alt/neu

Regressionstest vor einer Produktiv-Umstellung. Er startet zwei lokale FlyRes-Instanzen auf
**identischen Daten** und vergleicht sie:

1. **Lesend:** alle Seiten und APIs in vier Rollen (Pilot, Fluglehrer, Admin, Global-Admin),
   dazu Beispiel-Buchungen (aktiv, storniert, historisch gelöscht) und APIs mit Parametern
2. **Schreibend:** dieselben API-Abläufe auf beiden Seiten:
   - Pilot bucht, Admin bucht für einen anderen Piloten, Inhaberwechsel
   - Storno durch Pilot und Admin, doppeltes Storno
   - Buchen und Stornieren per App-Token

   Verglichen werden Antwortcodes, die **Mail-Empfänger** (aus dem Symfony-Profiler) und die
   gespeicherten Datensätze.

- **alt:** ein Git-Stand, z. B. der Stand auf dem Server
- **neu:** der aktuelle Arbeitsstand, auch mit nicht committeten Änderungen

## Aufruf

```bash
tools/vergleich/vergleich.sh \
  --alt <git-ref> \
  --backup ~/Downloads/flyres-prod-….sql \
  [--sql-alle sql/xyz.sql]   # auf beide DBs (z. B. Umstellungen, die auf Prod schon laufen)
  [--sql-neu  sql/abc.sql]   # nur auf neu (die geplante Umstellung)
  [--behalten]               # DBs + Arbeitskopie nach dem Lauf nicht löschen
```

Beispiel für eine geplante Umstellung mit dem SQL-Skript `sql/2026-12-foo-1-schema.sql`:

```bash
tools/vergleich/vergleich.sh --alt 5821fac --backup ~/Downloads/flyres-prod-aktuell.sql \
  --sql-neu sql/2026-12-foo-1-schema.sql --sql-neu sql/2026-12-foo-3-backfill.sql
```

Das Skript dauert einige Minuten. Bericht und Unterschiede liegen danach unter
`tools/vergleich/ergebnis/<Zeitstempel>/`, der Ordner ist nicht eingecheckt. Der Exit-Code ist
**0**, wenn es keine Unterschiede gab. **Beabsichtigte** Änderungen tauchen ebenfalls als
Unterschied auf: Jeden Punkt im Bericht kurz ansehen.

## Sicherheit

- Nur die **lokale** MySQL (127.0.0.1), mit eigenen Datenbanken `flyres_vgl_alt`/`flyres_vgl_neu`
  und eigenen Ports (8101/8102). Die Arbeitsdatenbank `flyres` und ein Server auf Port 8000
  bleiben unberührt.
- **Kein Mailversand:** `MAILER_DSN=null://null` gilt für beide Instanzen, unabhängig von
  `.env.local`.
- Testkonten `zz_vgl_*` (IDs 99990–99993 – weit über den echten Konten, Passwort `Test1234!`) existieren nur in den
  Vergleichs-Datenbanken.
- Am Ende werden Datenbanken, Arbeitskopie und Server wieder entfernt bzw. beendet.

## Anpassen

Über Umgebungsvariablen: `VGL_CLIENT` (Mandantenname, Standard `ASW`), `VGL_CLIENT_ID` (1),
`VGL_AIRCRAFT` (Flugzeug-ID für Schreibtests, 23), `VGL_OWNER` (ID eines echten Piloten mit
gültigen Lizenzen, 1). Dazu `VGL_DB_USER` und `VGL_DB_PASS` für die lokale MySQL (ServBay-Standard)
sowie `MYSQL_BIN`.

## Unit-Tests

Schnelle Tests ohne Datenbank: `php bin/phpunit` bzw. `composer test`.
