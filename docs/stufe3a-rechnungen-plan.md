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

1. Einstellungen Probebetrieb + Datenbank (SQL) + Nummernvergabe. — **lokal fertig** (2026-12-17)
2. Abrechnungslauf + Entwürfe (ohne PDF) + Rückgängig. — **lokal fertig** (2026-12-17): Seite Abrechnung → Abrechnungslauf,
   Entwürfe je Kunde (Sammelrechnung) bzw. je Flugtag, Positionen F1/FT/LD mit Texten wie im Altsystem, Rabatt-Spalte in F1;
   Entwurf löschen, Lauf rückgängig, Probebetrieb zurücksetzen. Flüge im Entwurf bleiben „geprüft“ und gesperrt.
3. Abschließen mit PDF/ZUGFeRD, Archiv, Mail an Test-Adresse. — **lokal fertig** (2026-12-17):
   - PDF (dompdf) mit Maßen aus der Altsystem-Vorlage `Rechnung.lst`, Briefpapier als ganzseitiges Bild je Mandant
     (Einstellungen → Briefpapier, Datei `var/billing/<Mandant>/briefpapier.jpg`), Schrift Liberation Sans (maßgleich
     zu Arial, eingebettet, `resources/fonts/`), Wasserzeichen ENTWURF (Vorschau) bzw. PROBE.
   - E-Rechnung XRechnung 3.0 CII (horstoeko/zugferd), getrennt als XML und im PDF eingebettet (PDF/A-3);
     Einzelpreise mit 5 Stellen. Lokale Prüfung XSD + Bibliotheksregeln ohne Befund; KoSIT-Prüfung folgt in Schritt 5.
   - Neue Einstellung „Ansprechpartner" (`sql/2026-12-rechnungen-abschluss.sql`); Abschließen verlangt Name, Anschrift,
     Telefon, Mail, Ansprechpartner, IBAN, USt-IdNr./Steuernummer und beim Kunden Name/PLZ/Ort.
   - Probe-Dateien unter `probe/` im Rechnungsarchiv, beim Zurücksetzen gelöscht; das Archiv löscht nur dort.
4. Einzelrechnung + Artikel-Positionen.
5. Storno (für später Echtbetrieb), Feinschliff, Validator-Prüfung.

## 7. Entscheidungen (Martin 2026-12-17)

- **Lehrer immer als eigene Position** – auch bei Soloflügen in der Ausbildung, **genau gleich benannt** wie bei Flügen mit Lehrer an Bord (kein eigener Text wie „Betreuung“), siehe 7.1.
- **Rabatt wie im Altsystem**: Spalte „Rabatt %" in der Position, Einzelpreis ungekürzt.
- **Test-Adresse** für Probe-Mails: Martins Adresse (bestätigt), als Einstellung änderbar.
- **Layout 1:1 wie die Altsystem-Rechnung** (List & Label, Vorbild: aktuelle PDFs im Rechnungsarchiv).
- **Lehrer- und Flugzeugname wie in FlyRes** (Nachname des Lehrers, Flugzeugname aus den Stammdaten) – Abweichung vom
  Altsystem („González", „Sportstar") ist so gewollt, kein eigenes Rechnungs-Namensfeld.
- **E-Rechnung ist Pflichtziel.** Das Altsystem erzeugt heute PDF **plus getrennte XRechnung 3.0 (CII-Syntax,
  Profil EN 16931)** im Ordner OUTBOUND, das PDF selbst enthält kein XML. FlyRes: gleiche XRechnung-XML getrennt
  (wie bisher) **und** zusätzlich im PDF eingebettet (ZUGFeRD/Factur-X, sieht gleich aus).

### 7.1 Befund Soloflüge (Altsystem-Rechnungen 2025/2026)

| Flugart im Altsystem | Minutenpreis Flugzeug (Bsp. D-EASH ab 03/2026, netto) | Lehrer-Position |
|---|---|---|
| C Charter | 2,1288 € | – |
| A Ausbildung (mit Lehrer an Bord) | 2,7592 € (= Charter + 0,6304 € = 45 € brutto/Std.) | 0 € |
| S Ausbildung Solo | 2,7592 € (gleich wie A) | 0 € |

Gilt so für alle Flugzeuge: Der **Schulpreis** enthält den Lehrer (Charter + 45 € brutto/Std.), der
Charterpreis nicht. **Solo-Schulflüge zahlten den vollen Schulpreis**, also auch den Lehrer-Anteil
(Überwachung am Boden). FlyRes stellt das heute schon so dar: Flugzeug zum Charterpreis + eigene Lehrer-Position
(Flugart S ist „mit Lehrer" eingestellt) – Summe wie im Altsystem. **Entschieden:** bleibt so, gleiche Lehrer-Position
mit gleichem Text wie bei Flügen mit Lehrer an Bord.
