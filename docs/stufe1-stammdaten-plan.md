# Stufe 1: Stammdaten für die Abrechnung – Umsetzungsplan

Stand: 2026-12-16 · **zur Abstimmung** · Grundlage: `docs/abrechnung-gesamtdesign.md`, Tabellen im Detail
`docs/fsm-datenmodell-entwurf.md`.

Ziel (Martin 2026-12-16): **Erst die Stammdaten**, damit die Daten da sind; Abläufe (Flugbuch,
Rechnungen) danach. Datenbankänderungen gehören dazu. Die neuen Funktionen sehen vorerst **nur
System-Admins**. Personendaten-Sichtbarkeit wird vorerst nicht gesondert geregelt.

---

## 1. Rechte

- Neues Recht **`BILLING`**, geprüft über einen Voter (`BillingVoter`): erlaubt, wenn
  1. die Abrechnung für den Mandanten eingeschaltet ist (`fres_client_billing.enabled`) **und**
  2. der Nutzer **System-Admin** ist (Global-Admin erbt das).
- Später kann man das Recht zusätzlich einzelnen Konten geben (Rolle `ROLE_BILLING`, z. B. Buchhaltung),
  ohne Seiten oder Controller anzufassen – es ändert sich nur der Voter.
- Menüpunkt **„Abrechnung"** erscheint nur, wenn `is_granted('BILLING')`; alle Seiten und Aktionen prüfen
  dasselbe serverseitig. Für alle anderen bleibt FlyRes unverändert.

## 2. Datenbank (ein SQL-Skript, vor dem Code)

Alle neuen Tabellen: `clientid` (Mandant, FK), `created_at/by`, `updated_at/by`; **Preise werden nie
überschrieben**, sondern bekommen eine neue Zeile mit `valid_from` (gültig bis = Tag vor dem nächsten
`valid_from`). Geld als `DECIMAL`, Preise pro Minute mit 5 Nachkommastellen wie in FSM, alle **netto**.

| Tabelle | Inhalt | Wichtigste Spalten |
|---|---|---|
| `fres_client_billing` | Abrechnung je Mandant | `enabled`, Absender (Name, Anschrift, USt-IdNr., Steuernr., Bank/IBAN/BIC), Zahlungsziel, Nummernformat, Fußtext, Standard-MwSt |
| `fres_price_group` | Preisgruppen | `name`, `sort`, `is_default` (z. B. Standard, Fluglehrer, Sonderpreis) |
| `fres_flight_type` | Flugarten | `code` (A, S, C, R, W …), `name`, `rate_kind` (charter/school/none), `with_instructor`, `no_landing_fee`, `flight_purpose_id` (Vorbelegung aus Reservierung) |
| `fres_aircraft_rate` | Flugzeugpreise | `aircraft_id`, `price_group_id` (leer = Standard), `rate_kind` (charter/school), `valid_from`, `price_per_min`, `vat_rate`, `billing_basis` (block/flight) |
| `fres_instructor_rate` | Lehrerpreise | `instructor_account_id` (leer = alle), `valid_from`, `price_per_min`, `vat_rate` |
| `fres_taxi_rule` | Rollzeit-Zuschlag | `valid_from`, `minutes_before`, `minutes_after`, optional `airport_icao`, `aircraft_id` |
| `fres_landing_fee_rule` | Landegebühr-Regeln | `airport_icao`, optional `aircraft_id` / `mtow_from`–`mtow_to` / `noise_class`, `rate_kind` (school/charter/beide), `weekdays`, `time_from`–`time_to`, `valid_from`, `valid_to`, `price`, `price_basis` (netto/brutto), `vat_rate`, `remark` |
| `fres_article` | Artikel | `code`, `name`, `unit`, `group_name`, `active` |
| `fres_article_price` | Artikelpreise | `article_id`, `price_group_id` (leer = Standard), `valid_from`, `price_net`, `vat_rate` |
| `fres_account_billing` | Kundendaten je Konto (1:1, technisch getrennt, damit das Login-Konto schlank bleibt) | `account_id` (PK), `customer_number`, `access_type` (pilot/portal/keiner), Anrede, Titel, Firma, Straße, PLZ, Ort, Land, Geburtsdatum/-ort, `vat_id`, `price_group_id`, `discount_pct`, `invoice_by_mail`, `collective_invoice`, `remark`, `legacy_customer_number` |

Änderungen an bestehenden Tabellen:

| Tabelle | Änderung |
|---|---|
| `FRes_accounts` | `firstname` 30 → 60, `lastname` 30 → 80, `email` 50 → 254 (FSM-Daten sind länger) |
| `FRes_aircraft` | `mtow_kg`, `noise_class` (für Landegebühr-Regeln) |

Wird **nicht** in Stufe 1 angelegt (kommt mit den Abläufen): Flüge, Rechnungen, Nummernkreis, Zahlungen,
Portal-Protokoll.

Ablauf wie immer: SQL-Skript in `sql/` → lokal ausführen → Mapping (`#[ORM\Index]`, Fremdschlüssel in
`SchemaForeignKeys`) → `doctrine:schema:validate` OK → Tests. Produktion erst nach deiner Freigabe, Backup
und Vergleichslauf. Das Skript fügt **nur hinzu bzw. verlängert** – bestehende Daten ändern sich nicht.

## 3. Oberfläche (modernes Web, nur mit Recht `BILLING`)

Neuer Menüpunkt **Abrechnung → Stammdaten**, eine Seite mit Karteireitern (Design nach
`docs/modern-design.md`):

| Reiter | Inhalt |
|---|---|
| **Einstellungen** | Abrechnung an/aus, Absender, Bank, Zahlungsziel, Fußtext |
| **Flugzeuge** | je Flugzeug aktueller Charter-/Schulpreis je Preisgruppe, darunter Historie; „Neuer Preis ab …"; MTOW, Lärmschutzklasse |
| **Lehrer** | Lehrerpreis (alle / je Lehrer) mit Historie |
| **Rollzeit** | Minuten vor Start / nach Landung mit „gültig ab", Ausnahmen je Platz/Flugzeug |
| **Landegebühren** | Regeln je Platz, Filter nach Platz; Testfeld „Was kostet eine Landung in EDFZ mit D-EREC am Samstag 14 Uhr?" |
| **Artikel** | Artikel mit Preisen je Preisgruppe und Historie, Filter nach Gruppe, aktiv/inaktiv |
| **Flugarten** | Liste, Zuordnung zum Flugzweck der Reservierung |
| **Preisgruppen** | anlegen, umbenennen, sortieren |
| **Kunden** | Kundendaten am Konto: Kundennummer, Zugangsart, Anschrift, Preisgruppe, Rabatt, Sammelrechnung, Rechnung per Mail – über die Nutzerverwaltung bzw. eine eigene Liste |

Ein Dienst **`PriceCatalog`** beantwortet „welcher Preis gilt am Tag X für Y" (Flugzeug, Lehrer, Rollzeit,
Landegebühr, Artikel) – alle späteren Abläufe nutzen ihn. Dazu Unit-Tests mit FSM-Beispielen.

## 4. Datenübernahme aus FSM (nur ASW)

Werkzeug: Konsolenbefehl `app:altsystem:stammdaten` (`src/Command/FsmMasterDataCommand.php`, Logik in `src/Legacy/`;
liest die dBASE-Dateien direkt, wiederholbar, erst lokal, dann Prod). Umgesetzt 2026-12-16 – Abweichungen zum Plan:
- Flugzeugpreise nur für **aktive** FlyRes-Flugzeuge; inaktive stehen im Bericht als Hinweis.
- Preisstufen: Monatswert = häufigster Preis, Rundungsvarianten (< 0,0001 €/Min bzw. < 1 Cent) zählen gleich,
  Stufen mit < 3 Positionen entfallen. Bei Abweichung zwischen FSM-Stamm und Rechnungen gilt der Rechnungsstand.
- Rollzeit aus dem Flugbuch: 2/1 Min. (bis 01/2021), 3/2 ab 01.02.2021, 5/2 ab 01.11.2026 (Letzteres offen mit Buchhaltung).
- Lehrer: 0 €/Min für alle (im Schulpreis enthalten, wie FSM).
- Landegebühren: je Platz allgemeiner Preis + abweichende Flugzeuge; Gegenprobe mit dem Rechner: jede FSM-Zeile ergibt ihren FSM-Preis.

Ursprünglicher Plan:

1. **Flugarten, Artikel, Rollzeit-Regeln** – direkt.
2. **Flugzeugpreise mit Historie** – aus den Rechnungspositionen abgeleitete Preisstufen werden **als
   Vorschlagsliste** ausgegeben; du bestätigst sie, dann erst Import. Gleiches für **Artikelpreise**
   (nur Artikel mit ≥ 5 Verkäufen).
3. **Landegebühren** – FSM-Tabelle als einfache Regeln (Platz × Flugzeug × Schule/Charter × Wochentag/
   Wochenende), netto.
4. **Kunden** – Zuordnungsliste FSM-Kundennr. ↔ FlyRes-Konto (Vorschlag per Mail/Name, du prüfst);
   Kundendaten nach `fres_account_billing`; nicht gefundene Kunden als Konten mit Zugangsart „keiner".
   **Vorher doppelte FlyRes-Konten zusammenführen** (eigener Schritt, zeige ich dir als Liste).

## 5. Reihenfolge

| Schritt | Inhalt | Ergebnis |
|---|---|---|
| 1a ✓ | SQL-Skript + Entities + Voter + Tests, lokal | **erledigt 2026-12-16**: `sql/2026-12-abrechnung-stammdaten.sql`, `src/Entity/Billing/`, `src/Security/Voter/BillingVoter.php`; lokal ausgeführt, `schema:validate` OK, 182 Tests grün. Noch **nicht** auf Produktion. |
| 1b ✓ | Seite „Abrechnung → Stammdaten": Einstellungen, Preisgruppen, Flugarten, Flugzeuge, Lehrer, Rollzeit | **erledigt 2026-12-16** (lokal): `BillingMasterDataController`, `src/Billing/`, `templates/modern/billing/`; Menü „Abrechnung → Stammdaten" nur für System-Admins. |
| 1c ✓ | Landegebühr-Regeln + Testfeld, Artikel | **erledigt 2026-12-16** (lokal): Reiter Landegebühren (Regeln, Filter nach Platz, „Als Vorlage", Testfeld) und Artikel (Suche, Gruppen, Preise mit Verlauf); `LandingFeeCalculator`. |
| 1d (Werkzeug ✓) | Import Flugarten/Artikel/Rollzeit/Landegebühren; Preisstufen-Vorschlagsliste | **Werkzeug fertig 2026-12-16**: `php bin/console app:altsystem:stammdaten <mandant> --quelle=<pfad>` → Bericht `var/altsystem-import/stammdaten-<mandant>.md`; nach Bestätigung `--uebernehmen` (wiederholbar, überschreibt nichts). Vorschlag für ASW wartet auf Martins Bestätigung. |
| 1e (Werkzeug ✓) | Doppelte Konten zusammenführen, Kundenzuordnung, Kundendaten | **2026-12-16**: Doppelte aktive Konten gibt es praktisch nicht (nur aktives + altes gelöschtes Konto derselben Person) → kein Zusammenführen. Werkzeug `app:altsystem:kunden <mandant> --quelle=<pfad>` (Bericht in `var/altsystem-import/`, Entscheidungen per `--zuordnen/--neu/--auslassen`, Übernahme `--uebernehmen`). Entscheidungen Martin: Kunden ohne Konto (aktiv seit 2024) und solche mit nur gelöschtem Konto → neues Konto mit Zugangsart „keiner". Konten „keiner" aus Nutzer-, Piloten- und Mailverteiler-Listen heraus ✓ (lokal übernommen: 297 verknüpft, 213 neu ohne Login). **Reiter „Kunden"** ✓ unter Abrechnung → Stammdaten: Liste mit Suche und Filter, Kundendaten bearbeiten, neuer Kunde ohne Login (Kundennummer-Vorschlag); Wechsel auf „ohne Login" sperrt das Konto; Name/Mail von Konten mit Login nur in der Nutzerverwaltung. |
| 1f | Upload auf Produktion (SQL vor Code), Import auf Prod nach Backup | Stammdaten live, nur für System-Admins sichtbar. **Entschieden 2026-12-16:** Daten nicht per Import auf Prod, sondern als SQL-Skript aus dem lokalen Stand: `app:abrechnung:sql-export 1` → `var/altsystem-import/abrechnung-stammdaten-1.sql` (Personendaten, nicht ins Repo). Reihenfolge: Backup → `sql/2026-12-abrechnung-stammdaten.sql` → Export-Skript → Code → Cache leeren. Das Skript prüft vorher (Tabellen leer, Flugzeug-/Konto-IDs gleich, neue Benutzernamen frei) und bricht sonst ohne Änderung ab; auf einer Prod-artigen Kopie getestet. **Erledigt 2026-12-16:** Code live (nach Panne: alte `config/services.yaml` auf dem Server → leere 500er, Ursache nur im Webserver-error_log sichtbar), Tabellen 12:20, Daten 14:06 eingespielt; Kundendaten Prod = lokal (Prüfsumme), Nach-Deploy-Check OK. |

Jeder Schritt wird einzeln gezeigt und abgestimmt; nach 1a–1c kann ein Upload schon sinnvoll sein (leere
Tabellen schaden nicht, Menü nur für System-Admins).

## 6. Später: Flüge erfassen (Notiz)

Martin 2026-12-16: Aus der Reservierung ist **nicht erkennbar, wie viele Abschnitte (Legs)** geflogen
wurden (3, 4, 5 Plätze). Die Bearbeitung muss das effizient abbilden – Idee: **Tabelle**, je Leg eine
Zeile. Vorschlag zum Prüfen in Stufe 2: Reservierung aufklappen → Leg-Tabelle, Enter in der letzten
Zelle legt das nächste Leg an (Pilot/Lehrer/Flugart übernommen, Startplatz = letzter Landeplatz,
Startzeit-Vorschlag = letzte Landung). Wird vor der Umsetzung als klickbarer Entwurf abgestimmt.

## Nachtrag 2026-12-16: Samstagsregel Landegebühren

Laut Entgeltordnungen (recherchiert 2026-12-16): Worms – Schultarif Mo–Sa 13:00 (normale Flüge Sa schon Wochenende);
Speyer – Wochenende ab Sa 13:00 für alle Flüge; Mannheim – ab Sa 14:00; Schwäbisch Hall – teurer ab Sa 13:00.
Mainz-Finthen/Aschaffenburg: Samstag ganztags ohne Schulrabatt; Mainbullau unklar („nur an Werktagen“).
Befehl `app:abrechnung:samstagsregeln <mandant> --platz=EDFV:13:school --platz=EDRY:13 --platz=EDFM:14 --platz=EDTY:13
[--uebernehmen]` legt je Flugzeug × Schule/Charter eine Regel „nur Samstag bis HH Uhr“ zum Werktagspreis an, nur wo der
günstiger ist (Mannheim: 3 Fälle mit werktags teurer in den FSM-Daten übersprungen). Wiederholbar. Gehört nach dem
FSM-Stammdaten-Import auch auf Prod. Offen: FSM-Preise gegen die Ordnungen 2026 prüfen.
