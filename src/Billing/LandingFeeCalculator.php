<?php

namespace App\Billing;

use App\Entity\Billing\BillingConst;
use App\Entity\Billing\LandingFeeRule;

/**
 * Ermittelt die Landegebuehr fuer eine Landung aus den Regeln eines Platzes (docs/fsm-datenmodell-entwurf.md 10.4).
 *
 * Eine Regel passt, wenn alle ihre gesetzten Bedingungen erfuellt sind (Datum, Wochentag, Uhrzeit,
 * Schule/Charter, Flugzeug, MTOW-Bereich, Laermschutzklasse). Leere Bedingung = gilt fuer alle.
 * Von mehreren passenden Regeln gewinnt die spezifischste; bei Gleichstand die mit dem spaeteren
 * "gueltig ab". Das Ergebnis ist immer ein Vorschlag – die Buchhaltung kann den Betrag aendern.
 * Reine Berechnung ohne Datenbank: Die Regeln werden uebergeben.
 */
final class LandingFeeCalculator
{
    /**
     * Sucht die passende Regel und rechnet den Betrag netto und brutto aus.
     *
     * @param iterable<LandingFeeRule> $rules     Regeln des Mandanten fuer diesen Platz
     * @param \DateTimeImmutable       $landingAt Datum und Uhrzeit der Landung
     * @param string|null              $rateKind  charter oder school (null = unbekannt, nur Regeln fuer beide passen)
     * @return array{rule: ?LandingFeeRule, net: ?string, gross: ?string, netExact: ?string, candidates: list<LandingFeeRule>}
     *         rule/net/gross null = keine passende Regel; net/gross je Landung auf Cent, netExact ungerundet; candidates = alle passenden, beste zuerst
     */
    public static function calculate(iterable $rules, \DateTimeImmutable $landingAt, ?string $rateKind, ?int $aircraftId, ?int $mtowKg, ?string $noiseClass): array
    {
        $matches = [];
        foreach ($rules as $r) {
            if (self::matches($r, $landingAt, $rateKind, $aircraftId, $mtowKg, $noiseClass)) {
                $matches[] = $r;
            }
        }
        usort($matches, static fn (LandingFeeRule $a, LandingFeeRule $b) =>
            [self::specificity($b), $b->getValidFrom(), $b->getId()] <=> [self::specificity($a), $a->getValidFrom(), $a->getId()]);

        $best = $matches[0] ?? null;
        if ($best === null) {
            return ['rule' => null, 'net' => null, 'gross' => null, 'netExact' => null, 'candidates' => []];
        }
        [$net, $gross] = self::netGross($best);

        return ['rule' => $best, 'net' => $net, 'gross' => $gross, 'netExact' => self::netExact($best), 'candidates' => $matches];
    }

    /** Prueft, ob eine Regel auf die Landung passt (alle gesetzten Bedingungen erfuellt). */
    public static function matches(LandingFeeRule $r, \DateTimeImmutable $at, ?string $rateKind, ?int $aircraftId, ?int $mtowKg, ?string $noiseClass): bool
    {
        if ($r->isSuperseded()) {
            return false;
        }
        $day = $at->setTime(0, 0);
        if ($r->getValidFrom() > $day || ($r->getValidTo() !== null && $r->getValidTo() < $day)) {
            return false;
        }
        if (!str_contains($r->getWeekdays(), $at->format('N'))) {
            return false;
        }
        $time = $at->format('H:i');
        if ($r->getTimeFrom() !== null && $time < $r->getTimeFrom()->format('H:i')) {
            return false;
        }
        if ($r->getTimeTo() !== null && $time >= $r->getTimeTo()->format('H:i')) {
            return false;
        }
        if ($r->getRateKind() !== null && $r->getRateKind() !== $rateKind) {
            return false;
        }
        if ($r->getAircraftId() !== null && $r->getAircraftId() !== $aircraftId) {
            return false;
        }
        if ($r->getMtowFrom() !== null || $r->getMtowTo() !== null) {
            if ($mtowKg === null
                || ($r->getMtowFrom() !== null && $mtowKg < $r->getMtowFrom())
                || ($r->getMtowTo() !== null && $mtowKg > $r->getMtowTo())) {
                return false;
            }
        }
        if ($r->getNoiseClass() !== null && strcasecmp($r->getNoiseClass(), (string) $noiseClass) !== 0) {
            return false;
        }

        return true;
    }

    /**
     * Liefert, wie genau eine Regel ist: konkretes Flugzeug vor Gewichtsklasse vor Laermschutz vor
     * Schule/Charter vor Uhrzeit vor Wochentagen. Hoeher = spezifischer.
     */
    public static function specificity(LandingFeeRule $r): int
    {
        return ($r->isFlat() ? 64 : 0)
            + ($r->getAircraftId() !== null ? 32 : 0)
            + (($r->getMtowFrom() !== null || $r->getMtowTo() !== null) ? 16 : 0)
            + ($r->getNoiseClass() !== null ? 8 : 0)
            + ($r->getRateKind() !== null ? 4 : 0)
            + (($r->getTimeFrom() !== null || $r->getTimeTo() !== null) ? 2 : 0)
            + ($r->getWeekdays() !== '1234567' ? 1 : 0);
    }

    /**
     * Rechnet den Regelbetrag in netto und brutto um (je nachdem, wie er erfasst ist), auf Cent gerundet.
     *
     * @return array{0: string, 1: string} [netto, brutto] mit zwei Nachkommastellen
     */
    public static function netGross(LandingFeeRule $r): array
    {
        $cents  = (int) round(((float) $r->getPrice()) * 100);
        $factor = 1 + ((float) $r->getVatRate()) / 100;
        if ($r->getPriceBasis() === BillingConst::PRICE_GROSS) {
            $gross = $cents;
            $net   = (int) round($cents / $factor);
        } else {
            $net   = $cents;
            $gross = (int) round($cents * $factor);
        }

        return [self::money($net), self::money($gross)];
    }

    /**
     * Netto je Landung ungerundet (5 Nachkommastellen) – für die Rechnungszeile, die erst Anzahl × Preis rundet
     * (z. B. Pauschale 4,58333 € × 6 Landungen = 27,50 €).
     */
    public static function netExact(LandingFeeRule $r): string
    {
        if ($r->getPriceBasis() !== BillingConst::PRICE_GROSS) {
            return number_format((float) $r->getPrice(), 5, '.', '');
        }

        return number_format(((float) $r->getPrice()) / (1 + ((float) $r->getVatRate()) / 100), 5, '.', '');
    }

    /** Wandelt Cent in einen Betrag mit zwei Nachkommastellen ("1250" -> "12.50"). */
    private static function money(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100);
    }
}
