# Tägliches Backup (Datenbank + Audit-Log → Dropbox)

Stand: 2026-12-15. Befehl `app:backup` (src/Command/BackupCommand.php).

## Warum ein eigenes Backup?

Die Plesk-Datensicherung (landet in `Dropbox/Apps/plesk-backup/`) enthält **keine Datenbank**: Die
FlyRes-Datenbank läuft auf einem eigenen MySQL-Server (Windows), den Plesk nicht als Teil des Abos
kennt. Der Quellcode liegt vollständig auf GitHub, hochgeladene Dateien gibt es in FlyRes nicht.

## Was passiert jede Nacht?

1. Die **ganze Datenbank** wird exportiert (wie „Backup herunterladen" im System-Bereich), komprimiert und
   **verschlüsselt** nach `Dropbox/Apps/<App-Name>/db/flyres-db-JJJJ-MM-TT_HHMM.sql.gz.enc` geladen.
2. **Audit-Logs** abgeschlossener Tage (`var/log/audit-JJJJ-MM-TT.log`), die dort noch fehlen, kommen
   verschlüsselt nach `…/audit/`. Die bleiben alle erhalten.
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

## Verschlüsselung

- FlyRes speichert nur den **öffentlichen** Schlüssel (das „Schloss", in `fres_setting`). Damit kann der
  Server verschlüsseln, aber **nichts entschlüsseln** – auch nicht, wenn jemand Server oder Datenbank übernimmt.
- Der **geheime** Schlüssel wird beim Erzeugen **einmal** angezeigt und nirgends gespeichert (nicht in der
  Datenbank, nicht in der Sitzung). Er liegt nur bei dir: im Passwort-Manager und ausgedruckt.
  **Ohne ihn sind die Backups wertlos.**
- Ein neuer Schlüssel ersetzt nur das Schloss für künftige Backups. Ältere Backups brauchen weiter den
  alten Schlüssel – den also aufheben.
- Dropbox sieht nur verschlüsselte Dateien. Die Dropbox-App kommt nur an ihren eigenen Ordner
  (`Apps/<App-Name>`), nicht an den Rest deiner Dropbox.

## Einrichtung (einmalig, alles in FlyRes)

FlyRes → **Diagnose → Backup**, Abschnitt „Einrichtung". Kein Terminal, keine `.env`.

### 1. Schlüssel erzeugen

„Schlüssel erzeugen" klicken. Der geheime Schlüssel erscheint einmal: kopieren (Passwort-Manager),
zusätzlich ausdrucken oder als Textdatei speichern, dann „Ich habe ihn gesichert – fertig".

### 2. Dropbox verbinden

Einmalig eine Dropbox-App anlegen (die Schritte stehen auch auf der Seite):

1. https://www.dropbox.com/developers/apps → **Create app** → **Scoped access** → **App folder** →
   Name z. B. `FlyRes-Backup` (muss weltweit eindeutig sein, sonst eine Endung anhängen).
2. Reiter **Permissions**: `files.metadata.read` und `files.content.write` ankreuzen → **Submit**.
3. Reiter **Settings** → **Redirect URIs**: die Adresse von der FlyRes-Seite eintragen
   (`https://flyres.flugschule-worms.de/web/system/backup/dropbox-verbunden`) → **Add**.
4. Ebenfalls unter Settings: **App key** kopieren. (Das App secret wird nicht gebraucht.)

In FlyRes den App key eintragen → **Mit Dropbox verbinden** → bei Dropbox **Zulassen**. Zurück in FlyRes
steht „verbunden" mit dem Kontonamen.

Technik: OAuth mit PKCE (wie bei Plesk), Ergebnis ist ein dauerhafter Refresh-Token in `fres_setting`.
„Verbindung trennen" widerruft ihn bei Dropbox; die Backups bleiben in der Dropbox liegen.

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
Läufe" ein OK, und in Dropbox liegt unter `Apps/<App-Name>/db/` eine `.enc`-Datei.

## Wiederherstellen

1. Gewünschte Datei aus `Dropbox/Apps/<App-Name>/db/` nehmen (liegt dank Dropbox schon auf dem Mac).
2. Entschlüsseln und entpacken:
   ```
   php bin/console app:backup:decrypt -x ~/Dropbox/Apps/<App-Name>/db/flyres-db-2026-12-15_0300.sql.gz.enc
   ```
   Der geheime Schlüssel wird unsichtbar abgefragt. Ergebnis: `…sql` daneben.
3. **Erst in eine leere Test-Datenbank importieren** und prüfen (Anzahl Buchungen, neueste Buchung).
4. Nur dann in die echte Datenbank: vorher deren aktuellen Stand sichern, dann importieren
   (die Datei enthält `DROP TABLE` + `CREATE TABLE` für jede Tabelle).

Audit-Logs genauso: `app:backup:decrypt -x …/audit/audit-JJJJ-MM-TT.log.gz.enc`.

**Probe-Wiederherstellung etwa vierteljährlich** (Schritte 1–3), damit man im Ernstfall weiß, dass es
geht und der Schlüssel stimmt.

## Fehlersuche

| Meldung in der Mail | Ursache / Abhilfe |
|---|---|
| `Noch kein Schluessel erzeugt` / `Dropbox ist noch nicht verbunden` | Einrichtung unter Diagnose → Backup |
| `PHP-Erweiterung "sodium"/"zlib" fehlt` | beim Hoster aktivieren lassen (System-Bereich zeigt die Erweiterungen) |
| `Dropbox-Fehler 400/401 … invalid_grant` | Zugang widerrufen oder App gelöscht → unter Diagnose → Backup neu verbinden |
| beim Verbinden: Dropbox meldet „Invalid redirect_uri" | Redirect URI in der Dropbox-App fehlt oder ist falsch geschrieben (Schritt 2.3) |
| `Dropbox-Fehler 409 … insufficient_space` | Dropbox voll |
| `Ein anderes Backup läuft gerade noch` | zwei Aufgaben gleichzeitig eingerichtet? |
| keine Mail | Aufgabe in Plesk prüfen („Jetzt ausführen"), Mailversand prüfen |
