# Abrechnung – nächste Phasen (Konzept)

Stand: 2026-12-17, **nur Konzept, noch nicht umgesetzt**. Baut auf `docs/abrechnung-gesamtdesign.md` und
`docs/stufe3a-rechnungen-plan.md` auf.

## Reihenfolge (Martin 2026-12-17)

**A Kontrolle/Korrektur → C Guthaben/Zahlungen → D Kundensicht + Kontostand auf der Rechnung → B Werft/Shop**
→ danach Storno, KoSIT-Prüfung, Vorauszahlungsrabatt, gemeinsamer Echtbetrieb von Rechnungen **und** Zahlungen
(gleicher Stichtag, sonst fehlen FlyRes-Rechnungen im Hauptbuch des Altsystems).

## Entscheidungen (Martin 2026-12-17)

| Thema | Entscheidung |
|---|---|
| Landegebühr-Korrektur | **in der Rechnung** (Entwurfsposition); zugleich prüfen, ob die Landegebühr-Regel noch stimmt |
| Haken „kontrolliert" | wichtig; setzen darf nur, wer die Berechtigung hat (System-Admin) |
| Shop | feste Artikelliste mit Preisen; Shop-Verkäufe kommen auf die **Monatsrechnung** |
| Kundensicht | **voller Kontoauszug** und „noch nicht abgerechnet" |
| Priorität | Guthaben vor Shop/Werft |

## Phase A – Kontrolle und Korrektur im Entwurf (lokal umgesetzt 2026-12-17)

SQL: `sql/2026-12-rechnungen-kontrolle.sql` (checked_at/by am Beleg, rule_price und edited_at/by an der Position).
Code: `src/Billing/DraftEditor.php`, Recht `BILLING_CHECK` (System-Admin), Belegansicht als Bearbeitungstabelle.

- Entwurfspositionen ändern, ergänzen, löschen (Text, Menge, Einheit, Preis, Rabatt, MwSt); jede Änderung im Audit-Log.
- Landegebühr in der Position korrigieren. Die Position zeigt den Regelwert (beim Erstellen gespeichert); bei
  Abweichung Hinweis „stimmt die Regel noch?" mit Sprung zu den Regeln des Platzes. Auf dem Reiter Landegebühren
  steht die Liste „In Rechnungen korrigierte Landegebühren" (je Platz: Regel, korrigiert auf, Anzahl, zuletzt; 12 Monate).
- Der korrigierte Betrag wird **beim Abschließen im Echtbetrieb** auch am Flug gespeichert (Status „manuell").
  Im Probebetrieb bleiben die Flüge unverändert, damit „Zurücksetzen" wirklich alles zurücknimmt.
- Hinweise je Entwurf (keine Regel, Landegebühr abweichend, von Hand geändert/ergänzt, Betrag 0, Anschrift
  unvollständig, Summe ≤ 0). Haken „Kontrolliert" bzw. „Kontrolliert & nächster" (springt zum nächsten offenen
  Entwurf). Abschließen nur kontrolliert; „Kontrollierte abschließen" im Lauf lässt die übrigen liegen und meldet sie.
  Jede Änderung nimmt den Haken wieder weg. Abrechnungslauf zeigt je Entwurf „kontrolliert/offen" und „x von y".

## Phase C – Zahlungen und Guthaben (lokal umgesetzt 2026-12-17)

SQL: `sql/2026-12-kundenkonto.sql` (Tabelle `fres_ledger_entry`). Code: `src/Billing/Ledger.php`,
`src/Legacy/LedgerImporter.php`, Befehl `app:altsystem:konto`, Seiten unter Abrechnung → Konten.

- Statt einer reinen Zahlungstabelle ein **Kundenkonto wie das Hauptbuch**: jede Bewegung eine Buchung (Rechnung −Brutto,
  Zahlung +, Vortrag, Korrektur). Grund: Die Rechnungsbuchungen im Hauptbuch weichen bei 756 Belegen um Cent-Rundungen
  von den Belegsummen ab (7 Belege mehr als 1 €) – nur so stimmt jeder Kontostand genau mit dem Altsystem.
- Import aus dem Hauptbuch: RA1 (mit Beleg verknüpft, alle 14.945 gefunden), ZEU Überweisung, ZEB bar, VDE Vortrag.
  Wiederholbar (Schlüssel je Buchung) – bis zur Umstellung immer wieder nachziehen. Altkunden ohne FlyRes-Konto behalten
  ihre Kundennummer (18 davon mit Kontostand ≠ 0, Bericht `var/altsystem-import/konto-1.md`).
- FlyRes bucht beim Abschließen die Rechnung aufs Konto; Zahlungen werden auf dem Kontoauszug erfasst (Datum, Betrag, Art,
  optional Rechnungsnummer, Text) und nur storniert, nie gelöscht. Im Probebetrieb zählen Probe-Rechnungen und erfasste
  Zahlungen nicht (sichtbar markiert, „Zurücksetzen" entfernt sie).
- **Formel (geprüft 2026-12-17):** Kontostand = Vortrag + Zahlungen − Rechnungen (RA1). Der Vortrag wird
  **addiert**: 113 von 137 Konten mit Vortrag gehen damit genau auf 0 auf, mit umgekehrtem Vorzeichen keins.
- Abgleich je Kunde auf den Cent; Übersicht Kontostände (Guthaben/offen, filter- und sortierbar), Kontoauszug,
  Zahlung erfassen.

## Phase D – Kundensicht (lokal umgesetzt 2026-12-17)

SQL: `sql/2026-12-kundensicht.sql`. Code: `src/Billing/CustomerAccount.php`, `MyAccountController`, Seite `/web/mein-konto`.

- **Nur im Web**, nicht in der iPhone-App (Entscheidung Martin: die App ist nur für Reservierungen).
- „Mein Konto": Kontostand, noch nicht abgerechnete Flüge (erfasst/geprüft) mit Kosten nach aktuellen Preisen,
  „danach voraussichtlich", eigene Rechnungen als PDF, Kontoauszug mit laufendem Kontostand. Nur echte, gültige Daten –
  nie Probe-Buchungen oder Probe-Rechnungen.
- Reservierungen ohne eingetragenen Flug (ab Vormonat, höchstens 12 Std.) nur als Liste **ohne Betrag**: geflogen wird
  im Schnitt nur die Hälfte der reservierten Zeit (Prod 2026: 71 von 141 Min.), Mehrtagesreservierungen verzerren zusätzlich.
- Freigabe über den Schalter „Kundensicht" in den Einstellungen; vorher sehen System-Admins ihr eigenes Konto als Vorschau.
- Rechnung: „Kontostand alt / neu" wie im Altsystem (graue Box über dem Fußtext; Altsystem druckt sie auf allen
  Rechnungen). Wird beim Abschließen aus dem Kundenkonto festgehalten (`fres_invoice.balance_before/_after`),
  in der Entwurfsvorschau mit dem heutigen Stand. Im Probebetrieb zählt nur der echte Stand.
- Rechnungserstellung und -verbuchung sind nicht an den Monatslauf gebunden: jede Rechnung wird beim Abschließen
  einzeln gebucht. Freie Einzelrechnung (Werkstatt, Individuelles) kommt als Nächstes (aus Phase B vorgezogen).

## Phase B – Werft und Shop

- Einzelrechnung: Kunde wählen oder neu anlegen, freie Positionen, Textzeilen, Artikel; „aus alter Rechnung kopieren".
- Shop: Artikelliste pflegen; Verkauf als offene Position am Kunden → nächste Monatsrechnung.
- Lieferschein (wird noch genutzt, s. u.), Angebot/Auftrag und Barverkauf vorerst nicht.

## Befunde aus den Daten (2026-12-17)

- Landegebühren 2026 im Altsystem: 330 Positionen von Hand geändert, 52 Plätze ohne Tabellenpreis.
- Rechnungen ohne Flug seit 2025: 454 (Ø 637 € brutto), davon Werft ca. 50–65 im Jahr; Shop meist eigene Rechnungen.
- Belegarten Altsystem: Lieferschein 17–37 im Jahr, 2026 noch 22 (letzter 30.11.2026, meist Teile zur Reparatur/
  Versand); Angebot zuletzt 01/2023, Auftrag 10/2022, Barverkauf 04/2024, Gutschrift 12/2025 (1 Stück).
- Kontostände Altsystem: 58 Kunden mit Guthaben (zusammen 11.198 €; 3 über 1.000 €, 46 unter 100 €, 26 seit vor
  2024 ohne Buchung), 73 mit offenem Betrag (zusammen 34.312 €). Namensliste nur lokal
  (`var/altsystem-import/guthaben-1.md`).
