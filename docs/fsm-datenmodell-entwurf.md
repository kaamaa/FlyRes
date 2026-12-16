# Datenmodell-Entwurf: Flugbuch und Abrechnung (FSM → FlyRes)

Stand: 2026-12-15 · **Entwurf, nicht abgestimmt, nichts davon ist gebaut.** Grundlage:
`docs/fsm-uebernahme-analyse.md` (Fachkonzept, genutzte FSM-Felder, Antworten von Martin).

## 0. Leitlinien

- **FlyRes ist führend.** Vorhandene Tabellen bleiben, wie sie sind; was fehlt, kommt als neue Tabelle
  dazu. Bestehende Tabellen werden nur erweitert, wo es nicht anders geht.
- **Mandantenfähig:** Jede neue Tabelle hat `clientid` (Fremdschlüssel auf `FRes_client`). Jede Abfrage
  filtert danach, wie heute. Mandantentrennung bekommt eigene Tests.
- **Namen:** neue Tabellen klein mit `fres_`-Präfix und `snake_case`-Spalten (wie `fres_setting`,
  `fres_password_reset`). Primärschlüssel `id INT UNSIGNED AUTO_INCREMENT`.
- **Zeit:** `DATETIME` in Ortszeit (docs/zeitzonen.md), Datum ohne Zeit als `DATE`.
- **Geld:** Beträge `DECIMAL(12,2)`, Einzelpreise `DECIMAL(12,5)` (FSM rechnet mit 5 Nachkommastellen pro
  Minute, z. B. 2,91317 €/Min.), Steuersätze `DECIMAL(5,2)`. Nie `FLOAT`.
- **Unveränderbar:** Abgeschlossene Rechnungen, ihre Positionen und Zahlungen werden nie geändert oder
  gelöscht; Korrektur nur über Gegenbuchung (Storno). Stammdaten mit `is_deleted` (SoftDeletableTrait) wie
  bisher.
- **Protokoll:** jede Tabelle mit `created_at/created_by_user_id/updated_at/updated_by_user_id`;
  wichtige Vorgänge zusätzlich im Audit-Log.
- **Herkunft:** übernommene Datensätze tragen ihren FSM-Schlüssel (`fsm_…`), damit man nachschlagen kann.
- Umsetzung später wie immer: SQL-Skript in `sql/` (DB vor Code), Entity mit `#[ORM\Index]`, Fremdschlüssel
  in `src/Doctrine/SchemaForeignKeys.php`, `schema:validate` muss OK bleiben.

## 1. Überblick

```
FRes_client ─┬─ fres_client_billing (1:1, Absender/Nummernkreis/Texte)
             ├─ fres_customer ──────────── FRes_accounts (optional: Kunde mit Login)
             ├─ fres_flight_type
             ├─ FRes_aircraft ── fres_aircraft_rate (Preise mit „gültig ab")
             │                └─ fres_landing_fee (je Flugplatz)
             ├─ fres_article
             ├─ fres_flight ──── FRes_booking (optional) · fres_customer · FRes_accounts (Lehrer)
             ├─ fres_invoice ─── fres_invoice_item ── fres_flight / fres_article (optional)
             │       └────────── fres_invoice_dispatch (Mailversand)
             ├─ fres_invoice_number (Nummernkreis je Jahr)
             └─ fres_payment ─── fres_invoice (optional)
```

Neu: **12 Tabellen**. Geändert: **1 vorhandene** (`FRes_accounts` +1 Spalte `instructor_code`).

## 2. Kunden

### Entscheidung: eigene Tabelle `fres_customer` statt Felder am Account

Begründung:
- Es gibt **Kunden ohne Login**: 2025/26 ca. 100 Werkstatt-/Shopkunden (Flugzeughalter) und 893 FSM-Altkunden
  ohne FlyRes-Konto. Ein Account ist ein Login (Benutzername, Kennwort, Rolle) – das passt nicht.
- Rechnungsdaten (Adresse, Firma, Steuer-ID, Rabatt) gehören zum **Rechnungsempfänger**, nicht zum Login.
- `FRes_accounts` hat enge Felder (Vorname/Name 30, Mail 50 Zeichen); FSM hat 40/254.
- Ein FlyRes-Account wird **optional** mit genau einem Kunden verknüpft (`account_id`).

**`fres_customer`**

| Spalte | Typ | Bedeutung | aus FSM `piloten` |
|---|---|---|---|
| id | INT | | |
| clientid | INT FK | Mandant | (ASW) |
| account_id | INT FK NULL, UNIQUE je Mandant | Login, falls vorhanden | Zuordnungsliste |
| customer_number | VARCHAR(20) | Kundennummer, eindeutig je Mandant | KUNDENNR |
| salutation | VARCHAR(30) NULL | Anrede | ANREDE |
| title | VARCHAR(40) NULL | Titel | TITEL |
| firstname | VARCHAR(60) NULL | | VORNAME |
| lastname | VARCHAR(80) | Name bzw. Firmenname | NAME |
| company | VARCHAR(128) NULL | Firma/Zusatz | BEZ2 |
| street | VARCHAR(100) NULL | | STRASSE |
| zip | VARCHAR(10) NULL | | PLZ |
| city | VARCHAR(60) NULL | | ORT |
| country | CHAR(2) NULL | ISO-Land | LAND (umschlüsseln) |
| email | VARCHAR(254) NULL | | EADRESSE |
| email2 | VARCHAR(254) NULL | | EADRESSE2 |
| phone_mobile / phone_home / phone_office | VARCHAR(40) NULL | | HANDY1 / TELEFONPRI / TELEFONGES |
| birth_date | DATE NULL | | GEBUTAG |
| birth_place | VARCHAR(60) NULL | | GEBUORT |
| nationality | CHAR(2) NULL | | STAATSANG |
| training_goal | VARCHAR(20) NULL | LAPL/SPL/PPL … | AUSBZUM |
| homebase_icao | CHAR(4) NULL | | HOMEBASE |
| member_since | DATE NULL | Aufnahme | AUFNAHME / ANGELEGT |
| charter_allowed_from | DATE NULL | Charterfreigabe ab | CHARTERVOM |
| billing_name / billing_street / billing_zip / billing_city / billing_country | NULL | abweichende Rechnungsanschrift | RECHNAME, RECHSTR, RECHPLZ, RECHORT, RECHLAND |
| vat_id | VARCHAR(20) NULL | USt-IdNr. (Firmenkunde → E-Rechnung) | USTID |
| discount_pct | DECIMAL(5,2) DEFAULT 0 | Kundenrabatt | RABATT |
| invoice_by_mail | BOOL | Rechnung per Mail | RNGMAIL |
| collective_invoice | BOOL | Sammelrechnung | SAMMEL |
| remark | TEXT NULL | Bemerkung/Hinweis | BEMERKUNG + HINWEIS |
| active | BOOL | | AKTIV / Flug seit 2025 |
| legacy_customer_number | VARCHAR(6) NULL | Herkunft | KUNDENNR |
| + Protokollspalten, is_deleted | | | |

Nicht übernommen: Bankdaten/Mandat (1–2 %, SEPA wird nicht genutzt – bei Bedarf später eigene Tabelle),
Lizenz-/Medical-Datumsfelder (leer; FlyRes-Lizenzen), Messenger, Notfallkontakt, Kennwortfelder.

**Änderung `FRes_accounts`:** `instructor_code VARCHAR(10) NULL` – Lehrerkürzel wie in FSM (`LEHRER`),
für Erfassung und Rechnungstext. (Lehrer sind Accounts mit Funktion Fluglehrer; die FSM-Tabelle `lehrer`
wird über Name/Kürzel zugeordnet, keine eigene Tabelle.)

## 3. Flugzeuge, Flugarten, Preise

**`fres_flight_type`** – Flugart je Mandant (FlyRes-`FRes_flightPurpose` ist global und dient der
Buchung; die Flugart der Abrechnung braucht Mandantenbezug und Preisregel)

| Spalte | Typ | Bedeutung | aus FSM `flugart` |
|---|---|---|---|
| id, clientid | | | |
| code | VARCHAR(4) | Kürzel | FLUGART (A, S, C, W, R, P) |
| name | VARCHAR(60) | | FLUGNAME |
| rate_kind | ENUM('school','charter','none') | welcher Preis gilt | SCHULCHART (S/C/G) |
| solo | BOOL | Alleinflug (kein Lehrer) | SOLO |
| no_landing_fee | BOOL | | NOLANDEGEB |
| flight_purpose_id | INT FK NULL | Vorbelegung aus der Buchung | Zuordnung |
| active, sort | | | |

**`fres_aircraft_rate`** – Preis pro Minute mit Gültigkeit (Preisänderungen dürfen alte Flüge nicht
verändern; FSM überschreibt den Preis einfach)

| Spalte | Typ | Bedeutung | aus FSM `lfz` |
|---|---|---|---|
| id, clientid | | | |
| aircraft_id | INT FK | | KENNUNG → FRes_aircraft.kennung (`D-` + Kennung) |
| valid_from | DATE | gültig ab | (Übernahme: 2013-01-01 bzw. aus Rechnungen ableiten) |
| charter_price_min | DECIMAL(12,5) | netto €/Min. | CHARTER1 |
| school_price_min | DECIMAL(12,5) | netto €/Min. (inkl. Lehrer) | PREIS1 |
| vat_rate | DECIMAL(5,2) | | 19,00 |
| billing_basis | ENUM('flight','block') | Flug- oder Blockzeit | FLUGORBLOCK / BLOCKPREIS |
| minimum_minutes | SMALLINT NULL | | MINDESTZEIT (leer) |

Weitere Flugzeug-Stammdaten aus FSM (MTOW, Baujahr, Werknummer, Halter, Wartungsintervalle) sind für die
Abrechnung nicht nötig → **später**, ggf. als `fres_aircraft_info`.

**`fres_landing_fee`**

| Spalte | Typ | Bedeutung | aus FSM `ldgneu` |
|---|---|---|---|
| id, clientid | | | |
| aircraft_id | INT FK | | KENNUNG |
| airport_icao | CHAR(4) | Flugplatz | ICAO |
| rate_kind | ENUM('school','charter') | | LDGTYP (ST/CT) |
| price | DECIMAL(12,2) | je Landung | PREIS1 |
| price_is_gross | BOOL | Landegebühr brutto/netto (FSM: prüfen) | |
| vat_rate | DECIMAL(5,2) | | |
| valid_from | DATE | | |

Flugplätze als ICAO-Code (Text), nicht als Fremdschlüssel auf `FRes_airfield` – das ist global und kennt
nur wenige Plätze; `tools_airports` liefert den Namen.

## 4. Flugbuch

**`fres_flight`** – ein tatsächlich durchgeführter Flug (Grundlage der Abrechnung)

| Spalte | Typ | Bedeutung | aus FSM `flugbuch` |
|---|---|---|---|
| id, clientid | | | |
| booking_id | INT FK NULL | zugehörige Reservierung (32 % der Flüge haben keine) | Abgleich Kennung+Zeit |
| aircraft_id | INT FK | | KENNUNG |
| customer_id | INT FK | Pilot / Rechnungsempfänger | KUNDENNR |
| instructor_account_id | INT FK NULL | Lehrer | LEHRER (Kürzel) |
| flight_type_id | INT FK | | FLUGART |
| flight_date | DATE | | DATUM |
| offblock_at / onblock_at | DATETIME | | DATUM + OFFBLOCK / ONBLOCK |
| takeoff_at / landing_at | DATETIME | | DATUM + STARTZEIT / LANDEZEIT |
| flight_minutes | SMALLINT | | FZ / FLUGDAUER |
| block_minutes | SMALLINT | | BZ |
| instructor_minutes | SMALLINT NULL | | aus Lehrerart/Flugzeit |
| departure_icao / arrival_icao | CHAR(4) | | STARTNACH / LANDUNGAUS |
| landings | SMALLINT | | LANDUNGEN |
| landing_rate_kind | ENUM('school','charter','none') | | LDGTYP |
| remark | VARCHAR(255) NULL | | BEMERKUNG |
| status | ENUM('erfasst','landegebuehr_ausstehend','geprueft','abgerechnet','gesperrt') | | RECHARTS (offen/vorläufig/gedruckt/blockiert) |
| invoice_id | INT FK NULL | Rechnung, auf der der Flug steht | RECHNUNGNR → fres_invoice |
| source | ENUM('manuell','fsm','foto') | | QUELLE (info/ASW → fsm) |
| fsm_flight_number | INT NULL | | FLUGNR |
| + Protokollspalten, is_deleted (nur solange nicht abgerechnet) | | | DATUMEINTR, ZEITEINTR, USERID … |

Nicht übernommen (in FSM leer): Zähler, Tanken, Passagiere, Schlepp, Preise am Flug, 60 weitere Felder.

**Änderung `FRes_booking`:** keine neue Spalte nötig, wenn die Verbindung nur in `fres_flight.booking_id`
steht. Der Status „geflogen" (Entscheidung 2026-12-13) ergibt sich daraus. *(Vorschlag; Alternative:
`flown_at` an der Buchung für schnelle Abfragen.)*

**Späte Erfassung (Martin 2026-12-15):** Flüge werden oft erst 2–3 Monate nach dem Flug erfasst, weil die
Landegebühr-Rechnungen fremder Plätze abgewartet werden. Deshalb: Flug darf ohne endgültige Landegebühr
erfasst werden (Status „Landegebühr ausstehend", Flug wird dann noch nicht abgerechnet); Preis gilt nach
**Flugdatum**, nicht nach Erfassungsdatum (`fres_aircraft_rate.valid_from` wird gegen `flight_date` geprüft).

**Rollzeit-Zuschlag / Blockzeit (Martin 2026-12-16, aus FSM nachgerechnet):** Abgerechnet wird nicht die
Flugzeit aus dem Bordbuch (Start → Landung), sondern die **Blockzeit**: Flugzeit + Rollzeit.
- FSM rechnet sie aus: **Offblock = Start − 3 Min., Onblock = Landung + 2 Min.** → +5 Min. je Flug (2025/26
  bei 84 % der Flüge). Bis 2021 waren es +3 Min. – der Zuschlag hat sich also geändert → mit „gültig ab".
- **Direkter Weiterflug** (gleicher Pilot, gleiches Flugzeug, Start am Landeplatz des Vorflugs, Pause
  höchstens 5 Min.): meist **kein** Zuschlag vor dem Start, nur +2 Min. (437 Flüge). Nicht ganz einheitlich
  (112 ähnliche Fälle haben doch +3) → FlyRes schlägt es vor, die Buchhaltung kann es ändern.
- 2026 gibt es zusätzlich 88 Flüge mit +7 Min. (5 vor dem Start). Auswertung 2026-12-16: **kein** Muster bei
  Flugzeug, Pilot, Lehrer, Flugart oder Platz (Verteilung wie bei allen Flügen). Das Muster ist **zeitlich**:
  **alle** Novemberflüge 2026 (erfasst am 22.11. und 10.12.) haben +5/+2, alle Oktoberflüge (erfasst bis
  05.11.) noch +3/+2; dazu je ein Einzelfall im Juli und September. → In FSM wurde zwischen 05.11. und
  22.11.2026 offenbar die Einstellung für den Rollzuschlag geändert. Ob gewollt, klärt Martin mit der
  Buchhaltung (68 dieser Flüge sind schon abgerechnet). Für FlyRes bestätigt das: Rollzeit-Regel mit
  „gültig ab".
- Flugzeug- **und Lehrerminuten** auf der Rechnung = Blockzeit (Briefing zählt nicht).

Umsetzung: `fres_taxi_rule` (clientid, valid_from, minutes_before, minutes_after, optional airport_icao /
aircraft_id für Ausnahmen); am Flug `continued_without_shutdown` (BOOL, vorgeschlagen, änderbar).
`offblock_at/onblock_at` werden daraus berechnet, bleiben aber von Hand überschreibbar; `billing_basis` in
`fres_aircraft_rate` = 'block'.

Ausbaustufe „Bordbuch fotografieren": erzeugt `fres_flight` mit `source='foto'`, `status='erfasst'`,
die Buchhaltung prüft → `geprueft`. Dafür keine weitere Tabelle nötig (Bild als Datei mit Verweis).

## 5. Artikel

**`fres_article`** (aus FSM `gebuehr`, 142 Einträge)

| Spalte | Typ | Bedeutung | aus FSM |
|---|---|---|---|
| id, clientid | | | |
| code | VARCHAR(25) | Kürzel/Artikelnr. | GEBKURZ |
| name | VARCHAR(80) | | GEBNAME |
| name2 | VARCHAR(80) NULL | Zusatztext | GEBNAME2 |
| unit | VARCHAR(10) | Stück, Liter, Std. … | ME |
| price_net | DECIMAL(12,5) | | PREIS |
| vat_rate | DECIMAL(5,2) | | MWST |
| group_name | VARCHAR(40) NULL | Wartung, Shop … | GRUPPE / artikelgr |
| active | BOOL | | |

## 6. Rechnungen

**`fres_client_billing`** – Einstellungen je Mandant (1 Zeile je Mandant)

| Spalte | Bedeutung |
|---|---|
| clientid (PK, FK) | |
| enabled | Abrechnung für diesen Mandanten an/aus |
| sender_name, sender_street, sender_zip, sender_city, sender_country | Absender |
| tax_number, vat_id | Steuernummer, USt-IdNr. |
| iban, bic, bank_name | Bankverbindung für den Rechnungstext |
| payment_terms_days | Zahlungsziel |
| number_format | z. B. `{yy}{nnnn}` → 250001 |
| footer_text, mail_subject, mail_body | Texte |
| logo_path | |

**`fres_invoice_number`** – Nummernkreis, lückenlos (Vergabe in einer Transaktion mit Zeilensperre)

| Spalte | Bedeutung |
|---|---|
| clientid, year (PK) | |
| last_number | zuletzt vergebene Nummer |

**`fres_invoice`** (aus FSM `rechkopf`, 15.452)

| Spalte | Typ | Bedeutung | aus FSM |
|---|---|---|---|
| id, clientid | | | |
| type | ENUM('rechnung','gutschrift','storno','lieferschein') | | ART (R, G, T, L …) |
| status | ENUM('entwurf','abgeschlossen') | ab „abgeschlossen" unveränderbar | |
| number | VARCHAR(20) NULL | erst beim Abschließen vergeben, eindeutig je Mandant | NR |
| customer_id | INT FK | | KUNDE |
| addr_salutation, addr_name, addr_name2, addr_street, addr_zip, addr_city, addr_country | | **Kopie** der Anschrift beim Abschließen | ANREDE, BEZ1, BEZ2, STRASSE, PLZ, ORT, LAND |
| customer_vat_id | VARCHAR(20) NULL | Kopie | |
| invoice_date | DATE | | DATUM |
| service_date_from / service_date_to | DATE | Leistungszeitraum | LSDATUM / aus Positionen |
| net_total, vat_total, gross_total | DECIMAL(12,2) | | NETTOSUMME, BRUTTOSUMME |
| currency | CHAR(3) | EUR | WAEHRUNG |
| cancels_invoice_id | INT FK NULL | Storno bezieht sich auf | STORNOFUER |
| subject / intro_text | NULL | | SUBJECT, BEZEICHNUNG |
| pdf_path, xml_path, document_sha256 | | archivierte Dateien + Prüfsumme | RECHNUNGSARCHIV / OUTBOUND |
| finalized_at, finalized_by_user_id | | | ANGELEGTAM … |
| fsm_number | VARCHAR(8) NULL | | NR |
| + Protokollspalten | | | |

**`fres_invoice_item`** (aus FSM `rechposi`, 104.560)

| Spalte | Typ | Bedeutung | aus FSM |
|---|---|---|---|
| id, invoice_id (FK), position | | | NR, POSNR |
| kind | ENUM('flugzeit','lehrer','landung','artikel','frei') | | PA (F1, FT, LD, MA/AT/TE/ET) |
| text1, text2 | VARCHAR(140) | | ARTIKEL1, ARTIKEL2 / POSITION12 |
| quantity | DECIMAL(12,3) | | MENGE |
| unit | VARCHAR(10) | Min., Ldg., Stück | EINHEIT |
| unit_price_net | DECIMAL(12,5) | | EP |
| discount_pct | DECIMAL(5,2) | | RABATT |
| vat_rate | DECIMAL(5,2) | | MWST |
| net_amount, vat_amount, gross_amount | DECIMAL(12,2) | | GP, GPB |
| flight_id | INT FK NULL | | FLUGNR |
| article_id | INT FK NULL | | GEBKURZ |
| aircraft_id | INT FK NULL | | KENNUNG |
| instructor_code | VARCHAR(10) NULL | Kopie für den Text | LEHRER |
| service_date | DATE NULL | | LEISTUNGSDATUM |
| airport_icao | CHAR(4) NULL | bei Landungen | LANDUNGAUS |

Umsatzsteuer je Steuersatz wird aus den (unveränderlichen) Positionen berechnet; keine eigene Tabelle.

**`fres_invoice_dispatch`** – Versandprotokoll (aus FSM `email`, 9.784)

| Spalte | Bedeutung |
|---|---|
| id, clientid, invoice_id | |
| sent_at, to_address, cc_address | |
| status, error | gesendet / Fehler |

## 7. Zahlungen

**`fres_payment`** (aus FSM `hptbuch`, nur Zahlungsbuchungen ZE*/ZA*; die automatischen
„Rechnungsausgang"-Buchungen RA1 ergeben sich aus der Rechnung)

| Spalte | Typ | Bedeutung | aus FSM |
|---|---|---|---|
| id, clientid | | | |
| customer_id | INT FK | | KNR |
| invoice_id | INT FK NULL | zugeordnete Rechnung | OPNR |
| payment_date | DATE | | Belegdatum |
| amount | DECIMAL(12,2) | positiv = Eingang | Brutto (+ DK) |
| method | ENUM('ueberweisung','bar','lastschrift','scheck','verrechnung','vortrag') | | Art (ZEU, ZEB, ZEL …) |
| cash_register | VARCHAR(10) NULL | Haupt-/Handkasse | KASSE |
| text | VARCHAR(80) | | BuText |
| reference | VARCHAR(40) NULL | Beleg-/Kontoauszugsnr. | BelegNr |
| reverses_payment_id | INT FK NULL | Korrektur durch Gegenbuchung | STORNOFUER |
| + Protokollspalten | | | |

Offene Posten = Rechnungen minus zugeordnete Zahlungen (berechnet, keine eigene Tabelle). Mahnungen
(nur 2024 genutzt) → später, eigene Tabelle `fres_dunning`.

## 8. Datenmengen beim Import (ASW)

| Tabelle | Datensätze |
|---|---|
| fres_customer | ~1.690 (davon ~800 mit FlyRes-Account verknüpfbar) |
| fres_flight | ~36.300 |
| fres_invoice / _item | ~15.450 / ~104.600 |
| fres_payment | ~13.000 (Zahlungsbuchungen aus hptbuch) |
| fres_invoice_dispatch | ~9.800 |
| fres_article, fres_landing_fee, fres_aircraft_rate, fres_flight_type | 142 / 781 / ~24 / 6 |

Unproblematisch für MySQL; das Rechnungsarchiv (1,8 GB PDF) gehört nicht in die Datenbank, sondern in einen
Dateiordner, der ins Backup kommt.

## 9. Entscheidungen (Stand 2026-12-15)

| # | Frage | Stand |
|---|---|---|
| 1 | Eigene Kundentabelle oder Accounts erweitern | **Accounts erweitern** (Martin 2026-12-15) – mit Zugangsart pilot/portal/keiner; doppelte Accounts vorher zusammenführen (10.1) |
| 2 | Preise mit Gültigkeitsdatum | **ja** – zusätzlich Preishistorie für alle Produkte aus den Altrechnungen (10.2) |
| 3 | Lehrer im Schulpreis oder getrennt | **getrennt** (vorläufig; Martin klärt mit Petra und Andreas) (10.3) |
| 4 | Landegebühren | **komplexes Regelmodell**, Ergebnis immer prüfbar (10.4) |
| 5 | Altdaten | **alle** Flüge und Rechnungen übernehmen |
| 6 | Verbindung Buchung ↔ Flug nur am Flug | **ja** – eine Buchung kann **mehrere Flüge** haben (Zwischenlandungen), ein Flug höchstens eine Buchung oder keine (10.6) |
| 7 | Rechnungsportal | **neu: ja** – jeder Kunde sieht seine Rechnungen in FlyRes (10.5) |
| 8 | Kontostand (Saldo/Guthaben) | **neu** – Kundenkonto wie in FSM, Herleitung in 10.7 |

## 10. Ergänzungen nach Rückmeldung 2026-12-15

### 10.1 Kunden: eigene Tabelle oder Accounts erweitern?

| | A: eigene Tabelle `fres_customer` | B: `FRes_accounts` erweitern |
|---|---|---|
| Ein Ort für eine Person | nein – Account und Kunde getrennt, müssen verknüpft und abgeglichen werden (Mail/Adresse doppelt) | **ja** – eine Person, ein Datensatz |
| Rechnungsportal | Kunde braucht trotzdem einen Login → also doch einen Account | **passt direkt**: jeder Rechnungsempfänger hat einen Account |
| Kunden ohne Flugbetrieb (Halter, Werkstatt) | einfach | Account mit Zugangsart „nur Rechnungsportal" |
| Firmen als Kunde | einfach | Feld Firma + Ansprechpartner am Account |
| Risiko für das Buchungssystem | keins – Accounts bleiben unverändert | mittel – überall, wo Accounts als Piloten gelistet werden (Buchung, Lehrerwahl, Mails, Lizenzen), müssen Portal-Kunden ausgefiltert werden |
| Doppelte Accounts | stören weniger | **müssen vorher zusammengeführt werden** (bisher zurückgestellt) |
| Feldlängen | neu festlegbar | Vorname/Name 30 → 60/80, Mail 50 → 254 erweitern |

**Empfehlung jetzt: B (Accounts erweitern)** – vor allem wegen des Rechnungsportals: Wer eine Rechnung
bekommt, soll sie im Portal sehen, braucht also ohnehin einen Account. Dann ist eine zweite Tabelle nur
doppelte Pflege. Neues Feld **Zugangsart**: `pilot` (wie heute) · `portal` (nur Rechnungen ansehen, nicht
buchbar) · `keiner` (Altkunde, kein Login). Die Kundenfelder aus Abschnitt 2 kommen dann als Spalten an
`FRes_accounts` (bzw. als 1:1-Tabelle `fres_account_billing`, falls die Accounts-Tabelle schlank bleiben
soll – technisch, für dich unsichtbar). Voraussetzung: doppelte Accounts zusammenführen.

### 10.2 Preise mit Gültigkeit, Preisgruppen und Preishistorie

Alle Preise bekommen „gültig ab"; nichts wird überschrieben. Dazu **Preisgruppen** je Mandant (z. B.
Standard, Fluglehrer, Halter/Sonderpreis) – Fluglehrer chartern günstiger.

- `fres_price_group` (clientid, name, sort) · Account bekommt `price_group_id`.
- `fres_aircraft_rate` erhält `price_group_id NULL` (leer = Standard) und `kind`
  ENUM('charter','school') – je Flugzeug, Preisgruppe, Art und Datum ein Preis.
- `fres_article_price` (article_id, price_group_id NULL, valid_from, price_net, vat_rate) – der Preis
  steht nicht mehr direkt am Artikel.
- Landegebühren haben ihre Gültigkeit im Regelmodell (10.4).

**Preishistorie aus den Altrechnungen** (Auswertung `rechposi` 2013–2026):
- **Flugzeuge:** 201 Preisstufen erkennbar. Preiserhöhungen meist im April, z. B. D-EREC Ausbildung
  2,381 → 2,521 (05/2021) → 2,591 (2022) → 2,703 (04/2024) → 2,913 €/Min. netto (03/2026).
- **Sonderpreise:** einzelne Kunden zahlen deutlich weniger (z. B. 1,2605 €/Min. auf D-EASH, 1,3305 auf
  D-MHMI) – das sind die Preisgruppen. Die in FSM als Lehrer markierten Kunden zahlten 2026 beim Chartern
  den normalen Preis; der Lehrerpreis ist in den FSM-Daten also nicht sauber erkennbar → beim Import mit
  dir festlegen.
- **Artikel:** Rechnungspositionen sind meist **Freitext** (10.164 verschiedene Texte). 189 Artikel mit
  mindestens 5 Verkäufen haben eine erkennbare Preisänderung, z. B. Mechaniker 29 → 35 → 39 → 45 → 49 €/h,
  Techniker 55 → 59 → 65 → 69 €/h.
- Vorgehen beim Import: Werkzeug schlägt die Preisstufen je Flugzeug/Artikel vor (Zeitraum, Preis, Anzahl
  Verkäufe), du bestätigst oder korrigierst; Einzelfälle unter 5 Verkäufen werden nicht als Preis angelegt.

### 10.3 Lehrer getrennt abrechnen (vorläufig)

- `fres_instructor_rate` (clientid, instructor_account_id NULL = alle Lehrer, flight_type_id NULL,
  valid_from, price_per_min, vat_rate).
- Schulflug = Flugzeug (eigener Schulpreis oder Charterpreis) + Lehrerminuten × Lehrerpreis als eigene
  Rechnungsposition (heute steht die Position schon da, nur mit 0 €).
- Offen bis zur Klärung mit Petra und Andreas: Lehrerpreis einheitlich oder je Lehrer? Flugzeug im
  Schulflug zum Charterpreis? Lehrerzeit = Flugzeit oder eigene Zeit (Briefing)?

### 10.4 Landegebühren: Regelmodell

Die Gebühr hängt ab von Flugplatz, Flugzeug (Gewicht/MTOW, Lärmschutzklasse), Schule oder Charter,
Wochentag/Wochenende und Tageszeit. Statt einer festen Tabelle deshalb **Regeln**:

`fres_landing_fee_rule`: clientid, airport_icao, aircraft_id NULL, mtow_from/mtow_to NULL,
noise_class NULL, rate_kind ('school','charter',NULL = beide), weekdays (Mo–So als Liste), time_from /
time_to NULL, valid_from / valid_to, price, price_basis ('netto','brutto'), vat_rate, remark.
Dazu am Flugzeug: `mtow_kg`, `noise_class`.

- Es gilt die **spezifischste** passende Regel (konkretes Flugzeug vor Gewichtsklasse vor „alle").
- Das Ergebnis ist ein **Vorschlag**: Position wird als „Landegebühr geprüft: nein" angelegt, die
  Buchhaltung kann den Betrag vor dem Abschließen ändern; jede Änderung wird protokolliert.
- Keine Regel gefunden → Position mit 0 € und deutlichem Hinweis, Rechnung lässt sich so nicht abschließen.

FSM-Befund (Landungen 2026): Die FSM-Tabelle ist **netto** (261 Positionen = Tabellenpreis netto, nur 7
passen zu brutto), aber **330 Positionen weichen ab** und 52 Plätze fehlen in der Tabelle – die Buchhaltung
korrigiert also heute schon von Hand. Bestätigt den Ansatz „Regel + Prüfung". FSM kennt nur
Wochentag/Wochenende; die Felder für Tageszeit, Lärmschutz und Festpreis sind dort leer.

### 10.5 Rechnungsportal

Jeder Kunde sieht in FlyRes (Web und iPhone-App) **seine** Rechnungen: Liste, PDF/E-Rechnung
herunterladen, Status offen/bezahlt, Kontostand. Neue Rechnung → Mail mit Hinweis und Link (Anhang
optional, je Kunde einstellbar) statt Rechnung im Anhang.

- `fres_invoice_dispatch` bekommt `channel` ('mail','portal') und die Tabelle `fres_invoice_access`
  (invoice_id, account_id, viewed_at, downloaded_at) – Nachweis, dass die Rechnung bereitgestellt und
  abgerufen wurde.
- Zugriff nur auf eigene Rechnungen (Mandant + Account), eigene Tests wie bei der Mandantentrennung.
- Mit Steuerberater klären: Reicht die Bereitstellung im Portal als Zugang der Rechnung (bei E-Rechnungen
  an Firmen muss der Empfänger zustimmen)?

### 10.6 Erklärung zu Punkt 6 (Buchung ↔ Flug)

Eine Reservierung (Buchung) und ein tatsächlicher Flug sind zwei Dinge: Man reserviert 10–12 Uhr, fliegt
aber 10:20–11:35 – oder fliegt ohne Reservierung (heute bei einem Drittel der Flüge). Die Frage war nur,
**wo** die Verbindung gespeichert wird: am Flug („dieser Flug gehört zu Buchung 4711") oder zusätzlich an
der Buchung. Empfehlung: nur am Flug. Die Buchung zeigt trotzdem „geflogen" an, weil FlyRes nachsieht,
ob es einen Flug zu ihr gibt. Für dich ändert sich dadurch nichts – es ist eine technische Detailfrage.

Ergänzung Martin: Eine Reservierung kann in **mehrere Flüge** zerfallen (Zwischenlandungen), und manche
fliegen ohne Reservierung. Genau das deckt „Verbindung am Flug" ab: mehrere Flüge zeigen auf dieselbe
Buchung, ein Flug ohne Buchung zeigt auf keine. Bei der Erfassung schlägt FlyRes die passende Buchung vor
(gleiches Flugzeug, Zeit überschneidet sich, gleicher Pilot) – zuordnen oder „ohne Buchung" wählen.

### 10.7 Kontostand (Saldo, Guthaben)

**So macht es FSM** (nachgerechnet am Hauptbuch `hptbuch`): Jeder Kunde hat ein **Kundenkonto
(Kontokorrent)**. Der Kontostand ist kein gespeichertes Feld (`piloten.KONTOSTAND` ist leer), sondern
ergibt sich aus den Buchungen:

    Kontostand = Saldovortrag 2015 (VDE) + Zahlungseingänge (ZEU Überweisung, ZEB bar)
                 − Rechnungen (RA1, Stornos/Gutschriften negativ)

Probe an einem Kundenkonto: Das Ergebnis stimmt mit dem in FSM angezeigten Kontostand überein. Auf jeder
Rechnung druckt FSM „Kontostand alt/neu" (`rechkopf.KONTOALT/KontoNeu`).

Bestand (ASW): 1.246 Kunden mit Buchungen, davon 122 mit Guthaben, 81 mit offenem Betrag, der Rest
ausgeglichen. Viele Kunden zahlen also **im Voraus** ein, und Rechnungen werden mit dem Guthaben
verrechnet – Zahlungen sind nur bei gut der Hälfte einer bestimmten Rechnung zugeordnet. Das ist ein
**Konto-Modell**, kein reines Offene-Posten-Modell.

Nicht im Kontostand enthalten: geflogene, aber noch nicht abgerechnete Flüge (Status offen/blockiert) und
**vorläufige Rechnungen** (163 Belege mit `@`-Nummer, ohne Summe im Kopf, nicht im Hauptbuch).

**Umsetzung in FlyRes:**
- Kontostand wird wie in FSM **berechnet**: Saldovortrag + Zahlungen − abgeschlossene Rechnungen
  (+ Gutschriften/Stornos). Kein gespeichertes Saldofeld, das auseinanderlaufen kann.
- `fres_payment.method` bekommt zusätzlich `'vortrag'` (Anfangsbestand); `invoice_id` bleibt optional –
  eine Zahlung muss keiner Rechnung zugeordnet sein (Vorauszahlung).
- **Kontoauszug** je Kunde (Datum, Vorgang, Betrag, laufender Saldo) für Buchhaltung und Portal.
- Zusätzlich angezeigt: „noch nicht abgerechnet: X Flüge, ca. Y €" (Vorschau mit aktuellen Preisen), damit
  ein Guthaben nicht größer wirkt, als es ist. **Nur als Schätzung** (Martin 2026-12-15): Flüge werden oft
  erst **2–3 Monate später** erfasst, weil die Rechnungen der Landegebühren (fremde Plätze) abgewartet
  werden. Die Schätzung stützt sich deshalb auf vergangene, nicht stornierte **Buchungen** ohne erfassten
  Flug (Buchungsdauer × Preis) und wird deutlich als „voraussichtlich" gekennzeichnet.
- Auf der Rechnung: Kontostand vor und nach der Rechnung, „durch Guthaben gedeckt" bzw. Zahlbetrag.
- Optional später: Warnung beim Buchen, wenn der Kontostand unter einer Grenze liegt.

**Datenherkunft beim Import:** Rechnungsbuchungen RA1 → `fres_invoice` (Beträge aus `rechkopf`),
Zahlungsbuchungen ZE* → `fres_payment`, Saldovortrag VDE 2015 → `fres_payment` mit `method='vortrag'`.
**Abnahmetest:** Für jeden Kunden muss der in FlyRes berechnete Kontostand auf den Cent dem FSM-Stand am
Stichtag entsprechen. Vorläufige Belege und offene Flüge werden als offene Flüge übernommen, nicht als
Rechnung.
