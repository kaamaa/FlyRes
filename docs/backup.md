# Tägliches Backup (Datenbank + Audit-Log → Dropbox)

Stand: 2026-12-15. Befehl `app:backup` (src/Command/BackupCommand.php).

## Warum ein eigenes Backup?

Die Plesk-Datensicherung (landet in `Dropbox/Apps/plesk-backup/`) enthält **keine Datenbank**: Die
FlyRes-Datenbank läuft auf einem eigenen MySQL-Server (Windows), den Plesk nicht als Teil des Abos
kennt. Der Quellcode liegt vollständig auf GitHub, hochgeladene Dateien gibt es in FlyRes nicht.

## Was passiert jede Nacht?

1. Die **ganze Datenbank** wird exportiert (wie „Backup herunterladen" im System-Bereich), komprimiert und
   nach `Dropbox/Apps/FlyRes-Backup/db/flyres-db-JJJJ-MM-TT_HHMM.sql.gz` geladen (`.sql.gz.enc`, falls verschlüsselt).
2. **Audit-Logs** abgeschlossener Tage (`var/log/audit-JJJJ-MM-TT.log`), die dort noch fehlen, kommen
   nach `…/audit/`. Die bleiben alle erhalten.
3. **Aufräumen:** Es bleiben die letzten 14 Tage, je Woche der neueste Stand der letzten 8 Wochen und je
   Monat der neueste der letzten 12 Monate (src/Backup/RetentionPolicy.php).
4. **Meldung** per Mail – siehe „Benachrichtigungen".

## Benachrichtigungen (System-Bereich → Reiter „Backup")

Nur für Global-Admins. Gespeichert in der Tabelle `fres_setting` (sql/2026-12-einstellungen.sql).

| Feld | Werte | Bedeutung |
|---|---|---|
| Empfänger | eine Mail-Adresse | Leer = es gehen **keine** Mails raus (Hinweis auf der Seite). |
| Bericht | Täglich (Standard), Wöchentlich (montags), Monatlich (am 1.), Kein Bericht | Bericht über alle Läufe seit dem letzten Bericht: Anzahl OK/fehlgeschlagen, Tage **ganz ohne** Lauf, letzte Backup-Größe. Kommt mit dem ersten Lauf der Woche bzw. des Monats. |
| Fehler sofort melden | an (Standard) / aus | An = bei einem Fehler **sofort** eine Mail, egal wie der Bericht eingestellt ist – und eine Entwarnung („wieder OK"), sobald es wieder klappt. Aus = Fehler erscheinen nur im nächsten Bericht. |

Treffen Fehler und Bericht zusammen, kommt **eine** Mail. Geht eine Mail nicht raus, wird der Bericht beim
nächsten Lauf nachgeholt. Ist die Datenbank selbst nicht erreichbar, nimmt das Backup die beim letzten
Lauf gelesenen Einstellungen (im Laufprotokoll gemerkt).

Der Reiter enthält außerdem die Einrichtung (Schlüssel, Dropbox), die letzten 14 Läufe und den
unverschlüsselten Download.

**Achtung bei wöchentlich/monatlich:** Läuft die Aufgabe gar nicht mehr (in Plesk deaktiviert, Server weg),
kann FlyRes das selbst nicht melden – das merkst du erst, wenn der Bericht ausbleibt. Darum in der
Plesk-Aufgabe zusätzlich „Benachrichtigen: Nur Fehler" einstellen (fängt Abstürze von PHP selbst ab).

Zum Ausprobieren: `php bin/console app:backup --bericht` schickt den Bericht sofort.

Auf dem Server bleibt nichts liegen (Zwischendateien in `var/backup-tmp` werden immer gelöscht).

## Verschlüsselung (optional, ab Werk aus)

- **Aus (Standard, wie die Plesk-Sicherung):** Die Backups liegen als `.sql.gz` in der Dropbox. Geschützt
  durch das Dropbox-Konto – dort die Zwei-Faktor-Anmeldung einschalten. Entschieden mit Martin am
  2026-12-15, weil die Einrichtung mit Schlüssel zu aufwendig war und die Plesk-Sicherung (inkl. `.env`)
  ohnehin unverschlüsselt in derselben Dropbox liegt.
- **An:** „Zusätzlich verschlüsseln" → „Schlüssel erzeugen". FlyRes speichert nur den öffentlichen Teil
  (das „Schloss"); der geheime Schlüssel wird **einmal** angezeigt und nirgends gespeichert. Dateien
  heißen dann `….sql.gz.enc`. **Ohne den Schlüssel sind diese Backups wertlos.**
- „Verschlüsselung ausschalten" entfernt nur das Schloss; schon verschlüsselte Backups brauchen weiter
  den Schlüssel.

## Einrichtung (einmalig, in FlyRes)

FlyRes → **Diagnose → Backup**.

### 1. Dropbox verbinden

**„Mit Dropbox verbinden"** → bei Dropbox **Zulassen** → fertig. FlyRes schreibt nur in
`Dropbox › Apps › FlyRes-Backup`.

Hintergrund: Die Dropbox-App „FlyRes-Backup" (App-Ordner, Berechtigungen `files.metadata.read`,
`files.content.write`) ist im Dropbox-Konto der Flugschule angelegt; ihr App key steht fest in
`BackupSettings::DROPBOX_APP_KEY` (wie Plesk seine eigene App mitbringt). Anmeldung per OAuth mit PKCE,
ohne App secret. In der App muss unter **Einstellungen → OAuth 2 → Weiterleitungs-URIs**
`https://flyres.flugschule-worms.de/web/system/backup/dropbox-verbunden` stehen, sonst meldet Dropbox
„Invalid redirect_uri". „Verbindung trennen" widerruft den Zugang; die Backups bleiben liegen.

### 2. Verschlüsselung (optional)

Siehe oben. Für den Normalbetrieb nicht nötig.

### 3. Benachrichtigungen

Empfänger, Bericht-Rhythmus und „Fehler sofort melden" einstellen → **Einstellungen speichern**.

### 4. Plesk: geplante Aufgabe

Plesk → Websites & Domains → **Geplante Aufgaben** → Aufgabe hinzufügen:

- Aufgabentyp: **PHP-Skript ausführen**
- Skriptpfad: `flyres.flugschule-worms.de/bin/console` (über das Ordner-Symbol auswählbar)
- mit Argumenten: `app:backup --env=prod`
- PHP-Version: **8.5** – Plesk schlägt 7.4 vor, damit startet FlyRes nicht!
- Ausführen: **Täglich** um **03:00**
- Beschreibung: `FlyRes Datenbank-Backup nach Dropbox`
- Benachrichtigen: **Nur Fehler** (nicht „Jedes Mal" – die Mails schickt FlyRes selbst)

Einmal mit **Jetzt ausführen** testen → Mail muss kommen, unter Diagnose → Backup steht bei „Letzte
Läufe" ein OK, und in Dropbox liegt unter `Apps/FlyRes-Backup/db/` eine `.enc`-Datei.

## Wiederherstellen

1. Gewünschte Datei aus `Dropbox/Apps/FlyRes-Backup/db/` nehmen (liegt dank Dropbox schon auf dem Mac).
2. Auspacken:
   - `….sql.gz` (unverschlüsselt): Doppelklick im Finder oder `gunzip -k <Datei>` → `….sql`
   - `….sql.gz.enc` (verschlüsselt): `php bin/console app:backup:decrypt -x <Datei>` – fragt den geheimen
     Schlüssel unsichtbar ab, Ergebnis `….sql` daneben.
3. **Erst in eine leere Test-Datenbank importieren** und prüfen (Anzahl Buchungen, neueste Buchung).
4. Nur dann in die echte Datenbank: vorher deren aktuellen Stand sichern, dann importieren
   (die Datei enthält `DROP TABLE` + `CREATE TABLE` für jede Tabelle).

Audit-Logs genauso (`…/audit/audit-JJJJ-MM-TT.log.gz[.enc]`).

**Probe-Wiederherstellung etwa vierteljährlich** (Schritte 1–3), damit man im Ernstfall weiß, dass es
geht und der Schlüssel stimmt.

## Fehlersuche

| Meldung in der Mail | Ursache / Abhilfe |
|---|---|
| `Dropbox ist noch nicht verbunden` | Diagnose → Backup → „Mit Dropbox verbinden" |
| `PHP-Erweiterung "sodium"/"zlib" fehlt` | beim Hoster aktivieren lassen (System-Bereich zeigt die Erweiterungen) |
| `Dropbox-Fehler 400/401 … invalid_grant` | Zugang widerrufen oder App gelöscht → unter Diagnose → Backup neu verbinden |
| beim Verbinden: Dropbox meldet „Invalid redirect_uri" | Redirect URI in der Dropbox-App fehlt oder ist falsch geschrieben (Abschnitt „1. Dropbox verbinden") |
| `Dropbox-Fehler 409 … insufficient_space` | Dropbox voll |
| `Ein anderes Backup läuft gerade noch` | zwei Aufgaben gleichzeitig eingerichtet? |
| keine Mail | Aufgabe in Plesk prüfen („Jetzt ausführen"), Mailversand prüfen |
