# Tägliches Backup (Datenbank + Audit-Log → Dropbox)

Stand: 2026-12-15. Befehl `app:backup` (src/Command/BackupCommand.php).

## Warum ein eigenes Backup?

Die Plesk-Datensicherung (landet in `Dropbox/Apps/plesk-backup/`) enthält **keine Datenbank**: Die
FlyRes-Datenbank läuft auf einem eigenen MySQL-Server (Windows), den Plesk nicht als Teil des Abos
kennt. Der Quellcode liegt vollständig auf GitHub, hochgeladene Dateien gibt es in FlyRes nicht.

## Was passiert jede Nacht?

1. Die **ganze Datenbank** wird exportiert (wie „Backup herunterladen" im System-Bereich), komprimiert und
   **verschlüsselt** nach `Dropbox/Apps/FlyRes-Backup/db/flyres-db-JJJJ-MM-TT_HHMM.sql.gz.enc` geladen.
2. **Audit-Logs** abgeschlossener Tage (`var/log/audit-JJJJ-MM-TT.log`), die dort noch fehlen, kommen
   verschlüsselt nach `…/audit/`. Die bleiben alle erhalten.
3. **Aufräumen:** Es bleiben die letzten 14 Tage, je Woche der neueste Stand der letzten 8 Wochen und je
   Monat der neueste der letzten 12 Monate (src/Backup/RetentionPolicy.php).
4. **Kontrollmail** an `BACKUP_REPORT_MAIL`: „FlyRes-Backup OK – … (5,1 MB)" oder „FEHLGESCHLAGEN" mit
   Fehlertext. **Kommt morgens keine Mail, ist das Backup nicht gelaufen.**

Auf dem Server bleibt nichts liegen (Zwischendateien in `var/backup-tmp` werden immer gelöscht).

## Verschlüsselung

- Auf dem Server liegt nur der **öffentliche** Schlüssel (`BACKUP_PUBLIC_KEY`). Damit kann er
  verschlüsseln, aber **nichts entschlüsseln** – auch nicht, wenn jemand den Server übernimmt.
- Der **geheime** Schlüssel liegt nur bei dir: im Passwort-Manager und ausgedruckt.
  **Ohne ihn sind die Backups wertlos.**
- Dropbox sieht nur verschlüsselte Dateien. Die Dropbox-App kommt nur an ihren eigenen Ordner
  `Apps/FlyRes-Backup`, nicht an den Rest deiner Dropbox.

## Einrichtung (einmalig)

Alle Befehle auf dem **eigenen Mac** im FlyRes-Ordner, in einem normalen Terminal-Fenster.

### 1. Schlüsselpaar erzeugen

```
php bin/console app:backup:keygen ~/flyres-backup-schluessel.txt
```

- Der **geheime** Schlüssel steht nur in der Datei. Inhalt in den Passwort-Manager kopieren, ausdrucken,
  dann die Datei löschen.
- Angezeigt wird die Zeile `BACKUP_PUBLIC_KEY=…` für die Server-`.env`.

### 2. Dropbox-App anlegen

1. https://www.dropbox.com/developers/apps → **Create app**
2. **Scoped access** → **App folder** → Name z. B. `FlyRes-Backup` (muss weltweit eindeutig sein,
   sonst eine Endung anhängen)
3. Reiter **Permissions**: `files.metadata.read`, `files.content.write`, `files.content.read`
   ankreuzen → **Submit**
4. Reiter **Settings**: dort stehen **App key** und **App secret**

### 3. Dropbox mit FlyRes verbinden

```
php bin/console app:backup:dropbox-auth ~/flyres-dropbox-env.txt
```

Fragt App key und App secret ab, zeigt eine Adresse zum Freigeben im Browser und will den angezeigten
Code. Die drei `.env`-Zeilen landen in der Datei (nicht auf dem Bildschirm).

### 4. Lokal ausprobieren (empfohlen)

Die vier Zeilen (Schlüssel + Dropbox) vorübergehend in `.env.local` eintragen, dann:

```
php bin/console app:backup --no-mail
```

Sichert die **lokale** Datenbank nach Dropbox. Danach liegt in `Dropbox/Apps/FlyRes-Backup/db/` eine
`.enc`-Datei. Probe-Entschlüsselung siehe unten. Die Testdatei anschließend in Dropbox löschen und die
Zeilen aus `.env.local` wieder entfernen.

### 5. Server-`.env` ergänzen

Über den Plesk-Dateimanager in die `.env` von FlyRes (die Datei wird nie hochgeladen/überschrieben):

```
BACKUP_PUBLIC_KEY=…
BACKUP_DROPBOX_APP_KEY=…
BACKUP_DROPBOX_APP_SECRET=…
BACKUP_DROPBOX_REFRESH_TOKEN=…
BACKUP_REPORT_MAIL=deine@adresse.de
```

Danach `var/cache/prod` leeren. Die beiden Dateien `~/flyres-*.txt` auf dem Mac löschen.

### 6. Plesk: geplante Aufgabe

Plesk → Websites & Domains → **Geplante Aufgaben** → Aufgabe hinzufügen:

- Art: **PHP-Skript ausführen**
- Skriptpfad: `…/bin/console` (im FlyRes-Ordner)
- Argumente: `app:backup --env=prod`
- PHP-Version: dieselbe wie die Website (8.5)
- Ausführen: **täglich**, z. B. 03:00
- Benachrichtigung: „Bei Fehlern" an dich

Einmal mit **Jetzt ausführen** testen → Kontrollmail muss kommen.

## Wiederherstellen

1. Gewünschte Datei aus `Dropbox/Apps/FlyRes-Backup/db/` nehmen (liegt dank Dropbox schon auf dem Mac).
2. Entschlüsseln und entpacken:
   ```
   php bin/console app:backup:decrypt -x ~/Dropbox/Apps/FlyRes-Backup/db/flyres-db-2026-12-15_0300.sql.gz.enc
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
| `BACKUP_PUBLIC_KEY fehlt` / `Dropbox ist nicht eingerichtet` | Zeilen in der Server-`.env` fehlen, danach `var/cache/prod` leeren |
| `PHP-Erweiterung "sodium"/"zlib" fehlt` | beim Hoster aktivieren lassen (System-Bereich zeigt die Erweiterungen) |
| `Dropbox-Fehler 400/401 … invalid_grant` | Zugang widerrufen oder App gelöscht → Schritt 3 wiederholen |
| `Dropbox-Fehler 409 … insufficient_space` | Dropbox voll |
| `Ein anderes Backup läuft gerade noch` | zwei Aufgaben gleichzeitig eingerichtet? |
| keine Mail | Aufgabe in Plesk prüfen („Jetzt ausführen"), Mailversand prüfen |
