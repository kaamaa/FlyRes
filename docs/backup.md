# Tägliches Datenbank-Backup

Stand: 2026-12-15. Befehl `app:backup` (src/Command/BackupCommand.php), Arbeit in src/Backup/BackupRunner.php.

## Warum ein eigenes Backup?

Die Plesk-Datensicherung (landet in `Dropbox/Apps/plesk-backup/`) enthält **keine Datenbank**: Die
FlyRes-Datenbank läuft auf einem eigenen MySQL-Server (Windows), den Plesk nicht als Teil des Abos
kennt. Die **Dateien** des FlyRes-Ordners sichert Plesk dagegen vollständig mit (geprüft 2026-12-15:
`flyres.flugschule-worms.de/var/log/audit-*.log` ist im Plesk-Backup enthalten).

## Der Weg: FlyRes legt ab, Plesk bringt es nach Dropbox

1. FlyRes exportiert die **ganze Datenbank** (wie der Direkt-Export im System-Bereich), komprimiert sie und
   legt sie als `var/backups/flyres-db-JJJJ-MM-TT_HHMMSS.sql.gz` im FlyRes-Ordner auf dem Server ab.
2. Die **Plesk-Datensicherung** nimmt den FlyRes-Ordner samt `var/backups` mit nach Dropbox. Dafür muss in
   Dropbox nichts eingerichtet werden – die Verbindung von Plesk zu Dropbox gibt es schon.

Entschieden mit Martin am 2026-12-15. Vorher gab es eine eigene Dropbox-App „FlyRes-Backup" mit „Mit
Dropbox verbinden"; Dropbox hat die App gesperrt („Diese App ist zurzeit deaktiviert"), und eine eigene
App ist für einen einzelnen Betreiber zu aufwendig. Plesk kann das in einem Klick, weil Plesk seine von
Dropbox freigegebene App mitbringt – die dürfen wir nicht mitbenutzen. Verschlüsselung entfällt damit
ebenfalls: Die Dateien liegen wie die übrige Plesk-Sicherung (inkl. `.env`) unverschlüsselt in derselben
Dropbox. Schutz = Dropbox-Konto mit Zwei-Faktor-Anmeldung.

Audit-Logs (`var/log/audit-*.log`) werden nicht gesondert gesichert – sie liegen ohnehin im FlyRes-Ordner
und werden nie automatisch gelöscht, Plesk sichert sie also mit.

### Keine halben Dateien, Reihenfolge egal

FlyRes schreibt erst in `.flyres-db-….part`, prüft die Datei (entpackte Länge = geschriebene Länge) und
benennt sie dann in einem Schritt um. Die Plesk-Sicherung sieht also nie eine halbe Datei, egal wann sie
läuft. Läuft FlyRes **vor** Plesk, ist Dropbox tagesaktuell; sonst hinkt Dropbox einen Tag hinterher.
Darum die Uhrzeit früh in der Nacht wählen.

## Einstellungen (Diagnose → Backup, nur Global-Admin)

Gespeichert in der Tabelle `fres_setting` (sql/2026-12-einstellungen.sql).

| Feld | Werte (Standard) | Bedeutung |
|---|---|---|
| Backup | an (Standard) / aus | Aus = der Zeitplan tut nichts; „Backup jetzt erstellen" geht trotzdem. |
| Uhrzeit | volle Stunde (02:00) | Ab dieser Stunde läuft das tägliche Backup (siehe Zeitplan). |
| Aufbewahren | Zahl + Tage (1–365) / Monate (1–60) / Jahre (1–10), Standard 14 Tage | Alle Backups, die höchstens so viel älter sind als das **neueste** Backup, bleiben auf dem Server (gerechnet ab dem neuesten, nicht ab heute: fällt das Backup aus, verschwinden die alten nicht). Die Seite zeigt den ungefähren Platzbedarf. Achtung: Die Plesk-Sicherung nimmt alles mit – lange Fristen machen jede Plesk-Sicherung entsprechend größer. |
| Empfänger | eine Mail-Adresse | Leer = es gehen **keine** Mails raus (Hinweis auf der Seite). |
| Bericht | Täglich (Standard), Wöchentlich (montags), Monatlich (am 1.), Kein Bericht | Bericht über alle Läufe seit dem letzten Bericht: Anzahl OK/fehlgeschlagen, Tage **ohne** Backup, letzte Größe. Höchstens einer pro Tag. |
| Fehler sofort melden | an (Standard) / aus | Fehler-Mail sofort (höchstens eine pro Tag), „wieder OK", sobald es klappt. Aus = nur im Bericht. |

Außerdem im Reiter: **Backup jetzt erstellen** (z. B. vor einem Update; legt die Datei wie nachts ab, keine
Mail, in „Letzte Läufe" als „von Hand"), die **vorhandenen Backups** mit Download, die letzten 14 Läufe und
der Direkt-Export als `.sql` ohne Ablage.

## Zeitplan

Plesk ruft `app:backup` **stündlich** auf; FlyRes entscheidet selbst (`BackupRunner::isDue`):

- ab der eingestellten Stunde, wenn heute noch kein Backup nach Zeitplan geklappt hat;
- schlägt es fehl, nächste Stunde erneut – höchstens **3 Versuche** pro Tag;
- von Hand erstellte Backups zählen nicht mit;
- ist nichts zu tun, endet der Befehl still mit Code 0 (Plesk „Nur Fehler" bleibt ruhig).

Die Uhrzeit wird also nur noch in FlyRes geändert, nie in Plesk. Ist die Datenbank nicht erreichbar,
gelten die beim letzten Lauf gemerkten Einstellungen (Laufprotokoll `var/backup-tmp/state-prod.json`);
das Backup schlägt dann fehl und meldet das.

Von Hand: `php bin/console app:backup --sofort` (zählt wie ein Lauf nach Zeitplan), `--bericht` schickt den
Bericht sofort, `--no-mail` ganz ohne Mail, `-v` sagt, warum nichts zu tun war.

## Plesk: geplante Aufgabe (einmalig)

Plesk → Websites & Domains → **Geplante Aufgaben**:

- Aufgabentyp: **PHP-Skript ausführen**
- Skriptpfad: `flyres.flugschule-worms.de/bin/console`
- mit Argumenten: `app:backup --env=prod`
- PHP-Version: **8.5** – Plesk schlägt 7.4 vor, damit startet FlyRes nicht!
- Ausführen: **Stündlich** (Minute z. B. 5)
- Benachrichtigen: **Nur Fehler**

Die Plesk-**Datensicherung** (Websites & Domains → Sichern/Wiederherstellen → Zeitplan) muss die Dateien
der Domain mitsichern und nach Dropbox gehen – so ist sie seit 2026-12 eingerichtet.

**Achtung bei wöchentlich/monatlich:** Läuft die Aufgabe gar nicht mehr, kann FlyRes das selbst nicht
melden – das merkst du erst, wenn der Bericht ausbleibt. „Nur Fehler" in Plesk fängt Abstürze von PHP ab.

## Rechnungsarchiv (ab 2026-12-16)

Die Belege (Rechnungen, Stornos, Gutschriften …) stehen mit Kopf und Positionen in der Datenbank
(`fres_invoice`, `fres_invoice_line`). Ihre **Dateien** (PDF, E-Rechnungs-XML) liegen nicht in der Datenbank,
sondern im Rechnungsarchiv `var/invoices/<mandant>/<jahr>/` – eine Flysystem-Ablage (`invoices.storage`,
`config/packages/flysystem.yaml`). Entschieden mit Martin am 2026-12-16.

- **Nie überschreiben, nie löschen:** `App\Billing\InvoiceArchive` schreibt jede Datei genau einmal (erst als
  Zwischendatei, Prüfsumme kontrollieren, dann umbenennen). Pfad, SHA-256 und Größe stehen am Beleg.
- **Sicherung:** Der Ordner liegt im FlyRes-Ordner → die Plesk-Sicherung nimmt ihn mit nach Dropbox
  (wie `var/backups`). Die Datenbank (mit Pfad und Prüfsumme) sichert `app:backup`.
- **Tägliche Archivprüfung:** Nach jedem Backup prüft `app:backup` jede Belegdatei (vorhanden, Größe, SHA-256)
  und meldet Dateien ohne Beleg. Fehler: Mail „FlyRes-Rechnungsarchiv FEHLER" (höchstens eine pro Tag, Einstellung
  „Fehler sofort melden"), Fehlercode für Plesk; das Datenbank-Backup selbst gilt trotzdem als gelungen.
  Abhilfe: die betroffene Datei aus der Plesk-Sicherung in Dropbox an denselben Pfad zurücklegen.
- **Monats-Backups:** Neben dem eingestellten Zeitraum bleibt das letzte Datenbank-Backup jedes Monats
  10 Jahre auf dem Server (`RetentionPolicy::MONTHLY_YEARS`).
- **Später:** Objektspeicher mit Object Lock (z. B. deutscher S3-Anbieter) – nur der Adapter in
  `flysystem.yaml` ändert sich, dazu einmal die Dateien kopieren.

## Wiederherstellen

1. Datei holen: im Reiter Backup herunterladen, oder aus der Plesk-Sicherung in
   `Dropbox/Apps/plesk-backup/…` (Plesk → Sichern/Wiederherstellen → einzelne Dateien wiederherstellen,
   Pfad `flyres.flugschule-worms.de/var/backups/`).
2. Auspacken: Doppelklick im Finder oder `gunzip -k <Datei>` → `….sql`.
3. **Erst in eine leere Test-Datenbank importieren** und prüfen (Anzahl Buchungen, neueste Buchung).
4. Nur dann in die echte Datenbank: vorher deren aktuellen Stand sichern, dann importieren
   (die Datei enthält `DROP TABLE` + `CREATE TABLE` für jede Tabelle).

**Probe-Wiederherstellung etwa vierteljährlich** (Schritte 1–3), auch einmal aus der Plesk-Sicherung.

## Fehlersuche

| Meldung | Ursache / Abhilfe |
|---|---|
| `Backup-Datei laesst sich nicht schreiben` | Rechte auf `var/backups` prüfen, Speicherplatz |
| `… Speicherplatz auf dem Server voll?` | Platz schaffen, ggf. weniger Tage aufbewahren |
| `PHP-Erweiterung "zlib" fehlt` | beim Hoster aktivieren lassen |
| `Ein anderes Backup laeuft gerade noch` | ein Backup dauert länger als eine Stunde oder zwei Aufgaben eingerichtet |
| Datenbankfehler (Verbindung) | MySQL-Server erreichbar? FlyRes selbst läuft dann auch nicht |
| keine Mail, kein Lauf | Aufgabe in Plesk prüfen („Jetzt ausführen" mit `-v`), Backup in FlyRes eingeschaltet? |
| Backup auf dem Server da, aber nicht in Dropbox | Plesk-Datensicherung prüfen (lief sie? sichert sie Dateien?) |
