# Gesamtdesign: Flugbuch, Abrechnung und Rechnungsportal in FlyRes

Stand: 2026-12-16 · **Zur Abstimmung** · Grundlagen: `docs/fsm-uebernahme-analyse.md` (was FSM wirklich
leistet), `docs/fsm-datenmodell-entwurf.md` (Tabellen im Detail, Entscheidungen Abschnitt 9/10).
Dieses Dokument fasst alles zu **einem** Bild zusammen: Abläufe, Bildschirme, Regeln, Technik, Reihenfolge.
Die offenen Punkte zum Abstimmen stehen am Ende (Abschnitt 12).

---

## 1. Ziel in einem Satz

Was heute in FSM passiert – Flüge aus dem Bordbuch abtippen, abrechnen, Rechnung verschicken, Zahlungen
verbuchen, Kontostand führen – passiert künftig in FlyRes, **mandantenfähig**, mit möglichst wenig Tipparbeit,
weil FlyRes die Reservierungen schon kennt.

## 2. Der Ablauf im Überblick

```
 Reservierung ──► Flug erfassen ──► Flug prüfen ──► Abrechnen ──► Rechnung ──► Portal / Mail
 (gibt es schon)   (Buchhaltung,     (Landegebühr     (Entwurf je    (abschließen:  (Kunde sieht
                    aus Reservierung   da? Preise      Kunde, Sammel- Nummer, PDF,   Rechnung +
                    vorbelegt)         plausibel?)     rechnung)      E-Rechnung)    Kontostand)
                                                                           │
 Zahlung (Überweisung/bar) ──────────────────────────────────► Kundenkonto ◄┘
                                                              (Kontostand = Vortrag + Zahlungen − Rechnungen)
 Werkstatt/Shop: Artikel/freie Position ──► Rechnung (gleicher Weg ab „Rechnung")
```

## 3. Rollen und Rechte

| Wer | Darf |
|---|---|
| **Pilot / Kunde** | eigene Flüge, Rechnungen, Kontoauszug und Kontostand ansehen (Portal) |
| **Nur-Portal-Kunde** (z. B. Halter) | wie Pilot, aber nicht reservieren; erscheint nicht in Pilotenlisten |
| **Fluglehrer** | wie Pilot; *später optional:* eigene Schulflüge erfassen (landen als „erfasst", Buchhaltung prüft) |
| **Buchhaltung** (neues Recht) | Flüge erfassen/prüfen, abrechnen, Rechnungen abschließen/stornieren, Zahlungen buchen, Preise pflegen |
| **System-Admin** | alles von Buchhaltung + Abrechnung für den Mandanten einrichten (Absender, Nummernkreis, Texte) |

„Buchhaltung" ist ein **zusätzliches Recht** (`ROLE_BILLING`), das man einzelnen Konten gibt – nicht Teil der
Kette Pilot → Fluglehrer → Admin, denn nicht jeder Admin soll Rechnungen schreiben. System-Admins haben es
automatisch. Mandanten, bei denen die Abrechnung ausgeschaltet ist, sehen keinen dieser Menüpunkte.

Neue Menüpunkte (modernes Web, Design nach `docs/modern-design.md`):

| Menü | Für | Inhalt |
|---|---|---|
| **Mein Konto** | alle | Kontostand, Kontoauszug, Rechnungen, eigene Flüge |
| **Flugbuch** | Buchhaltung | Erfassen, Prüfen, Liste aller Flüge |
| **Abrechnung** | Buchhaltung | Abrechnungslauf, Rechnungen, Zahlungen, offene Posten |
| **Preise** | Buchhaltung | Flugzeuge, Lehrer, Rollzeit, Landegebühren, Artikel, Preisgruppen |

---

## 4. Flüge erfassen – Schwerpunkt

### 4.1 Ausgangslage

- Die Buchhaltung tippt heute **jeden Flug** aus dem Bordbuch ab, oft **2–3 Monate später** (Landegebühr-
  Rechnungen fremder Plätze werden abgewartet). 2025: ~2.400 Flüge.
- FlyRes kennt zu **2 von 3 Flügen** schon die Reservierung: Flugzeug, Pilot, Fluglehrer, Tag, Flugzweck,
  Startplatz. Ein Drittel wird ohne Reservierung geflogen.
- Eine Reservierung kann **mehrere Flüge** ergeben (Zwischenlandungen, mehrere Platzrunden-Blöcke).
- Das **Bordbuch liegt je Flugzeug** vor – die Buchhaltung arbeitet es Seite für Seite, chronologisch ab.

### 4.2 Grundidee: Arbeitsliste je Flugzeug und Zeitraum

Die Erfassung folgt dem Bordbuch: **Flugzeug + Monat wählen** → FlyRes zeigt alle vergangenen, nicht
stornierten Reservierungen dieses Flugzeugs **als vorbelegte Zeilen** in zeitlicher Reihenfolge. Die
Buchhaltung ergänzt pro Zeile nur, was **nur im Bordbuch steht**: Startzeit, Landezeit, Landeplatz,
Anzahl Landungen. Alles andere ist schon da.

```
 Flugbuch › Erfassen          Flugzeug [D-EREC ▾]   Monat [November 2026 ▾]   Offen: 23 · Erfasst: 41
 ┌─────────────────────────────────────────────────────────────────────────────────────────────────┐
 │ Reservierung        Pilot          Lehrer  Art  Start  Landung  von   nach  Ldg  Block  Status    │
 │ Di 04.11. 09–12     Müller, A.     JG      A    09:14  10:02    EDFV  EDFV   6   0:53   ✓ erfasst │
 │   └ Abschnitt 2     Müller, A.     JG      A    10:05  10:51    EDFV  EDFZ   1   0:48   ✓ erfasst │
 │ Di 04.11. 13–15     Schmidt, B.    –       C    [13:20][14:45]  EDFV [EDRY][ 1]   –     ○ offen   │
 │ Mi 05.11. 10–12     Weber, C.      PO      A    [     ][     ]  EDFV [    ][  ]   –     ○ offen   │
 │                                                     [kein Flug ▾]  [+ Abschnitt]                  │
 │ ─ Flug ohne Reservierung ─────────────────────────────────────────────── [+ Flug hinzufügen]     │
 └─────────────────────────────────────────────────────────────────────────────────────────────────┘
   [Alle offenen speichern]   Tastatur: Tab springt nur durch die gelben Felder, Enter = nächste Zeile
```

Vorbelegt aus der Reservierung bzw. abgeleitet:

| Feld | Woher |
|---|---|
| Flugzeug | Reservierung (bzw. gewählte Arbeitsliste) |
| Pilot / Rechnungsempfänger | „Reserviert für" (`owner_user_id`) |
| Fluglehrer | Fluglehrer der Reservierung |
| Flugart | Flugzweck der Reservierung (Schulung → A, Schulung Solo → S, Charter → C, Rundflug → R, Wartung → W) |
| Startplatz | Platz der Reservierung (95 % EDFV); bei Abschnitt 2 ff. = Landeplatz des vorigen Abschnitts |
| Datum | Tag der Reservierung |
| Landeplatz | Vorschlag = Startplatz (Platzrunden); Eingabe per ICAO mit Vorschlagsliste |
| Offblock / Onblock | **berechnet** aus Start/Landung + Rollzeit-Regel (Start − 3, Landung + 2 Min.; Werte mit „gültig ab") |
| Weiterflug ohne Abstellen („Touch and Go“ im Sprachgebrauch) | **vorgeschlagen**, wenn gleicher Pilot und Pause ≤ 5 Min. → kein Rollzuschlag vor dem Start, nur die Minuten nach der Landung (heute 2). **Bestätigt von Martin 2026-12-16**; FSM-Daten: ~1.400 Flüge seit 2021 so abgerechnet. Die Zahl der Landungen (Platzrunden) ändert den Zuschlag nicht. |
| Flug-/Blockzeit | berechnet; Anzeige sofort in der Zeile |

**Einzugeben bleiben je Flug 4 Werte:** Start, Landung, Landeplatz (wenn nicht Heimatplatz), Landungen.
Heute tippt die Buchhaltung je Flug rund 10 Felder.

### 4.3 Sonderfälle

| Fall | Lösung |
|---|---|
| **Mehrere Flüge zu einer Reservierung** | „+ Abschnitt" unter der Zeile: übernimmt Pilot, Lehrer, Flugart; Start = Landeplatz davor |
| **Flug ohne Reservierung** | „+ Flug hinzufügen": Pilot per Suche (Name/Kundennr.), Rest wie oben; FlyRes prüft, ob es doch eine passende Reservierung gibt („Meinten Sie die Reservierung von …?") |
| **Reserviert, aber nicht geflogen** | „kein Flug" (Wetter, Technik, nicht erschienen …) → Zeile verschwindet aus der Arbeitsliste. Kein Storno, keine Kosten – nur Vermerk. (Spätere No-Show-Auswertung kann darauf aufbauen.) |
| **Anderer Pilot als reserviert** | Pilot in der Zeile ändern; die Reservierung bleibt, wie sie war |
| **Reservierung zu kurz/lang** | egal – Zeiten kommen aus dem Bordbuch; Reservierungszeit nur als Orientierung |
| **Landegebühr noch unbekannt** (fremder Platz) | Flug wird gespeichert, Status „Landegebühr ausstehend"; wird erst abgerechnet, wenn der Betrag eingetragen ist |
| **Lehrer wechselt im Abschnitt** | Lehrer je Abschnitt änderbar |
| **Rundflug mit Gast** | Rechnungsempfänger ≠ Pilot: Feld „Rechnung an" (Standard = Pilot) |
| **Werkstattflug** | Flugart W, Rechnungsempfänger = Flugschule selbst (keine Rechnung) oder Halter |

### 4.4 Prüfungen bei der Erfassung (Warnung, kein Verbot)

- Zeiten überschneiden sich mit einem anderen Flug desselben Flugzeugs → rot.
- Landung vor Start, Flug länger als 6 h, Start mehr als 1 h außerhalb der Reservierung → gelb.
- Pilot ohne gültige Lizenz/Medical am Flugtag (FlyRes-Lizenzen) → gelb, Hinweis.
- Kein Preis für Flugzeug/Flugart am Flugtag hinterlegt → rot (sonst nicht abrechenbar).
- Flug liegt in einem bereits abgerechneten Zeitraum des Kunden → Hinweis.

### 4.5 Status eines Flugs

```
 erfasst ──► geprüft ──► abgerechnet (steht auf abgeschlossener Rechnung, unveränderbar)
    │           ▲
    └─► Landegebühr ausstehend ─┘
 gesperrt (bewusst nicht abrechnen, z. B. Klärung offen)
```

„Geprüft" setzt die Buchhaltung (einzeln oder „alle Flüge von D-EREC im November prüfen"). Abgerechnet
werden nur geprüfte Flüge. Änderungen an einem abgerechneten Flug gehen nur über Storno der Rechnung.

### 4.6 Später: Bordbuch fotografieren

Gleiche Arbeitsliste, aber die gelben Felder werden aus dem Foto vorgeschlagen (Texterkennung), mit Bild
daneben zum Vergleich. Nichts wird ohne Bestätigung übernommen. Technisch nur eine weitere Quelle
(`source='foto'`) – das Design oben trägt das bereits.

---

## 5. Preise

Alle Preise **netto**, mit **„gültig ab"**; maßgeblich ist immer das **Flugdatum** (nicht das
Erfassungsdatum). Nichts wird überschrieben – daraus entsteht automatisch die **Preishistorie**.

| Was | Regel |
|---|---|
| **Flugzeug** | Preis pro Minute je Flugzeug × Art (Charter / Schule) × Preisgruppe. Basis: Blockzeit. |
| **Fluglehrer** | **separat ausgewiesen** (entschieden 2026-12-16): Lehrerminuten (= Blockzeit, Briefing zählt nicht) × Lehrerpreis. Lehrerpreis einheitlich oder je Lehrer, mit „gültig ab". |
| **Preisgruppen** | z. B. Standard, Fluglehrer (chartern günstiger), Sonderpreis; je Kunde eine Gruppe. Fehlt ein Gruppenpreis → Standardpreis. |
| **Rollzeit** | Minuten vor Start / nach Landung, „gültig ab", optional je Platz oder Flugzeug |
| **Landegebühren** | Regelmodell (Platz, Flugzeug oder Gewichtsklasse, Lärmschutzklasse, Schule/Charter, Wochentag, Uhrzeit); Ergebnis ist ein **Vorschlag**, Buchhaltung kann ändern; ohne Regel kein Abschluss |
| **Artikel** | Preis je Artikel × Preisgruppe, „gültig ab"; freie Positionen ohne Artikel möglich |
| **Rabatt** | Prozent je Kunde (heute 5 % bei einzelnen Kunden) |
| **Vorauszahlungsrabatt** | *Entschieden Martin 2026-12-16: flexibel halten, nichts fest einbauen.* Beliebig viele **Rabattregeln** je Mandant, jede mit: Name, Mindestbetrag der Einzahlung (auch 0), Zahlungsarten (bar, Überweisung, … – Auswahl), Prozentsatz, rabattfähige Positionen (Flugzeug, Lehrer, Landegebühren, Artikel/Artikelgruppen – Auswahl), gültig ab/bis, aktiv. Beim Erfassen einer Einzahlung schlägt das System die passende Regel vor; die Buchhaltung kann sie abwählen, eine andere wählen oder Prozent/Budget für diese Einzahlung ändern. Die Einzahlung bekommt ein **Rabattbudget** (Standard = ihr Betrag, änderbar). Beim Abrechnen verbrauchen rabattfähige Positionen das Budget (älteste Einzahlung zuerst), eine nur teilweise gedeckte Position wird anteilig rabattiert; **Budget 0 → Rabatt fällt automatisch weg**. Storno der Einzahlung nimmt das Restbudget weg. Rechnung und Kundenkonto zeigen Rabatt und Restbudget. Der feste Rabatt je Kunde (aus FSM, 46 Kunden) bleibt als eigene Möglichkeit; ob sich fester und Vorauszahlungsrabatt addieren oder der höhere gilt, ist eine Einstellung. Startwert als Beispielregel: ab 1.000 €, alle Zahlungsarten, 5 %, nur Flugzeug – frei änderbar. FSM-Befund: fester Rabatt meist nur auf den Flugzeugpreis, nicht an Einzahlungen gekoppelt. |

**Folge „Lehrer separat":** Schulflug = Flugzeug zum *Charterpreis* (oder eigener Schulpreis, falls gewünscht –
Abschnitt 12) + Lehrerposition. Heute ist der Lehrer mit 0,63 €/Min. im Schulpreis enthalten; der neue
Lehrerpreis ersetzt diesen Aufschlag. Für Kunden ändert sich der Gesamtbetrag nicht, wenn Lehrerpreis =
bisheriger Aufschlag (0,63 €/Min. netto = 37,80 €/h netto).

Preispflege: eine Seite **Preise** mit Reitern Flugzeuge · Lehrer · Rollzeit · Landegebühren · Artikel ·
Preisgruppen. Jede Zeile zeigt den aktuellen Preis, darunter aufklappbar die Historie. Neuer Preis = „Neuer
Preis ab …" (alter bleibt bis zum Vortag gültig).

---

## 6. Abrechnen und Rechnungen

### 6.1 Abrechnungslauf

```
 Abrechnung › Neuer Lauf     Flüge bis [30.11.2026]   Kunden [alle ▾]   [Entwürfe erzeugen]
 ┌──────────────────────────────────────────────────────────────────────────────────────────┐
 │ Kunde            Flüge  Lehrer  Ldg.   Artikel  Betrag      Kontostand nachher  Hinweise  │
 │ Müller, A.         7     5       9      –        612,40 €    + 1.020,00 €       –         │
 │ Schmidt, B.        2     –       2      –        298,10 €    −   298,10 €       –         │
 │ Weber, C.          4     4       4      1        455,00 €    −    55,00 €       Ldg. ausst.│
 └──────────────────────────────────────────────────────────────────────────────────────────┘
   [Ausgewählte abschließen und versenden]
```

- Erzeugt **Entwürfe**: je Kunde eine (Sammel-)Rechnung mit allen geprüften, noch nicht abgerechneten
  Flügen bis zum Stichtag, sortiert nach Datum. Kunden ohne Sammelrechnung → je Flugtag eine Rechnung.
- Positionen je Flug: Flugzeug (Min. × Preis), Lehrer (Min. × Preis), Landungen (Anzahl × Gebühr je Platz).
- Entwürfe sind frei änderbar (Text, Menge, Preis, Position löschen/ergänzen) – jede Änderung protokolliert.
- **Abschließen** (einzeln oder alle ausgewählten): Nummer vergeben, Anschrift kopieren, PDF + E-Rechnung
  erzeugen und archivieren, Flüge auf „abgerechnet", Rechnung im Portal sichtbar, Mail an den Kunden.

### 6.2 Einzelrechnung (Werkstatt, Shop, Sonstiges)

„Neue Rechnung" → Kunde wählen → Positionen aus Artikeln (Suche nach Kürzel/Name) oder frei
(Text, Menge, Einheit, Preis, MwSt). Optional offene Flüge des Kunden dazunehmen. Danach wie 6.1.
Lieferschein = gleiches Formular, Art „Lieferschein", ohne Betrag im Kontostand.

**FlyRes ist das Rechnungssystem des ganzen Vereins, nicht nur der Flugschule** (Martin 2026-12-16): Ersatzteile,
Werkstatt, Shop-Artikel, Barverkäufe und Flüge laufen alle über denselben Nummernkreis, dieselbe Rechnung und
dasselbe Kundenkonto. Käufer sind Flugschüler und Piloten (Konto mit Login) **oder unabhängige Personen und
Firmen** (Kunde ohne Login).

- **Artikel auf die Monatsrechnung:** Verkäufe an Piloten/Schüler können als *offene Position* am Kunden erfasst
  werden (Datum, Artikel, Menge, Preis) und landen beim nächsten Abrechnungslauf mit auf der Rechnung – genau
  wie offene Flüge. Alternativ sofort als Einzelrechnung.
- **Barverkauf** (Altsystem Art B): Rechnung, die beim Abschließen gleich als **bar bezahlt** gebucht wird
  (Zahlung + Kassenbuchung in einem Schritt, Beleg für den Kunden). Gleicher Nummernkreis.
- **Laufkunde / unabhängige Person:** im Formular „Neuer Kunde" direkt anlegen (Name, Anschrift, optional
  USt-IdNr./Firma, Zugangsart „keiner"). Für Kleinstbeträge bar auch **ohne Kundenkonto** möglich (Altsystem:
  10 von 26 Barverkäufen ohne Kunde) – Anschrift steht dann nur auf der Rechnung. E-Rechnung an Firmen
  braucht Anschrift und ggf. Leitweg-ID/USt-IdNr.
- **Angebot / Auftrag** (Altsystem A und C, Werkstatt): gleiches Formular ohne Nummer im Rechnungskreis und
  ohne Wirkung aufs Konto; „in Rechnung umwandeln" übernimmt die Positionen. Eigener Nummernkreis (z. B. `A…`).
- **Lieferschein** (Art L) wie oben.

### 6.3 Regeln (GoBD)

- Nummer: fortlaufend, lückenlos, je Mandant und Jahr (Format einstellbar, Standard `JJNNNN` wie FSM: 260001).
  Vergabe erst beim Abschließen, in einer Transaktion mit Sperre (keine doppelten, keine Lücken durch Entwürfe).
- Abgeschlossen = unveränderbar. Korrektur: **Storno** (vollständiger Gegenbeleg mit eigener Nummer, Verweis
  auf das Original; Flüge werden wieder „geprüft" und können neu abgerechnet werden) oder **Gutschrift**
  (Teilbetrag).
- Kopie der Anschrift und aller Preise in der Rechnung; spätere Stammdatenänderungen wirken nicht zurück.
- PDF und XML werden **einmal** erzeugt, mit Prüfsumme gespeichert und nie neu erzeugt.
- Pflichtangaben, Aufbewahrung, E-Rechnungs-Fristen: mit Steuerberater bestätigen (Steuerschnittstelle
  bewusst **später**, entschieden 2026-12-16).

### 6.4 Rechnungsdokument

- Layout an die heutige FSM-Rechnung angelehnt (Absender, Logo, Kunde, Positionstabelle, MwSt je Satz,
  Kontostand vorher/nachher, Zahlungshinweis bzw. „durch Guthaben gedeckt", Bankverbindung, Fußtext).
- Format **ZUGFeRD** (PDF/A-3 mit eingebettetem XRechnung-XML) für alle – Privatkunden sehen ein normales
  PDF, Firmenkunden bekommen die gesetzliche E-Rechnung.

---

## 7. Kundenkonto und Zahlungen

- **Kontostand = Saldovortrag + Zahlungen − abgeschlossene Rechnungen (+ Gutschriften/Stornos).** Wird immer
  berechnet, nie gespeichert. Genau wie FSM.
- **Zahlung erfassen:** Kunde, Datum, Betrag, Art (Überweisung, bar, …), Text, optional Rechnung. Vorauszahlungen
  ohne Rechnung sind normal (viele Kunden haben Guthaben).
- **Kasse:** Barzahlungen einer Kasse zuordnen (Haupt-/Handkasse), Kassenbestand.
- **Kontoauszug** je Kunde: Datum, Vorgang, Betrag, laufender Saldo – gleiche Ansicht für Buchhaltung und Portal.
- **Offene Posten:** Liste aller Kunden mit negativem Kontostand, ältester offener Betrag, Tage überfällig.
- **„Noch nicht abgerechnet" (Schätzung):** vergangene Reservierungen ohne erfassten Flug + erfasste, noch
  nicht abgerechnete Flüge, mit aktuellen Preisen bewertet, klar als „voraussichtlich" gekennzeichnet (wegen
  der 2–3 Monate späten Erfassung nie genau).
- Später: Bankauszug importieren (CAMT/CSV) und Zahlungen automatisch zuordnen; Mahnwesen.

---

## 8. Rechnungsportal (Kundensicht)

Web (Menü „Mein Konto") und iPhone-App, gleiche Daten über die API:

```
 Mein Konto                                     Kontostand  + 1.020,00 €  (Guthaben)
                                                 noch nicht abgerechnet: voraussichtlich ca. 7 Flüge
 [Rechnungen]  [Kontoauszug]  [Meine Flüge]
 ┌──────────────────────────────────────────────────────────────┐
 │ 261234  30.11.2026  Flugrechnung November   612,40 €  ⬇ PDF  │
 │ 261150  31.10.2026  Flugrechnung Oktober    455,00 €  ⬇ PDF  │
 └──────────────────────────────────────────────────────────────┘
```

- Neue Rechnung → Mail „Neue Rechnung im Portal" mit Link; Anhang zusätzlich je Kunde einstellbar (Standard:
  wie heute „Rechnung per Mail" aus FSM übernehmen).
- Abruf wird protokolliert (bereitgestellt am, angesehen am, heruntergeladen am).
- Nur-Portal-Kunden (Halter, Werkstattkunden) bekommen per Einladungslink (gibt es schon) einen Zugang.
- „Meine Flüge": eigene erfasste Flüge mit Zeiten – Piloten können ihr Flugbuch abgleichen.

---

## 9. Technik

| Thema | Entscheidung / Vorschlag |
|---|---|
| Tabellen | wie `docs/fsm-datenmodell-entwurf.md`, aktualisiert: Kundendaten an `FRes_accounts` (bzw. 1:1 `fres_account_billing`), dazu Tabellen für Preisgruppen, Lehrer-, Rollzeit- und Landegebühr-Regeln; Reservierung bekommt `capture_state` (leer / `kein_flug`) für die Arbeitsliste |
| Geld | `DECIMAL`, Rechnen mit `bcmath` bzw. ganzzahlig in Cent; Rundung je Position kaufmännisch, MwSt je Satz auf die Summe |
| Preisermittlung | ein Dienst `PriceCalculator` (Flug + Datum + Kunde → Positionen); überall derselbe – Vorschau, Entwurf, Portal-Schätzung |
| Nummernkreis | eigene Tabelle, `SELECT … FOR UPDATE` in der Abschluss-Transaktion |
| PDF | Twig-Vorlage → PDF (z. B. dompdf/mPDF), ZUGFeRD-XML und PDF/A-3 mit `horstoeko/zugferd` (verbreitete PHP-Bibliothek) – vor der Wahl kurz prüfen |
| Archiv | Dateien unter `var/invoices/<mandant>/<jahr>/` (außerhalb `public/`), Download nur über Controller mit Rechteprüfung; liegt im FlyRes-Ordner → **Plesk-Sicherung und tägliches Backup erfassen es** |
| Mail | Symfony Mailer erst **nach** erfolgreichem Commit (Vorarbeit „Mail nach Commit") |
| API | `/api/account/balance`, `/api/account/statement`, `/api/invoices`, `/api/invoices/{id}/pdf`, `/api/flights/mine` für die PWA |
| Rechte | `ROLE_BILLING`; jede Abfrage filtert nach Mandant; Portal nur eigene Daten |
| Protokoll | Audit-Log: Flug erfasst/geändert, Rechnung abgeschlossen/storniert, Zahlung gebucht, Preis geändert |
| Tests | Preisberechnung (Unit, mit FSM-Beispielen), Nummernkreis (parallel), Unveränderbarkeit, Mandantentrennung, Portal sieht nur Eigenes, Kontostand-Abgleich FSM |

## 10. Datenübernahme aus FSM (nur Mandant ASW)

1. **Zuordnungsliste Kunden** (FSM-Kundennr. ↔ FlyRes-Konto) automatisch vorbelegen (Mail, Name), Martin prüft;
   fehlende Kunden als Konten ohne Zugang anlegen. Vorher doppelte FlyRes-Konten zusammenführen.
2. **Stammdaten:** Flugarten, Artikel, Preise **mit Historie** (aus den Rechnungen abgeleitet, Martin bestätigt),
   Landegebühren (als einfache Regeln je Platz/Flugzeug/Schule-Charter/Wochentag), Rollzeit-Regeln (+3 bis 2021,
   +5 ab 2022, Klärung November 2026).
3. **Bewegungsdaten:** alle Flüge seit 2013 (Verknüpfung zur Reservierung, wo eindeutig), alle Rechnungen mit
   Positionen und PDFs (lesend, „aus FSM übernommen"), alle Zahlungen und Saldovorträge.
4. **Abnahme:** Kontostand je Kunde centgenau = FSM; Flug- und Rechnungsanzahl je Jahr = FSM; Stichproben.
5. **Umstellung zum Stichtag** (Vorschlag: Monatsanfang nach einem Abrechnungslauf in FSM): offene Flüge und
   vorläufige Belege aus FSM werden als *erfasste* Flüge übernommen und in FlyRes abgerechnet; Nummernkreis
   zählt ab der letzten FSM-Nummer weiter.
6. Werkzeug: `tools/fsm-import/` (liest dBASE direkt), wiederholbar gegen Kopie, Probelauf auf lokaler DB,
   dann Prod nach Backup – Vorgehen wie bei allen Prod-Änderungen.

## 11. Umsetzung in Stufen

Jede Stufe ist für sich nutzbar und wird einzeln abgestimmt, getestet und hochgeladen (SQL vor Code).

| Stufe | Inhalt | Nutzen danach |
|---|---|---|
| **0 Vorarbeiten** | doppelte Konten zusammenführen; Buchungsstatus als Enum; Mail erst nach Commit; Recht `ROLE_BILLING`; Abrechnung je Mandant an/aus | saubere Basis |
| **1 Stammdaten & Preise** | Kundenfelder an Konten (+ Zugangsart), Preisgruppen, Flugarten, Preise mit Historie, Rollzeit, Landegebühr-Regeln, Artikel; Import Stammdaten + Kunden-Zuordnung | Preise sind in FlyRes gepflegt |
| **2 Flugbuch** | Arbeitsliste je Flugzeug/Monat aus Reservierungen, Abschnitte, „kein Flug", Prüfungen, Status; Import aller FSM-Flüge | Buchhaltung kann **parallel zu FSM** in FlyRes erfassen und vergleichen |
| **3 Rechnungen** | Abrechnungslauf, Einzelrechnung (Ersatzteile, Werkstatt, Shop), offene Artikel-Positionen am Kunden, Barverkauf, Laufkunden, Angebot/Lieferschein, Abschluss, Nummernkreis, PDF/ZUGFeRD, Archiv, Storno/Gutschrift; Import **aller** Altbelege (R, T, B, G, L, A, C) | Rechnungen aus FlyRes (Probebetrieb) |
| **4 Konto & Zahlungen** | Zahlungen, Kasse, Kontostand, Kontoauszug, offene Posten; Import Hauptbuch; Saldo-Abnahme | FSM-Abrechnung kann abgeschaltet werden |
| **5 Portal** | Mein Konto (Web + iPhone), Mail mit Link, Abrufprotokoll, Einladung Nur-Portal-Kunden | Kunden sehen alles selbst |
| **6 Umstellung** | Stichtag, Restübernahme, FSM nur noch lesend | FSM abgelöst |
| später | Bordbuch-Foto, Bankimport, Mahnwesen, Steuerschnittstelle (DATEV o. ä.), Wartung/Teile, Fluglehrer erfassen selbst | |

Stufe 2 bringt schon ohne Rechnungen Nutzen: Die Buchhaltung kann die Erfassung in FlyRes ausprobieren,
während FSM weiter abrechnet, und wir vergleichen Flugzeiten/Beträge.

---

## 12. Zum Abstimmen

| # | Frage | Vorschlag |
|---|---|---|
| A | Erfassung als **Arbeitsliste je Flugzeug + Monat** (Bordbuch-Reihenfolge) | ja |
| B | Je Flug nur **Start, Landung, Landeplatz, Landungen** eintippen, Rest aus Reservierung/Regeln | ja |
| C | „**kein Flug**" an der Reservierung vermerken (nur für die Arbeitsliste, keine Kosten) | ja |
| D | Neues Recht **Buchhaltung** statt „alle Admins" | ja |
| E | Schulflug nach Trennung: Flugzeug zum **Charterpreis** + Lehrerposition | **entschieden 2026-12-16 (Martin):** keine Schulpreise fürs Flugzeug; Lehrer 45 € brutto/Std. ab 01.03.2026 (= bisherige Differenz Schul-/Charterpreis bei allen Flugzeugen). **Offen:** Soloflüge in der Ausbildung zahlten in FSM den Schulpreis (Aufschlag ohne Lehrer) – künftig nur Flugzeug oder eigener Aufschlag? |
| F | Lehrerpreis **einheitlich** (mit Ausnahmen je Lehrer möglich) | ja |
| G | Sammelrechnung **monatlich** per Abrechnungslauf (heute: unregelmäßig) | Lauf frei wählbar, Empfehlung monatlich |
| H | Rechnung im Portal + Mail mit Link; **Anhang nur, wo heute „Rechnung per Mail"** gesetzt ist | ja |
| I | **ZUGFeRD für alle** Rechnungen | ja |
| J | Reihenfolge der Stufen 0–6 | wie Abschnitt 11, Start mit Stufe 0 + 1 |
| K | Fluglehrer erfassen ihre Schulflüge **später** selbst (Buchhaltung prüft) | später |
