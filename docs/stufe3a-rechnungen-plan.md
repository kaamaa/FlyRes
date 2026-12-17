# Stufe 3a – Rechnungen erstellen (im Probebetrieb)

Stand: 2026-12-17, abgestimmt mit Martin: Reihenfolge **3a Rechnungen (Probebetrieb) → 4 Guthaben/Einzahlungen →
3b Kontostand/Vorauszahlungsrabatt auf der Rechnung → Echtbetrieb**. Grundlage: `docs/abrechnung-gesamtdesign.md`
Abschnitt 6, Altbelege und Archiv: `docs/altbelege-uebernahme.md`, `docs/backup.md`.

Leitsatz von Martin: *Auf Produktion wird viel getestet – Testrechnungen dürfen nicht gelten, und alles (auch die
Zuordnung der Flüge) muss per Knopf rückgängig zu machen sein, ohne Produktionsdaten zu gefährden.*

---

## 1. Umfang

**In 3a:**
1. Probebetrieb / Echtbetrieb je Mandant (Abschnitt 2).
2. **Abrechnungslauf**: geprüfte Flüge bis Stichtag → Entwürfe je Kunde (Sammelrechnung) bzw. je Flugtag.
3. **Entwurf bearbeiten**: Positionen ändern/löschen/ergänzen (frei oder Artikel), Texte; Entwurf löschen.
4. **Einzelrechnung**: „Neue Rechnung" → Kunde → Positionen (Artikel/frei), optional offene Flüge dazu.
5. **Abschließen**: Nummer, Anschrift kopieren, PDF mit eingebetteter E-Rechnung (ZUGFeRD), Archiv, Flüge
   „abgerechnet", Mail.
6. **Storno** (Echtbetrieb, Gegenbeleg) bzw. **Probe rückgängig** (Probebetrieb).
7. Ansicht in „Abrechnung → Rechnungen" (gibt es schon) um FlyRes-Belege, Entwürfe, Filter „Probe" erweitert.

**Nicht in 3a** (später, 3c): Gutschrift (Teilbetrag), Barverkauf, Angebot/Auftrag, Lieferschein, offene
Artikel-Positionen am Kunden, Laufkunden ohne Konto. **Stufe 4/3b:** Kontostand vorher/nachher, „durch Guthaben
gedeckt", Vorauszahlungsrabatt. **Stufe 5:** Kundensicht.

## 2. Probebetrieb

| | Probebetrieb (Start) | Echtbetrieb |
|---|---|---|
| Schalter | Stammdaten → Einstellungen „Rechnungsstellung: Probebetrieb / Echtbetrieb" (nur System-Admin) | |
| Nummer | eigener Kreis **`P-` + Format**, z. B. `P-260001`, je Jahr neu | Format aus den Einstellungen (`{yy}{nnnn}`), lückenlos |
| PDF | diagonal **„PROBE – keine Rechnung"**, Archivpfad `probe/<mandant>/…` | normales Archiv, nie löschen |
| E-Rechnung (XML) | eingebettet wie echt (zum Prüfen mit einem Validator) | eingebettet |
| Mail | **nur an die Test-Adresse** (Einstellung), Betreff „[PROBE] …", im Text „wäre gegangen an: …" | an den Kunden |
| Flüge | „abgerechnet", Verweis auf die Probe-Rechnung | „abgerechnet" |
| Rückgängig | je Rechnung **„Probe rückgängig"**, je Lauf **„Lauf rückgängig"**, **„Probebetrieb zurücksetzen"** (alles) | nur **Storno** (Gegenbeleg), GoBD |
| Kundensicht | nie | ab Stufe 5 |
| Archivprüfung | Probe-Dateien zählen nicht (sie werden beim Rückgängigmachen gelöscht) | jede Datei geprüft |

- **Rückgängig** löscht Rechnung, Positionen und Probe-Dateien und setzt die Flüge wieder auf **„geprüft"**
  (nur geprüfte Flüge können abgerechnet werden – der Ausgangszustand ist also immer eindeutig). Jede Aktion
  steht im Audit-Log.
- **Entwürfe** sind in beiden Betriebsarten jederzeit löschbar; sie reservieren die Flüge nur (ein Flug steht in
  höchstens einem Entwurf), ändern deren Status aber nicht.
- **Echtbetrieb einschalten** geht nur, wenn keine Probe-Belege mehr existieren (vorher „zurücksetzen"),
  Sicherheitsabfrage mit Eingabe der ersten echten Nummer (wichtig: das Altsystem vergibt bis zur Umstellung
  weiter Nummern im selben Kreis – Startnummer = nächste nach der letzten Altsystem-Nummer, Stufe 6).
- Schutz: Die Probe-Funktionen erreichen nur Belege mit Herkunft `flyres` **und** Modus `probe` – Altbelege und
  echte Belege sind ausgeschlossen (in der Datenbankabfrage, nicht nur in der Oberfläche).

## 3. Abläufe

### 3.1 Abrechnungslauf (Abrechnung → Abrechnungslauf)

```
 Flüge bis [30.11.2026]   Kunden [alle ▾]   [Vorschau]
 Kunde            Flüge  Lehrer  Ldg.  netto      brutto     Hinweise              [x]
 Müller, A.         7     5       9    514,62 €   612,40 €   –                     [x]
 Weber, C.          4     4       4    382,35 €   455,00 €   Landegebühr fehlt     [ ]
 [Entwürfe erzeugen]
```

- Nimmt alle Flüge mit Status **geprüft**, Flugtag ≤ Stichtag, noch in keinem Entwurf; Rechnungskonto =
  `invoice_account_id` sonst Pilot.
- Je Kunde **eine Sammelrechnung** (Einstellung am Kunden „Sammelrechnung", Standard ja), sonst je Flugtag eine.
- Flüge mit Hinweis (fehlender Preis, Landegebühr ausstehend) werden angezeigt, aber nicht vorausgewählt.
- Positionen je Flug (Reihenfolge nach Datum/Start): **Flugzeug** (Minuten × Preis, Rabatt-Spalte wie im
  Altsystem), **Lehrer** (Minuten × Preis), **Landungen** (Anzahl × Gebühr). Beträge aus dem vorhandenen
  `FlightCost` – also genau die Werte, die „Flüge & Prüfung" schon zeigt.
- Der Lauf wird gespeichert (`fres_billing_run`: Stichtag, wer, wann, Modus) – „Lauf rückgängig" kennt so seine
  Rechnungen.

### 3.2 Entwurf

Kopf (Kunde, Anschrift wird erst beim Abschließen kopiert, Betreff, Kopf-/Fußtext), Positionen editierbar
(Text, Menge, Einheit, Einzelpreis, Rabatt %, MwSt), „Position hinzufügen" (Artikel-Suche oder frei),
„Flug entfernen" (Flug wird wieder frei). Summen netto/MwSt je Satz/brutto live. Jede Änderung protokolliert.

### 3.3 Abschließen

In **einer** Transaktion: Nummer ziehen (Sperre auf den Zähler – keine Doppelten, keine Lücken), Anschrift und
Kundennummer kopieren, Fälligkeit (Zahlungsziel aus den Einstellungen), Flüge → abgerechnet mit Verweis.
Danach PDF erzeugen, XML einbetten, ins Archiv (`InvoiceArchive`, SHA-256), Mail. Schlägt PDF/Mail fehl, bleibt
die Rechnung abgeschlossen und zeigt „PDF fehlt – neu versuchen" (Nummer ist vergeben, Inhalt fest).

### 3.4 Storno (Echtbetrieb)

Gegenbeleg Art **T** mit eigener Nummer, allen Positionen negativ, Verweis auf das Original; Flüge zurück auf
„geprüft". Original bleibt unverändert (mit Vermerk „storniert durch …").

## 4. Daten (SQL-Skript `sql/2026-12-rechnungen-erstellen.sql`)

- `fres_invoice` erweitern: `status` (entwurf/abgeschlossen), `mode` (probe/echt), `run_id`, `number` darf bei
  Entwürfen leer sein, `due_date`, `header_text`, `footer_text`, `closed_at/by`, `cancelled_by_id`.
  `source` = `flyres` für neue Belege.
- `fres_invoice_line` um `article_id` und Herkunft (Flug-Position Flugzeug/Lehrer/Landung) ergänzen.
- `fres_flight.invoice_id` (Entwurf bzw. Rechnung, der der Flug gehört).
- neu `fres_billing_run`; neu `fres_invoice_counter` (Mandant, Modus, Jahr, letzte Nummer) für die gesperrte
  Vergabe.
- `fres_client_billing`: `invoice_mode` (probe/echt), `test_mail`.

## 5. Technik

- **PDF**: Twig-Vorlage → PDF mit **dompdf**; Layout an die heutige Altsystem-Rechnung angelehnt (Absender,
  Logo, Anschriftfeld für Fensterumschlag, Positionstabelle, MwSt je Satz, Zahlungshinweis, Bankverbindung,
  Fußtext aus den Stammdaten).
- **E-Rechnung**: **horstoeko/zugferd** (Standardbibliothek in PHP) erzeugt das XML (Profil EN 16931) und bettet
  es als PDF/A-3 ein. Jede erzeugte Probe-Rechnung prüfen wir einmal mit einem offiziellen Validator.
- Neue Pakete: dompdf, horstoeko/zugferd (+ Abhängigkeiten) → einmal `vendor/` hochladen.
- Rechte: alles mit `BILLING` (System-Admins), wie bisher.
- Tests: Lauf, Entwurf, Abschließen (Nummernvergabe parallel), Probe rückgängig / Lauf / zurücksetzen, Schutz
  der Altbelege, Storno, Mail nur an Test-Adresse, PDF/XML erzeugt und archiviert.

## 6. Umsetzung in Schritten (je einzeln hochladbar)

1. Einstellungen Probebetrieb + Datenbank (SQL) + Nummernvergabe.
2. Abrechnungslauf + Entwürfe (ohne PDF) + Rückgängig.
3. Abschließen mit PDF/ZUGFeRD, Archiv, Mail an Test-Adresse.
4. Einzelrechnung + Artikel-Positionen.
5. Storno (für später Echtbetrieb), Feinschliff, Validator-Prüfung.

## 7. Offene Fragen an Martin

1. **Soloflüge in der Ausbildung** (Gesamtdesign E): im Altsystem Schulpreis ohne Lehrer – in FlyRes nur
   Flugzeugpreis, oder Aufschlag?
2. **Rabatt auf der Rechnung**: wie im Altsystem als Spalte „Rabatt %" in der Flugzeug-Position (Vorschlag) oder
   als eigene Minus-Zeile?
3. **Test-Adresse** für Probe-Mails: deine Adresse?
4. **Vorlage**: Darf ich ein aktuelles Altsystem-PDF als Layout-Vorbild nehmen (Logo/Briefkopf daraus)?
