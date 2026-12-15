# FSM → FlyRes: Grobes Fachkonzept und Datenabgleich

Stand: 2026-12-15 · Erste Analyse, noch nicht abgestimmt · Quelle: Kopie des FSM-Ordners
(`htdocs/tmp/fsm`, Datenstand 15.12.2026) und lokale FlyRes-Datenbank (Mandant 1 „ASW").
Datenmodell-Entwurf: `docs/fsm-datenmodell-entwurf.md`.

**Ziel:** Die Funktionen von FSM, die nachweislich genutzt werden, in FlyRes nachbauen und die Daten
übernehmen. **FlyRes ist führend** – FSM-Daten werden auf FlyRes abgebildet, nicht umgekehrt. Neue
Tabellen und Felder kommen dazu, wo FlyRes heute nichts hat.

Methode: Für jede FSM-Tabelle und jedes Feld wurde gemessen, wie viele Datensätze befüllt sind – gesamt
und (wo es ein Datum gibt) nur 2025/2026. „Genutzt" heißt hier: Es stehen aktuell Daten drin.

---

## 1. Was ist FSM?

Windows-Programm (Delphi, dBASE-7-Tabellen, List & Label für Formulare), `fsm.exe` Stand Mai 2026.
4,3 GB, davon 448 MB Datenbank (144 Tabellen in `daten/`), 1,8 GB Rechnungs-PDFs.

## 2. Was wird tatsächlich genutzt?

| Bereich | Nutzung | Beleg |
|---|---|---|
| **Flugbuch** (Flüge erfassen) | **stark, täglich** | 36.303 Flüge 2013–2026, ca. 2.100–3.200 pro Jahr; 2026 bisher 1.978. Seit 2020 kommen alle Flüge über die Quelle „info" (Info-Flugbuch / Kladde), vorher „ASW". |
| **Flugrechnung** aus dem Flugbuch | **stark** | ~1.000–1.400 Belege pro Jahr, 2025: 1.873 Rechnungen; 97 % der Flüge haben eine Rechnungsnummer. Positionen: Flugzeit (Min.), Lehrerzeit (Min., 0 €, nur Nachweis), Landungen. |
| **Freie Positionen / Artikel** (Werkstatt, Shop) | **regelmäßig** | 2025: ~920 Positionen: Mechaniker-/Technikerstunden, 100-/200-h-Kontrollen, Karten (ICAO-Blätter), Flugbücher, Theoriekurs, Verwaltungsgebühr, Versand. Artikelstamm 142 Einträge. |
| **Lieferschein, Storno, Gutschrift** | gelegentlich | 2025: 39 Lieferscheine, 17 Stornos („T"), 1 Gutschrift. |
| **E-Rechnung (ZUGFeRD/XRechnung)** | **ja, seit 2025** | 2.142 XML-Dateien in `OUTBOUND` (2025/26). |
| **Rechnungsversand per Mail** | **stark** | 9.784 Mails protokolliert, 2025: 1.367. 179 der 216 aktiven Flieger wollen Rechnung per Mail. |
| **Rechnungsarchiv (PDF)** | ja | 2.629 PDFs 2024–2026. |
| **Zahlungseingänge / Hauptbuch** | **regelmäßig** | 2025+: 1.884× „Rechnungsausgang automatisch", 1.714× Zahlungseingang Überweisung, 28× bar. |
| **Offene Posten / Mahnungen** | **nur 2024** | 73 Mahnungen, alle 2024; Offene-Posten-Liste zuletzt 11/2024 (Rest 47.330 € – Altlast?). |
| **Kundenstamm** | ja | 1.686 Kunden, 216 davon seit 2025 geflogen. Genutzt: Adresse, Mail, Handy, Geburtsdatum/-ort, Staatsangehörigkeit, Ausbildungsziel (LAPL/SPL/PPL), Homebase, Rechnung per Mail, Sammelrechnung. |
| **Flugzeugstamm + Preise** | ja | 24 Flugzeuge, 6 aktiv; Schul- und Charterpreis pro Minute. |
| **Landegebühren** | ja | 781 Einträge: je Flugzeug × Flugplatz × Typ (Schule/Charter). |
| **Fluglehrer** | ja | 23 Lehrer mit Kürzel; Lehrer steht an 60 % der Flüge. |
| Fristen (Medical, Lizenzen) | **nein mehr** | letzte Fälligkeit 2019, 175 von 238 Einträgen „ALT!". FlyRes hat das bereits (Lizenzen mit Ablaufdatum). |
| Flugzeugteile / Wartung | **nein mehr** | Teilehistorie bis 01/2022; Wartungsintervalle nur als Stammdatum. |
| SEPA-Lastschrift | **kaum** | nur 23 Mandate / 25 IBANs, alt. |
| Lehrerhonorare | **nein** | Honorar-Tabellen ohne Preise. |
| Pilotenstatistik, Kapitäne, Rundflug-Verwaltung, Tanken, Mineralöl-Erstattung, Kalender, Planer | **nein** | Felder/Tabellen leer. |

**Preislogik (aus den Rechnungen 2026 abgeleitet):**
- Flugzeit wird **pro Minute** abgerechnet (Block- oder Flugzeit lt. Flugbuch), Preise **netto**, 19 % MwSt.
- **Schulpreis = Charterpreis + 0,63 €/Min. netto** (37,80 €/h) – bei allen aktiven Flugzeugen gleich.
  Der Lehrer ist also im Schulpreis enthalten; die Lehrerminuten stehen nur als Nachweis mit 0 € auf der
  Rechnung (Einzelfälle mit 0,42–0,50 €/Min.).
- Flugart bestimmt den Preis: A Ausbildung, S Ausbildung Solo (beide Schulpreis), C Charter,
  W Werkstattflug, R Rundflug, P „Pilot für 1 Tag".
- **Landegebühren** je Flugplatz und Flugzeug, unterschiedlich für Schule/Charter (`LDGTYP` ST/CT).
- Rabatt: 5 % bei einzelnen Kunden.
- Rechnungsnummern: Jahr + laufende Nummer (z. B. 250001).

## 3. Grobes Fachkonzept – was wir bauen

Priorität: **M** = Muss (heute in FSM genutzt), **S** = Soll, **–** = nicht übernehmen.

| # | Funktion in FlyRes | Prio | Kurzbeschreibung |
|---|---|---|---|
| F1 | **Kundenstamm erweitern** | M | Accounts bekommen Rechnungsadresse, Kundennummer (aus FSM), Geburtsdatum/-ort, Staatsangehörigkeit, Ausbildungsziel, Homebase, „Rechnung per Mail", Sammelrechnung, Rabatt, Bemerkung. |
| F2 | **Flugzeug-Tarife** | M | Pro Flugzeug: Charterpreis/Min., Schulaufschlag (bzw. Schulpreis), gültig ab Datum (Preisänderungen!), MwSt, Mindestzeit. |
| F3 | **Flugbuch** | M | Erfassung der tatsächlichen Flüge (Datum, Flugzeug, Pilot, Lehrer, Flugart, Off-/Onblock, Start/Landung, Startort, Landeort, Landungen, Bemerkung). Aus einer Buchung vorbelegt; setzt die Buchung auf „geflogen" (siehe Entscheidung 2026-12-13). Flüge ohne Buchung (heute 32 %) müssen auch gehen. |
| F4 | **Landegebühren** | M | Tabelle Flugplatz × Flugzeug × Schule/Charter → Preis. |
| F5 | **Flugarten** | M | FlyRes-„Flugzweck" um Abrechnungsart erweitern (Schule/Charter/Werkstatt/Rundflug/Gutschein) oder eigene Tabelle. |
| F6 | **Artikelstamm** | M | Artikel (Kürzel, Text, Preis netto, MwSt, Einheit, Gruppe) für Werkstatt und Shop. |
| F7 | **Rechnung erstellen** | M | Aus offenen Flügen eines Kunden (einzeln oder Sammelrechnung) + freie/Artikel-Positionen. Nummernkreis Jahr+lfd. Nr., Storno, Gutschrift, Lieferschein. Unveränderbar nach Abschluss (GoBD). |
| F8 | **PDF + E-Rechnung + Mailversand** | M | PDF im Layout der Flugschule, ZUGFeRD/XRechnung, Versand per Mail mit Protokoll, Archiv. |
| F9 | **Zahlungseingänge / offene Posten** | M | Zahlung erfassen (Überweisung/bar), Rechnung „bezahlt", Liste offener Posten, Kontoauszug je Kunde. |
| F10 | Kasse | S | Barzahlungen mit Kassenbestand (heute 2 Kassen, wenig genutzt). |
| F11 | Mahnwesen | S | Mahnstufen mit Texten/Gebühren – 2024 genutzt, seitdem nicht. |
| F12 | Export Buchhaltung | S | FSM bucht auf Konten (Erlöse 84100, Bank 12000, Kasse 10000). Klären, ob/wie der Steuerberater Daten bekommt (DATEV-Export?). |
| F13 | Auswertungen | S | Flugstunden je Flugzeug/Monat, Umsatz je Jahr, Flüge je Lehrer. |
| – | Fristen/Medical | – | FlyRes-Lizenzverwaltung reicht. |
| – | Teile/Wartung, SEPA, Honorare, Tanken, Mineralöl, Planer, Kapitäne | – | in FSM ungenutzt oder veraltet; bei Bedarf später. |

Reihenfolge-Vorschlag (passt zum Implementierungsplan Stufe 2–5): F1+F2+F5 (Stammdaten) → F3+F4
(Flugbuch) → F6+F7+F8 (Rechnung) → F9 (Zahlungen) → Rest.

## 4. Datenabgleich FSM → FlyRes

### 4.1 Zuordnung der Tabellen

| FSM-Tabelle | Datensätze | FlyRes heute | Vorschlag |
|---|---|---|---|
| `piloten` (Kunden) | 1.686 | `FRes_accounts` (886 im Mandant ASW) | Accounts erweitern + Kundennummer; Kunden ohne FlyRes-Konto als „Kunde ohne Login" anlegen |
| `lehrer` | 23 | Accounts mit Funktion Fluglehrer | Kürzel (`LEHRER`) als neues Feld am Account |
| `lfz` | 24 | `FRes_aircraft` | Zuordnung über Kennzeichen (FSM `EASH` = FlyRes `D-EASH`); Preise in neue Tabelle `fres_aircraft_rate` |
| `flugart` | 6 | `FRes_flightPurpose` | Abrechnungsart ergänzen |
| `flugbuch` | 36.303 | — (nur Buchungen) | **neu** `fres_flight` |
| `ldgneu` | 781 | `FRes_airfield` / `tools_airports` | **neu** `fres_landing_fee` |
| `gebuehr` + `artikelgr` | 142 + 7 | — | **neu** `fres_article` |
| `rechkopf` | 15.452 | — | **neu** `fres_invoice` |
| `rechposi` | 104.560 | — | **neu** `fres_invoice_item` |
| `hptbuch` + `fbutext` | 28.024 + 20 | — | **neu** `fres_payment` (nur Zahlungen; „RA1"-Buchungen ergeben sich aus der Rechnung) |
| `opliste`, `mahnung`, `mahntext` | 127 / 73 / 51 | — | aus Rechnung+Zahlung berechnen; Mahnung später |
| `email` | 9.784 | `var/log` Mail-Log | Versandprotokoll an der Rechnung |
| `pilotk` | 20.501 | — | nicht übernehmen (automatisches Vorgangsprotokoll, steckt in Rechnungen) |
| `kasse`, `mwst` | 2 / 5 | — | Einstellungen |
| `fristen`, `lfzteile*`, `flugteil`, `pilotve`, `lhonorar`, `dhonorar`, `fiktivkonto`, `pilotenalt`, `rechmeld`, `_*`/`fd_*` (Hilfs-/Temp-Tabellen) | | | **nicht übernehmen** |

### 4.2 Genutzte Felder je Kerntabelle

Nur Felder mit Inhalt; in Klammern Füllgrad gesamt / 2025+. Ungenutzte Felder (Flugbuch 67 von 107,
Kunden 100 von 182, Flugzeug 94 von 132) entfallen.

**Flugbuch** → `fres_flight`: Datum, Kennung, Kundennr., Start-/Landezeit, Offblock/Onblock, Flugdauer,
Blockzeit, Flugart, Startort, Landeort, Landungen, Lehrer (60 %), Lehrerart (x/o), Landungstyp (ST/CT),
Rechnungsnummer (97 %), Rechnungsstatus (gedruckt/offen/blockiert/vorläufig), Bemerkung (2 %),
Flugnummer (FSM-ID), Anlage/Änderung (Datum, Zeit, Benutzer). Neu in FlyRes zusätzlich: Verweis auf die
Buchung.

**Kunden** → Accounts: Anrede, Vorname, Name, Straße, PLZ, Ort, Land (92 %), E-Mail (73 %), Handy (59 %),
Telefon privat/geschäftlich/Fax (5–13 %), Geburtsdatum (53 %), Geburtsort (38 %), Staatsangehörigkeit
(31 %), Ausbildungsziel (21 %: LAPL/SPL/PPL), Aufnahme- und Anlagedatum, Homebase (60 %), Rechnung per Mail
(38 %), Sammelrechnung (97 %), abweichende Rechnungsadresse (1 %), Rabatt (3 %), Bemerkung/Hinweis
(4–7 %), Charter-Freigabe ab (21 %), Lizenz-Häkchen ATP/CPL/IR/PPL (vereinzelt), Bankdaten/Mandat (1–2 %,
nur bei Lastschrift-Bedarf).
Nicht übernehmen: Lizenz-/Medical-Datumsfelder (leer), Messenger (ICQ/MSN/Skype), Notfallkontakt (1 Fall),
Kennwortfelder.

**Flugzeug** → Aircraft + Tarif: Kennung, Typ, Flugzeugart (UL/Motor), Schulpreis/Min., Charterpreis/Min.,
Sitze, MTOW, Baujahr, Werknummer, Halter, Kennblatt, Standard-Startort, Landungszähler, Wartungsintervalle
50/100/200/400 h (Stammdatum, kaum gepflegt), verkauft am.

**Rechnungskopf** → `fres_invoice`: Art (Rechnung/Lieferschein/Storno/Gutschrift/…), Nummer, Kunde,
Anschrift (Kopie zum Rechnungszeitpunkt!), Datum, Leistungsdatum, Netto, Brutto, Währung, Storno-Bezug,
Kontostand alt/neu, Mail-Betreff/-Text (selten), Anlage/Änderung.

**Rechnungsposition** → `fres_invoice_item`: Rechnungsnr., Positionsnr., Art (Flugzeit/Lehrer/Landung/
Artikel/manuell), Text 1/2, Menge, Einheit, Einzelpreis, Rabatt, MwSt, Netto/Brutto, Flugnummer,
Kennung, Lehrer, Leistungsdatum, Landeort.

**Zahlungen** → `fres_payment`: Datum, Belegdatum, Kunde, Betrag, Art (Überweisung/bar/…), Buchungstext,
Offener-Posten-Nr. (= Rechnungsnr.), Belegnummer, Kasse.

### 4.3 Wie gut passen die Daten zusammen? (Zählung, lokale DB)

- **Flugzeuge:** alle 24 FSM-Kennzeichen sind in FlyRes vorhanden (mit Präfix `D-`); die 6 aktiven
  stimmen überein. Unbedenklich.
- **Kunden:** Von den **216 seit 2025 aktiven** FSM-Fliegern finden sich **181 per E-Mail** und **10 per
  Name** in FlyRes, **25 gar nicht**. Über alle 1.686 FSM-Kunden: 664 per Mail, 129 per Name, 893 ohne
  Treffer (meist Altkunden, Rundflug-/Gutscheinkunden ohne FlyRes-Konto).
  → Für die Übernahme braucht es eine **Zuordnungsliste** (FSM-Kundennr. ↔ FlyRes-Account), automatisch
  vorbelegt, von dir geprüft. Doppelte FlyRes-Konten (Zusammenführen war bisher zurückgestellt) werden
  dabei sichtbar.
- **Flüge ↔ Buchungen 2025/26:** 4.386 FSM-Flüge: **2.807 haben eine passende FlyRes-Buchung**, 174 nur
  eine stornierte, **1.405 (32 %) keine**. Das Flugbuch darf eine Buchung also nicht voraussetzen.
- **Zeitformat:** FSM speichert Datum und Uhrzeit getrennt (`HH:MM`, Ortszeit) – passt zu FlyRes (Ortszeit,
  docs/zeitzonen.md).

### 4.4 Datenübernahme – Grundsätze

1. Einmaliger Import per Werkzeug (`tools/fsm-import/`), wiederholbar gegen eine Kopie, erst dann Prod.
2. FSM-Schlüssel mitführen (`fsm_kundennr`, `fsm_flugnr`, Rechnungsnummer), damit Rückfragen möglich sind.
3. **Historie:** Flüge und Rechnungen ab 2013 vollständig übernehmen (Umfang: ~36 Tsd. Flüge, 15 Tsd.
   Rechnungen, 105 Tsd. Positionen – unproblematisch). Alte Rechnungen nur lesend, PDFs ins Archiv.
4. **Stichtag-Umstellung:** FSM bis Monatsende, dann offene Flüge/Posten übernehmen und in FlyRes
   weiterarbeiten. Paralleler Betrieb nur zum Vergleich.
5. Kennwörter, Bankdaten ohne Mandat, ungenutzte Felder werden **nicht** übernommen.

## 5. Offene Fragen an Martin

1. ~~Rechnungen in FlyRes?~~ **Entschieden 2026-12-15: Ja, Rechnungen entstehen künftig in FlyRes**
   (siehe Abschnitt 6).
2. **Steuerberater:** Wie bekommt er heute die Daten (Ausdruck, DATEV, Lexware)? FSM hat Lexware-Felder,
   die aber leer sind. *Stand 2026-12-15: offen, Martin klärt das separat.*
3. ~~Info-Flugbuch?~~ **Beantwortet 2026-12-15:** Die Buchhaltung der Flugschule tippt die Bordbücher von
   Hand ab („info" = manuelle Erfassung). FlyRes braucht also zuerst eine **schnelle Erfassungsmaske** für
   die Buchhaltung. **Später** (nicht jetzt): Bordbuchseite fotografieren, Daten erkennen, mit Buchungen und
   Stammdaten vervollständigen und als **Vorschlag zur Prüfung** vorlegen – nichts wird ungeprüft übernommen.
4. **Mahnwesen und offene Posten:** Seit 11/2024 nicht mehr in FSM gepflegt – wo wird das heute gemacht?
5. **Lehrer:** Bleibt der Lehrer im Schulpreis enthalten (Aufschlag 0,63 €/Min.)? Gibt es Lehrer mit
   eigenem Preis?
6. ~~Werkstatt/Shop?~~ **Beantwortet 2026-12-15: Ja**, Mechanikerstunden, Kontrollen und Kartenverkauf
   werden über FlyRes abgerechnet (F6 Artikel + F7 freie Positionen = Muss). Dafür braucht es **Kunden ohne
   FlyRes-Login**: 2025/26 gab es 124 Rechnungskunden ganz ohne Flug (774 Artikel-, 230 Techniker-,
   126 Mechaniker-Positionen), davon sind nur 23 in FlyRes – vermutlich Halter eigener Flugzeuge.
   (Die 25 nicht gefundenen *Flieger* sind dagegen echte Flieger auf Schulflugzeugen, 177 Flüge, alle mit
   Mail-Adresse – vermutlich nur andere Schreibweise/Mail in FlyRes; zwei davon mit über 60 Flügen.)
7. ~~Mandanten?~~ **Beantwortet 2026-12-15:** Alles wird **mandantenfähig** gebaut – jeder Mandant kann
   Flugbuch und Abrechnung nutzen, auch wenn vorerst nur ASW es tut. Folgen:
   - alle neuen Tabellen mit `clientid`, Mandantentrennung wie heute (Tests in tests/Integration);
   - **je Mandant einstellbar:** Absender (Name, Anschrift, Steuernummer/USt-IdNr., Bankverbindung),
     Rechnungsnummernkreis, Rechnungslayout/Logo, Mailtexte, Flugarten, Preise, Artikel, Landegebühren;
   - Abrechnung je Mandant ein-/ausschaltbar (Mandanten ohne Abrechnung sehen nichts davon);
   - FSM-Import nur für ASW.

## 6. Rechnungen in FlyRes – was daraus folgt

Entscheidung Martin 2026-12-15: FlyRes erstellt die Rechnungen selbst; FSM wird für die Abrechnung abgelöst.
Damit gelten für F7–F9 zusätzlich diese Anforderungen (rechtliche Punkte vor dem Bau mit dem Steuerberater
bestätigen):

- **Rechnungsnummer:** fortlaufend und eindeutig, ohne Lücken; Nummernkreis je Jahr wie in FSM
  (250001 …). Weiterzählen ab der letzten FSM-Nummer am Umstellungstag.
- **Unveränderbar (GoBD):** Eine Rechnung wird beim Abschließen festgeschrieben. Danach keine Änderung und
  kein Löschen – Korrektur nur über Storno (Gegenbeleg) und neue Rechnung bzw. Gutschrift. Jede Änderung an
  Entwürfen und jeder Abschluss wird protokolliert (Audit-Log ist vorhanden).
- **Pflichtangaben (§ 14 UStG):** Name/Anschrift Flugschule und Kunde, Steuernummer oder USt-IdNr.,
  Rechnungsdatum, Leistungsdatum, Menge/Art der Leistung, Netto je Steuersatz, Steuersatz und -betrag,
  Brutto. Die Kundenanschrift wird **zum Rechnungszeitpunkt kopiert** (spätere Adressänderung ändert alte
  Rechnungen nicht).
- **E-Rechnung:** An Firmenkunden muss künftig eine strukturierte E-Rechnung gehen (Pflicht zum Versenden
  je nach Umsatz ab 2027/2028); an Privatkunden genügt das PDF. FSM erzeugt schon heute ZUGFeRD – FlyRes
  sollte ZUGFeRD (PDF mit eingebettetem XML) für alle erzeugen, das deckt beides ab.
- **Archiv:** Das erzeugte PDF/XML wird gespeichert und nie neu erzeugt (Aufbewahrungsfrist für
  Rechnungen: 8 Jahre, Stand 2025 – mit Steuerberater prüfen). Das tägliche Backup (docs/backup.md)
  muss das Rechnungsarchiv mit einschließen.
- **Verfahrensdokumentation:** kurze Beschreibung, wie Rechnungen entstehen, geändert/storniert und
  archiviert werden – gehört für die GoBD dazu, als `docs/`-Dokument.
- **Altrechnungen aus FSM:** werden lesend übernommen (Kopf, Positionen, PDF) und bleiben unverändert.
- **Übergang:** Stichtag festlegen (z. B. Monats- oder Jahresanfang); bis dahin rechnet FSM ab, danach nur
  noch FlyRes. Offene Flüge und offene Posten zum Stichtag werden übernommen.

## Anhang: Hinweise

- Der FSM-Ordner enthält vollständige Personendaten (Adressen, Geburtsdaten, Bankdaten, Rechnungs-PDFs)
  und eine Benutzertabelle mit Klartext-Kennwörtern (`fkommuser`). Er liegt unverschlüsselt in Dropbox
  (`htdocs/tmp/fsm`) – nach der Übernahme löschen bzw. verschlüsselt archivieren.
- Analyse-Skripte (dBASE-7-Leser, Füllgrade): lagen im Scratchpad der Sitzung; bei Bedarf als
  `tools/fsm-import/` ins Repo übernehmen.
