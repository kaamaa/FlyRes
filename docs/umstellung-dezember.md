# Umstellung: Dezember-Abrechnung erstmals mit FlyRes

Stand: 2026-12-17. Ziel (Martin): Die Rechnungen für Dezember 2026 schreibt FlyRes, nicht mehr das Altsystem.
Rechnungen und Zahlungen gehen am **selben Stichtag** in den Echtbetrieb.

## Entscheidungen (Martin 2026-12-17)

| Thema | Entscheidung |
|---|---|
| Dezember-Flüge | werden in FlyRes erfasst und bestätigt – keine Übernahme aus dem Altsystem |
| Probelauf | Oktober und November mit den Altsystem-Rechnungen vergleichen („extrem wichtig") |
| Konten ohne Rechnungsdaten | Altlasten, dort fallen keine Rechnungen an (Chefin) |
| Einstellungen (Absender, Bank, Briefkopf, Mail) | prüfen wir selbst vor dem Umschalten |
| Rechnungsnummern | erste FlyRes-Nummer schließt an das Altsystem an bzw. eigener Bereich ohne Überschneidung |
| Steuerberater-Schnittstelle | später klären (heute viel Handarbeit) |
| Lieferschein, Vorauszahlungsrabatt | kommen vor – müssen noch gebaut werden |
| Vorauszahlungsrabatt | gilt nur, solange ein Guthaben da ist; wer keine Vorauszahlung hat, bekommt keinen Rabatt |
| Rabatt-Umfang | gilt auf die gesamten Flugkosten, also auch auf den Lehreranteil (gebaut 2026-12-17); nicht auf Landegebühren |
| Rabatt ohne Guthaben | soll nicht vorkommen → Auswertung „Rabatt ohne Guthaben" und Hinweis im Rechnungsentwurf |
| Lieferschein | Ablauf klärt Martin noch |
| E-Rechnung | ist geprüft |

## Schritte

1. **Vergleich Altsystem** (gebaut 2026-12-17): Abrechnung → Vergleich Altsystem bzw. `app:abrechnung:vergleich`.
   Rechnet die vom Altsystem abgerechneten Flüge mit den heutigen FlyRes-Preisen nach (nur lesend).
2. Abweichungen klären, Stammdaten korrigieren, Vergleich wiederholen.
3. Vorauszahlungsrabatt und Lieferschein bauen (Regeln mit Martin klären, s. u.).
4. Einstellungen prüfen, erste Rechnungsnummer und Stichtag festlegen.
5. Dezember-Flüge vollständig in FlyRes erfasst und geprüft?
6. Letzte Übernahme des Kundenkontos aus dem Altsystem (`app:altsystem:konto`) bis zum Stichtag, Kontostände abgleichen.
   Ab dem Stichtag Zahlungen nur noch in FlyRes.
7. Probe-Belege zurücksetzen, Betriebsart „echt", Dezember-Lauf: Entwürfe → Kontrolle → Abschließen → Versand.
8. „Mein Konto" für Kunden freigeben.

## Ergebnis Vergleich Oktober/November 2026 (Prod, 2026-12-17)

218 Flüge verglichen, 190 mit gleichem Betrag (99 davon Schulungsflüge, nur anders aufgeteilt: Altsystem Lehrer im
Flugzeugpreis, FlyRes eigene Position). Netto Altsystem 27.771,15 €, FlyRes 27.783,30 € (+12,15 €).

| Ursache | Flüge | Differenz |
|---|---|---|
| Rundung: Flugzeug und Lehrer einzeln gerundet | 18 | −0,02 € |
| Rabatt: Altsystem gibt ihn auch auf den Lehreranteil | 9 | +12,26 € |
| Flugzeug: Rundung | 1 | −0,01 € |

**Geklärt:** Der Rabatt gilt auch auf den Lehreranteil. Seither nur noch Cent-Rundungen (Differenz −0,07 €).

Januar–September (1.612 Flüge) zeigt mehr Abweichungen (u. a. 57 Flüge, bei denen das Altsystem kein Flugzeug
berechnet hat, 37 Schulungsflüge mit anderem Gesamtpreis, 26 mit anderem Rabatt) – auf der Seite ansehen.
Flüge ohne Flugzeugpreis: wenige Empfänger mit je einem Flugzeug, Ursache prüft Martin. Früher gültige Rabatte lassen
sich auf der Kundenseite nacherfassen. Listen mit Namen nur lokal: `app:abrechnung:vergleich … --csv=var/reports/….csv`.

## Befunde für die offenen Bausteine

- **Rabatte/Guthaben (Prod):** 44 Kunden haben einen festen Rabatt (41 × 5 %, 3 × 10 %); davon haben heute nur 6 ein
  Guthaben. 48 Kunden mit Guthaben haben keinen Rabatt. Auswertungen dazu: Abrechnung → Auswertungen.
- **Lieferscheine im Altsystem:** rund 20–35 im Jahr, nur Werft-Positionen (Arbeitsaufwand, Material), Summe 0, nicht im
  Hauptbuch und nie mit Flügen. Ablauf mit Martin klären.
