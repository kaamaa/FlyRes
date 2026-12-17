# Stufe 2: Flugbuch – Umsetzungsplan

Stand: 2026-12-16 · Grundlage: `docs/abrechnung-gesamtdesign.md` (Abschnitt 4 Flüge erfassen, 11 Stufen).
Stufe 2 bringt **Flüge erfassen** – noch ohne Rechnungen. Die Buchhaltung kann parallel zum Altsystem in
FlyRes erfassen; wir vergleichen Zeiten und Beträge, bevor Stufe 3 (Rechnungen) kommt.

## 1. Entscheidungen (Martin, 2026-12-16)

| Thema | Entscheidung |
|---|---|
| Wer erfasst | **zentral die Buchhaltung** (Recht `BILLING`) |
| Was wird eingegeben | **nur die Flugzeiten aus dem Bordbuch** (Start = Abheben, Landung = Aufsetzen). Die Blockzeit rechnet FlyRes selbst: + Rollzeit nach Regel (heute 5 Min. vor / 2 Min. nach, „gültig ab"); **Weiterflug ohne Abstellen** (gleicher Pilot startet höchstens 5 Min. nach der Landung am selben Platz) bekommt keine Rollzeit vor dem Start, nur die nach der Landung – wie im Altsystem (Martin 2026-12-17; ersetzt „volle Rollzeit je Abschnitt“ vom 16.12.) |
| Leg-Tabelle in der Reservierung | Vorschlag Claude, siehe Abschnitt 3: **keine** Leg-Tabelle in der Reservierung selbst; Flüge sind eigene Datensätze mit Verweis auf die Reservierung, erfasst in der **Arbeitsliste je Flugzeug und Monat** |
| Rechnungsnummern (für Stufe 3) | bisherige Nummerierung **weiterführen**, siehe Abschnitt 6 |
| Rechnungsversand (für Stufe 3/5) | **Mail ohne Anhang**: „Neue Rechnung über 123,45 € liegt vor" + Link; Kunde meldet sich an und sieht/lädt sie im Portal. Ersetzt Vorschlag H im Gesamtdesign (Anhang bei „Rechnung per Mail") |

## 2. Befunde aus den Altsystem-Daten

- **Bordbuchzeiten sind UTC.** Vergleich Start laut Bordbuch mit Reservierungsbeginn (2024–2026, Tage mit genau
  einer Reservierung): Sommer Median −59 Min., Winter −9 Min. – der Unterschied von einer Stunde ist genau die
  Sommerzeit. → Eingabe in UTC wie im Bordbuch, FlyRes zeigt Ortszeit daneben (siehe Frage F1).
- Das Altsystem speichert Start/Landung und rechnet Offblock/Onblock mit der Rollzeit-Regel dazu
  (z. B. Start 12:00, Landung 12:54 → Offblock 11:58, Onblock 12:55, Dauer 0:57) – genau das Modell oben.
- 36.591 Flüge seit 2013, 2025 rund 2.400.
- Flugzwecke der Reservierungen seit 2025: Schulung 2.851, Charter 1.734, Schulung Solo 278, Wartung 50,
  Rundflug 22 → Vorbelegung der Flugart: Schulung → A, Schulung Solo → S, Charter → C, Wartung → W,
  Rundflug → R (Zuordnung im Reiter Flugarten einstellbar, Spalte `flight_purpose_id` gibt es schon).

## 3. Vorschlag „Leg-Tabelle": Flüge als eigene Datensätze

Die Reservierung bleibt, wie sie ist (Planung). Jeder geflogene Abschnitt ist ein **Flug** (`fres_flight`) mit
optionalem Verweis auf die Reservierung. Eine Reservierung kann 0, 1 oder mehrere Flüge haben; Flüge ohne
Reservierung sind normal (ein Drittel).

Erfasst wird in der **Arbeitsliste** (Menü Flugbuch → Erfassen): Flugzeug + Monat wählen, FlyRes listet alle
vergangenen, nicht stornierten Reservierungen in Bordbuch-Reihenfolge als vorbelegte Zeilen. Unter jeder
Reservierung stehen ihre Flüge (Abschnitte); „+ Abschnitt" fügt einen weiteren an (Start = Landeplatz davor,
Pilot/Lehrer/Flugart übernommen). „Kein Flug" vermerkt an der Reservierung, dass nicht geflogen wurde
(Wetter, Technik …) – keine Kosten, die Zeile ist erledigt. „+ Flug ohne Reservierung" für den Rest.

Je Flug einzugeben: **Start, Landung (UTC), Landeplatz, Landungen** – alles andere ist vorbelegt und änderbar
(Pilot, Rechnung an, Lehrer, Flugart, Startplatz). Tab springt nur durch die Eingabefelder, Enter = nächste Zeile.

Warum nicht als Tabelle in der Reservierung: Flüge brauchen eigenen Status, Preise und später Rechnungsbezug;
Reservierungen ändern sich (Pilot getauscht, verschoben) – der Flug muss unabhängig davon stimmen. In der
Reservierung zeigen wir später nur lesend „2 Flüge erfasst".

## 4. Datenmodell (SQL-Skript vor dem Code)

**`fres_flight`** – je Mandant, Löschmodell wie Stammdaten (`is_deleted`, nie hart löschen):

| Spalte | Inhalt |
|---|---|
| `booking_id` | Reservierung (optional) |
| `aircraft_id`, `flight_type_id` | Flugzeug, Flugart |
| `pilot_account_id`, `invoice_account_id`, `instructor_account_id` | Pilot; Rechnung an (leer = Pilot); Lehrer |
| `flight_date` | Flugtag (Ortszeit) |
| `takeoff_utc`, `landing_utc` | aus dem Bordbuch |
| `offblock_utc`, `onblock_utc`, `flight_minutes`, `block_minutes`, `instructor_minutes` | berechnet und gespeichert (Regel zum Zeitpunkt der Erfassung; Neuberechnung nur bewusst) |
| `continued` | Weiterflug ohne Abstellen – vorhanden, aber nicht genutzt (immer 0) |
| `dep_icao`, `arr_icao`, `landings` | Start-/Landeplatz, Anzahl Landungen |
| `landing_fee`, `landing_fee_rule_id`, `landing_fee_state` | Vorschlag aus den Regeln oder von Hand; Zustand `regel` / `manuell` / `ausstehend` (fremde Rechnung abwarten) / `frei` |
| `status` | `erfasst` → `geprueft` → `abgerechnet`; `gesperrt` (Klärung) |
| `source`, `legacy_flight_no`, `legacy_invoice_no` | Herkunft (`erfasst` / `altsystem`), Schlüssel aus dem Altsystem |
| `remark` + Änderungsspuren | wie bei den Stammdaten (`created_*`, `updated_*`) |

**`FRes_booking`** bekommt `capture_state` (leer / `kein_flug`) und `capture_note`.

## 5. Schritte

| Schritt | Inhalt | Ergebnis |
|---|---|---|
| **2a** | Tabelle `fres_flight`, Felder an der Reservierung, Entity, Berechnung Block-/Lehrerzeit (Rollzeit-Regel, Weiterflug), Unit-Tests | Grundlage |
| **2b** | Arbeitsliste je Flugzeug/Monat: Zeilen aus Reservierungen, Abschnitte, „kein Flug", Flug ohne Reservierung, Speichern aller Zeilen | Buchhaltung kann erfassen – **lokal erledigt 2026-12-16** (Menü Abrechnung → Flugbuch, `/web/abrechnung/flugbuch`) |
| **2c** | Prüfungen (Überschneidung, Landung vor Start, > 6 h, weit außerhalb der Reservierung, kein Preis, Lizenz) als Warnung; Status erfasst/geprüft/gesperrt; Liste „Flugbuch" mit Filtern | Kontrolle – **lokal erledigt 2026-12-16**, siehe „Umsetzung 2c“ |
| **2d** | Kostenvorschau je Flug (Flugzeug, Lehrer, Landegebühr – Landegebühr-Regeln mit Ortszeit des Landeplatzes) | Vergleich mit dem Altsystem möglich – **lokal erledigt 2026-12-16**, siehe „Umsetzung 2d“ |
| **2e** | Import der Altsystem-Flüge (alle seit 2013, `source='altsystem'`, mit Verweis auf die Reservierung, wo eindeutig) + Abgleich Zeiten/Beträge | Historie vollständig – **Werkzeug fertig, lokal übernommen 2026-12-16**, siehe „Umsetzung 2e“ |

Jeder Schritt: Tests, Vergleich alt/neu, Upload-Liste; SQL vor Code.

## 6. Rechnungsnummern (für Stufe 3)

Befund Altsystem (`rechkopf`): **ein gemeinsamer Zähler `JJNNNN`** für Rechnungen (R), Gutschriften (G) und die
selteneren Belegarten T und B – 2024, 2025, 2026 jeweils **lückenlos** (2026 bisher bis 260811). Lieferscheine
haben einen eigenen Kreis `L` + `JJNNNN` (L260001). 163 vorläufige Belege tragen `@` vor der Nummer (in FlyRes
nicht nötig: Entwürfe haben noch keine Nummer).
→ FlyRes übernimmt das Format, Startwert = letzte Altsystem-Nummer am Umstellungstag + 1 (einstellbar),
Jahreswechsel beginnt bei `JJ0001`.

## 7. Offene Fragen

| # | Frage | Vorschlag |
|---|---|---|
| F1 | Zeiten in der Erfassung: **UTC wie im Bordbuch** eintippen? | **entschieden Martin 2026-12-16: ja** – FlyRes zeigt die Ortszeit daneben; Flugtag und Landegebühr-Zeiten (z. B. „Sa ab 13 Uhr") rechnen mit Ortszeit |
| F2 | Was bedeuten die Belegarten T und B im Altsystem? | **geklärt per Auswertung 2026-12-16**, siehe unten |
| F3 | E-Rechnung? | **entschieden Martin 2026-12-16: immer E-Rechnung** (ZUGFeRD, wie im Altsystem seit 2025). Schnittstelle zum Steuerberater später |
| F4 | Soloflug: Lehrer berechnen? | **entschieden Martin 2026-12-16: ja** – Flugart S „mit Lehrer" (`sql/2026-12-flugart-solo-mit-lehrer.sql`), Lehrer Pflicht, Lehrerzeit = Blockzeit. Altsystem: 738 von 769 Soloflügen 2024–26 mit Lehrer |
| F5 | Rollzeit | **bestätigt Martin 2026-12-16:** 5 vor / 2 nach ab 01.11.2026. Frühere Regeln aus den Altrechnungen: 2 / 1 ab 2013, 3 / 2 ab 01.02.2021 (in `fres_taxi_rule` hinterlegt). Weiterflug ohne Abstellen wird nicht genutzt |

### Belegarten im Altsystem (Auswertung `rechkopf`/`rechposi`, nur Summen)

| Art | Anzahl seit 2013 | Bedeutung | in FlyRes |
|---|---|---|---|
| R | 14.911 | Rechnung (Flüge, Artikel) | Rechnung |
| T | 165 (~10/Jahr, zuletzt 2026) | **Storno** – Gegenbeleg mit negativem Betrag; 151 heben eine R auf (148 auf den Cent), 3 eine B. Positionen = Kopie der Originalrechnung | Storno (vollständiger Gegenbeleg, eigene Nummer, Verweis) |
| B | 26 (zuletzt 2024) | **Barverkauf** – Werkstatt-/Ersatzteile, nie Flüge; jeder Beleg mit Kassenbuch-Nummer, 10 ohne Kunde | **Barverkauf** in Stufe 3: Rechnung, beim Abschließen gleich bar bezahlt (Kasse); auch ohne Kundenkonto |
| G | 6 | Gutschrift | Gutschrift |
| L | 329 | Lieferschein (eigener Kreis `L…`, ohne Betrag) | Stufe 3 |
| A | 8 (2015–2023) | Werkstatt-Teile, nicht im Hauptbuch → vermutlich **Angebot** | Stufe 3: Angebot, „in Rechnung umwandeln“ |
| C | 7 (2014–2022) | Werkstatt-Teile, nicht im Hauptbuch → vermutlich Auftrag/Kostenvoranschlag | Stufe 3 (wie Angebot) |

FlyRes ist das Rechnungssystem des ganzen Vereins (Ersatzteile, Werkstatt, Shop, Barverkauf, Flüge; Käufer auch ohne Login) – Martin 2026-12-16, Details `docs/abrechnung-gesamtdesign.md` 6.2.

Früher wurde auch per negativer R storniert (18 Fälle) – beim Import als Storno behandeln.

## Umsetzung 2b – Details (2026-12-16)

- Code: `src/Billing/FlightLog.php` (Laden/Prüfen/Speichern), `src/Controller/BillingFlightLogController.php`,
  `templates/modern/billing/flightlog.html.twig`; Recht `BILLING`. Keine Schemaänderung (Schema aus 2a reicht).
- Reservierungen: Status aktiv, Beginn im Monat und nicht in der Zukunft. Vorbelegung: Pilot = Inhaber, Lehrer aus der
  Reservierung, Flugart über den Flugzweck (Stammdaten → Flugarten „Vorbelegt aus Flugzweck"); ist keiner zugeordnet:
  mit Lehrer → erste Flugart mit Lehrer, sonst erste ohne. **Zuordnung in den Flugarten pflegen**, dann passt es genauer.
- Plätze: Heimatplatz = häufigster Platz der Reservierungen des letzten Jahres; Startplatz = Landeplatz des Flugs davor.
  „+ Abschnitt": von = Landeplatz davor, nach = Startplatz davor.
- Speichern: alle Zeilen gemeinsam; bei einem Fehler wird nichts gespeichert, die Eingaben bleiben mit Meldung an der
  Zeile stehen. Prüfungen: Zeiten, ICAO, Flugart, Pilot/Lehrer/Rechnung an aus dem Mandanten, Lehrer bei Flugart mit
  Lehrer, Überschneidung mit anderen Flügen des Flugzeugs, „kein Flug" nur ohne Flüge. Landung vor Start = über
  Mitternacht UTC (max. 12 h).
- Landegebühr beim Speichern: Regel am Landeplatz zur Ortszeit der Landung × Landungen; Flugart ohne Landegebühr oder
  0 Landungen = frei; keine Regel = „ausstehend" (gelb „keine Regel" in der Liste); manuell gesetzte bleiben.
- Löschen markiert nur (`is_deleted`); abgerechnete Flüge sind gesperrt.

## Bedienung nach Variante A „Bestätigungsliste" (Martin 2026-12-16)

Drei Mockups verglichen (A Bestätigungsliste, B Bordbuch abtippen mit Auto-Zuordnung, C Piloten tragen ein);
Martin hat **A** gewählt. Umsetzung in derselben Seite:

- Jede Reservierung ist ein Flug-Vorschlag mit Status (Vorschlag · eingetragen · übernommen · nicht geflogen ·
  ohne Reserv. · ↳ Abschnitt). Zeiten in **einem** Feld „Start Landung" (`0910 0958`, auch `09:10-09:58`, `0910/0958`,
  `09100958`).
- Tasten im Zeitfeld: Enter = nächste Zeile, `+` = Abschnitt darunter, Entf im leeren Feld = nicht geflogen,
  Alt+N = Flug ohne Reservierung. Knopf „Alle offenen als nicht geflogen" (Grund „Sonstiges", änderbar).
- Datum, Flugart, Pilot, Lehrer, Bemerkung, Löschen in einer aufklappbaren Detailzeile
  (offen bei Fehlern und bei neuen Flügen ohne Reservierung).

### Nachträge (Martin 2026-12-16)

- „Rechnung an“ entfällt: der Pilot zahlt immer selbst. „Weiterflug ohne Abstellen“ entfällt: volle Rollzeit je Abschnitt.
- Pilot per Namenssuche (Anfangsbuchstaben, „bäu“/„baeu“/„bau“), Lehrer-Auswahl nur Fluglehrer.
- Flug ohne Reservierung: Tag (nur „18“), Flugart, Pilot und Lehrer direkt in der Zeile; Flugart folgt dem Lehrer.
  Datum muss im angezeigten Monat und darf nicht in der Zukunft liegen.

## Umsetzung 2c – Details (2026-12-16)

- **Hinweise** (`src/Billing/FlightChecks.php`, verhindern das Speichern nicht): Blockzeit über 6 h; Flug mehr als
  60 Min. außerhalb der Reservierung; Startplatz ≠ Landeplatz des Flugs davor („fehlt ein Flug?"); kein Flugzeugpreis
  (Preisart der Flugart) oder kein Lehrerpreis am Flugtag; Medical am Flugtag abgelaufen – nur bei Flügen ohne Lehrer
  und nur, wenn für den Piloten ein Medical eingetragen ist. Klassen-/Checkflug-Berechtigungen prüfen wir (noch) nicht.
  Fehler wie Überschneidung, Landung vor Start, > 12 h bleiben harte Fehler (2b).
- **Klärung:** Haken „Zur Klärung zurückhalten" in den Details (Bemerkung Pflicht) → Status `gesperrt`, Anzeige „Klärung".
- **Monat prüfen** (Knopf in der Arbeitsliste): nur ohne offene Reservierungen und ohne ungespeicherte Änderungen;
  setzt erfasste Flüge auf `geprueft` – außer Landegebühr ausstehend (bleibt erfasst) und Klärung. Geprüfte Flüge
  sind in der Arbeitsliste gesperrt; „Prüfung aufheben" setzt sie zurück. Abgerechnet (Stufe 3) wird nur `geprueft`.
- **Reiter „Flüge & Prüfung"** (`/web/abrechnung/fluege`): Monatsstand je Flugzeug (offene Reservierungen, erfasst,
  geprüft, Klärung, Landegebühr offen, Hinweise, Stand) und Flugliste mit Filtern Monat, Flugzeug, Status, „nur mit
  Hinweis", Suche (Pilot, Lehrer, Platz, Bemerkung), Summen Block und Landegebühr.

## Umsetzung 2d – Details (2026-12-16)

- `src/Billing/FlightCost.php`: Flugzeug = Preis am Flugtag (Flugzeug + Preisart der Flugart + Preisgruppe des
  Rechnungsempfängers, sonst Standard) × Block- bzw. Flugminuten (`billing_basis`); Kundenrabatt nur aufs Flugzeug;
  Lehrer = Lehrerpreis (eigener vor „alle") × Lehrerminuten; Landegebühr = am Flug gespeichert, MwSt der Regel.
  Je Position netto auf Cent, brutto mit ihrem Satz. Hinweise „kein Preis" nutzen dieselbe Preisermittlung.
- **Schulung = Charterpreis + Lehrer.** Befund Altsystem 2026: der Schulungs-Flugzeugpreis ist genau Charterpreis +
  0,63025 €/Min. (= Lehrerpreis, z. B. D-EASH 2,75917 = 2,12883 + 0,63034), die Lehrerzeile stand mit 0 € auf der
  Rechnung. FlyRes weist den Lehrer separat aus (entschieden 2026-12-16); gibt es keinen eigenen Schulungspreis, nimmt
  FlyRes den Charterpreis. Summe gleich, Abweichung durch getrennte Rundung höchstens 1 Cent je Flug.
- Anzeige: Spalte „Kosten" (brutto, Maus drauf = Aufstellung) in der Arbeitsliste; in „Flüge & Prüfung" Spalten
  Flugzeug, Lehrer, Landegebühr, netto, brutto mit Summen und „Kosten brutto" je Flugzeug.
- Vorschau – die Rechnung (Stufe 3) rechnet beim Abschließen mit `bcmath`/Cent und speichert die Beträge.

## Umsetzung 2e – Details (2026-12-16)

- Befehl `php bin/console app:altsystem:fluege 1 --quelle=<Altsystem>` (Probelauf, ändert nichts) bzw. `--uebernehmen`
  (fragt nach, zeigt Ziel-DB; wiederholbar über `legacy_flight_no`). Bericht `var/altsystem-import/fluege-1.md`.
  Code: `src/Legacy/FlightSource.php` (Lesen), `src/Legacy/FlightImporter.php` (Zuordnen, Schreiben, Abgleich).
- Übernommen: abgerechnete Flüge („gedruckt" → `abgerechnet`, Rechnungsnummer) und blockierte (→ Klärung). Offene und
  vorläufige bleiben im Altsystem und kommen mit einem späteren Lauf. Zeiten, Off-/Onblock und Blockzeit wie im
  Altsystem; Landegebühr = LD-Positionen der Rechnung (manuell); Reservierung verknüpft, wenn eindeutig (±60 Min.).
  In FlyRes erfasste Flüge zur selben Zeit werden nicht überschrieben, sondern im Bericht gegenübergestellt.
- Felder: STARTNACH = Start-, LANDUNGAUS = Landeplatz (Kette 99,5 %); FLUGDAUER = Blockzeit; Lehrer-Kürzel über
  `lehrer.DBF` (Kundennummer oder Name, Vorname-Varianten).
- **Vollständige Historie (2026-12-16, Martins Wunsch):**
  - Altkunden mit Flügen: `app:altsystem:kunden 1 --quelle=… --archiv` hängt sie an ihr gelöschtes FlyRes-Konto
    (317 Fälle; bei zwei gelöschten das neueste) oder legt ein gelöschtes Archivkonto ohne Login an (139). Status „archiv".
  - Zweite Kundennummern derselben Person: über gleichen Namen in piloten.DBF bzw. aus dem Kundenvorschlag
    (`var/altsystem-import/kunden-1.json`) – 18 Nummern.
  - 6 alte Flugzeuge inaktiv angelegt: `sql/2026-12-altsystem-flugzeuge.sql`.
  - Lehrer: auch gelöschte Sätze in lehrer.DBF (WW = Wilhelm Wolf über Kundennummer, WOWI, TB, AW, MV, MS, FK …),
    Namen tolerant (Akzente, Doppelnamen, ein Buchstabe Unterschied), gelöschte Konten als Rückfall.
    Vorgaben von Martin: `--lehrer=EG:GE --lehrer=END:ME --lehrer=EM:ME` (Tippfehler-Kürzel).
- Lokaler Lauf (vollständig): 36.303 gelesen, **34.767 übernommen** (33.823 abgerechnet, 879 Klärung, 65 neu im
  letzten Lauf), 16.008 mit Reservierung, alle Lehrer-Kürzel zugeordnet, kein Flug ohne Kunde. Nicht übernommen nur:
  1.528 im Altsystem noch offen (kommen mit späterem Lauf), 6 mit ungültigem Datum.
- Abgleich 2026: Landegebühr Worms wurde 2026 meist bar bezahlt (steht daher nicht auf der Rechnung) – im Bericht als
  eigene Ursache. Offen: Lehrerpreis vor 03/2026, Rabatt auf Schulpreis.
- Server-Reihenfolge: Code hochladen → DB-Sicherung → SQL Flugzeuge → Kunden-Vorschlag mit `--archiv` (gegen Prod) und
  übernehmen → Flüge mit den Lehrer-Vorgaben übernehmen.
- Mögliche Doppelkonten (Martin prüfen): Hans Biedert #429 / Hans-Joachim #1038 (Lehrer HB/BI → #429).

## Abgleich aller Rechnungen seit 2013 (2026-12-16, lokal)

- Preisgeschichte: `app:altsystem:preise 1 --quelle=…` (Bericht `var/altsystem-import/preise-1.md`, `--uebernehmen` legt nur
  ältere, fehlende Stufen an). Code `src/Legacy/PriceHistory.php`.
  - Charter je Flugzeug (alle, auch inaktive) aus den F1-Positionen.
  - Lehrerpreis = Schul- minus Charterpreis, ganze Euro brutto/Std.: 30 € (2013), 35 € (2021), 38 € (03/2024), 45 € (03/2026).
  - Eigener Schulpreis nur für Flugzeuge mit anderem Aufschlag (ESAW, EVBS, MADS, MAQS, MASN, MASR, MBEH, MCOH, MTGN, MZIX).
- Altflüge mit Flugart „mit Lehrer“ ohne Kürzel bekommen Lehrerminuten; FlightCost nimmt dann den Lehrerpreis für alle.
- Abgleich `app:altsystem:fluege … --vergleich-ab=2013-01-01` (Probelauf) gliedert jede Abweichung nach Ursache,
  „erklärt: …“ = bekannte Besonderheit des Altsystems. Stand lokal (rund 33.800 abgerechnete Flüge):
  - Flugzeug + Lehrer: 28.352 auf den Cent gleich; rund 4.900 erklärt (Kundenrabatt damals anders 2.655, 0-€-Flüge 978,
    Rabatt auch auf Lehreranteil 845, Minuten von Hand 306, Charter mit Lehrer ohne Lehrerpreis 139 …); unerklärt rund 530.
  - Blockzeit: 30.480 gleich, 3.164 Weiterflüge (Altsystem ohne Rollzeit vor dem Start), rund 250 von Hand geändert.
  - Landegebühr: Altflüge tragen den Rechnungsbetrag; Regel-Historie je Platz ist nicht abgeleitet (Vorschlag an Martin).
- Offene Fragen an Martin: Rabatt-Historie je Kunde? Charterflug mit Lehrer künftig ohne Lehrerpreis? Landegebühr-Regeln
  rückwirkend nötig?

## Status „ohne Rechnung“ (2026-12-16, mit Martin abgestimmt)

- Neuer Flug-Status `ohnerechnung` mit Grund (`fres_flight.no_charge_reason`, SQL `sql/2026-12-flug-ohne-rechnung.sql`):
  Gutschein/bar, Werkstattflug, Vereinskonto, Demo-/Sonderflug, Sonstiges (braucht Bemerkung).
- Im Flugbuch in der Detailzeile wählbar („Rechnung: wird abgerechnet / ohne Rechnung: …“), schließt „Klärung“ aus,
  bleibt bearbeitbar und lässt sich zurücknehmen. Zählt nicht in die Kostensummen, keine Hinweise.
- Altflüge: blockierte Flüge bis 2025 ordnet die Übernahme ein – Rundflug/Pilot für 1 Tag → Gutschein, Werkstattflug →
  Werkstatt, Bemerkung „ASW…“ → Vereinskonto. 2026 und der Rest bleiben Klärung (einzeln mit Martin prüfen).
  Was in FlyRes schon entschieden wurde, lässt ein weiterer Lauf unverändert.

## Rabatt-Geschichte, Charter mit Lehrer, Landegebühren über alle Jahre (2026-12-16, Martin)

- **Rabatt-Geschichte:** `fres_account_discount` (SQL `sql/2026-12-rabatt-geschichte.sql`) – frühere Rabatte mit Zeitraum, der
  aktuelle bleibt in `fres_account_billing`. Die Kostenvorschau nimmt den Rabatt des Flugtags. Ändert man den Rabatt im
  Kundenformular, gilt der alte bis gestern (Eintrag), der neue ab heute. Die Übernahme leitet die Zeiträume aus den
  Altsystem-Rechnungen ab (Bemerkung „aus den Altsystem-Rechnungen ermittelt“, wird bei jedem Lauf ersetzt).
- **Charter mit Lehrer:** Wo das Altsystem den Lehrer nicht berechnet hat (Lehrer-Position 0 €), bekommt der Altflug keine
  Lehrerminuten. Neue Flüge: Lehrer wird berechnet.
- **Landegebühren:** frühere Regeln je Platz, Flugzeug, Schulung/Charter und Tagesart (werktags, Samstag bis 13 Uhr,
  Wochenende) aus den Landegebühr-Positionen, nur vor der ersten vorhandenen Regel des Platzes. Näherung: der am häufigsten
  berechnete Preis; die echten Regeln waren vielfältiger (Abweichungen stehen im Abgleich je Platz). Am gespeicherten
  Betrag der Altflüge ändert das nichts.
