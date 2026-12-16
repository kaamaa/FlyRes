# Altsystem-Belege und Rechnungsarchiv

Stand: 2026-12-16. Entschieden mit Martin: erst alle alten Belege übernehmen, die Erstellung neuer Rechnungen kommt
danach. Menüpunkt „Abrechnung → Rechnungen" zunächst **nur für System-Admins** (Recht `BILLING`); die Belege sind
schon je Kundenkonto zugeordnet, die Kundenansicht („Mein Konto") wird später freigeschaltet.

## Was übernommen wird

| Quelle (Altsystem) | Ziel |
|---|---|
| `daten/rechkopf.DBF` (ohne gelöschte, ohne Entwürfe „@…") | `fres_invoice` – Art (R/T/G/B/L/A/C), Nummer, Datum, Anschrift zum Belegdatum, Summen, Storno-Verweis |
| `daten/rechposi.DBF` | `fres_invoice_line` – Positionen, Verweis auf den übernommenen Flug |
| `RECHNUNGSARCHIV/<Art><Nr>-Version<n>.pdf` (höchste Fassung) | Rechnungsarchiv `var/invoices/<mandant>/<jahr>/<Art><Nr>.pdf` |
| `MAIL2SEND/<Art><Nr>.pdf` (nur wenn im Archiv keins liegt) | ebenso |
| `OUTBOUND/X<Art><Nr>.xml` (E-Rechnung) | `…/<Art><Nr>.xml` |

Belege ohne PDF (vor 2024) zeigt FlyRes aus den gespeicherten Daten. Kundenkonto: zuerst über die schon
übernommenen Flüge des Belegs (Rechnungskonto bzw. Pilot), sonst über die Altsystem-Kundennummer (wie beim
Flug-Import, inkl. zweiter Nummern). Belege ohne Konto stehen im Bericht nach Kundennummer.

Ablage, Unveränderbarkeit, tägliche Archivprüfung und Sicherung: `docs/backup.md`, Abschnitt Rechnungsarchiv.

## Befehl

    php bin/console app:altsystem:rechnungen 1 --quelle=/pfad/zum/altsystem            # Probelauf
    php bin/console app:altsystem:rechnungen 1 --quelle=/pfad/zum/altsystem --uebernehmen

Bericht: `var/altsystem-import/rechnungen-1.md` (Zahlen je Jahr, Belege ohne Konto, Abweichungen). Wiederholbar:
Köpfe werden aktualisiert, Positionen neu geschrieben; schon hinterlegte Dateien werden nie ersetzt (Konflikt =
Meldung im Bericht, Fehlercode).

Summen-Abweichungen Positionen ↔ Kopf sind erklärt: Stornos/Gutschriften führen die Positionen der
Originalrechnung mit umgekehrtem Vorzeichen, Lieferscheine haben im Kopf keinen Betrag, dazu Rundungscents;
11 Belege bleiben ungeklärt (im Bericht) – gespeichert wird wie im Altsystem.

## Auf Produktion bringen

1. SQL-Skript `sql/2026-12-rechnungen.sql` einspielen.
2. Code hochladen (inkl. `vendor/` wegen Flysystem), `var/cache/prod` leeren.
3. Lokal übernehmen (legt `var/invoices/1/` an), den Ordner `var/invoices/1/` per FTP nach
   `var/invoices/1/` auf dem Server hochladen (ohne `.DS_Store`).
4. Gegen Produktion übernehmen (DATABASE_URL aus `.env`) – die Dateien liegen dann schon, die Prüfsummen stimmen.
5. `app:backup --sofort --no-mail` auf dem Server bzw. die nächste Nacht abwarten: Archivprüfung muss
   „alle vollständig und unverändert" melden.
