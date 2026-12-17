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

## Phase A – Kontrolle und Korrektur im Entwurf

- Entwurfspositionen ändern, ergänzen, löschen (Text, Menge, Preis, Rabatt); jede Änderung im Audit-Log.
- Landegebühr in der Position korrigieren → Betrag wird auch am Flug gespeichert (Flugbuch/Auswertungen stimmen).
  Die Position zeigt Regelwert und korrigierten Wert; bei Abweichung Hinweis „Regel prüfen" mit Sprung zur Regel
  des Platzes (neue Regel ab Datum anlegen). Zusätzlich Liste „Abweichungen je Platz" (Anzahl, Regel vs. korrigiert).
- Kontrollansicht im Abrechnungslauf: Hinweise je Entwurf (keine Regel, von Hand geändert, Betrag 0, Anschrift
  fehlt), Haken „kontrolliert" (Recht wie oben), Filter „noch nicht kontrolliert". Abschließen nur kontrolliert;
  jede spätere Änderung nimmt den Haken wieder weg.

## Phase C – Zahlungen und Guthaben

- `fres_payment`; Import aus dem Hauptbuch: Zahlungen (ZEU Überweisung, ZEB bar) und Vortrag 2015 (VDE).
- **Formel (geprüft 2026-12-17):** Kontostand = Vortrag + Zahlungen − Rechnungen (RA1). Der Vortrag wird
  **addiert**: 113 von 137 Konten mit Vortrag gehen damit genau auf 0 auf, mit umgekehrtem Vorzeichen keins.
- Abgleich je Kunde auf den Cent; Übersicht Kontostände (Guthaben/offen, filter- und sortierbar), Kontoauszug,
  Zahlung erfassen.

## Phase D – Kundensicht

„Mein Konto" (Web + iPhone-App): Kontostand, voller Kontoauszug, Rechnungen (PDF), „noch nicht abgerechnet
(voraussichtlich)". Auf der Rechnung Kontostand vorher/nachher, „durch Guthaben gedeckt" bzw. Zahlbetrag.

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
