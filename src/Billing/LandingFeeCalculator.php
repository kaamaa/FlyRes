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

    /** Text für eine Regel, die nie greift, weil genauere Regeln vorgehen. */
    public const UNUSED = 'wird zurzeit nie angewendet (andere Regeln gehen vor)';
    /** Text für eine Regel, die nie greift, weil eine Pauschale am Platz gilt. */
    public const UNUSED_FLAT = 'nicht verwendet – es gilt die Pauschale';

    /**
     * Wann greift eine Regel wirklich? Spielt eine Woche (Viertelstunden) am Stichtag durch und sammelt die Zeiten,
     * in denen genau diese Regel gewinnt – je Charter/Schule. Liefert null, wenn das mit den eigenen Bedingungen
     * übereinstimmt (nichts zu erklären), sonst einen Text wie „Charter: Sa, So · Schule: Sa ab 13:00, So"
     * bzw. „wird zurzeit nie angewendet". Für Regeln, die am Stichtag nicht gelten, ebenfalls null.
     * @param iterable<LandingFeeRule> $rules alle Regeln desselben Platzes
     */
    public static function effective(LandingFeeRule $r, iterable $rules, \DateTimeImmutable $day): ?string
    {
        $ref = max($day->setTime(0, 0), $r->getValidFrom());
        if ($r->isSuperseded() || ($r->getValidTo() !== null && $r->getValidTo() < $ref)) {
            return null;
        }
        // nur Regeln, die am Stichtag gelten; gerechnet wird nur an den Zeitgrenzen der Regeln (Viertelstunden-Raster)
        $rules = array_values(array_filter(is_array($rules) ? $rules : iterator_to_array($rules), static fn (LandingFeeRule $x) =>
            !$x->isSuperseded() && $x->getValidFrom() <= $ref && ($x->getValidTo() === null || $x->getValidTo() >= $ref)));
        $cuts = [0 => true];
        foreach ($rules as $x) {
            foreach ([$x->getTimeFrom(), $x->getTimeTo()] as $t) {
                if ($t) {
                    $cuts[intdiv((int) $t->format('G') * 60 + (int) $t->format('i'), 15)] = true;
                }
            }
        }
        $cuts = array_keys($cuts);
        sort($cuts);
        $mtow   = $r->getMtowTo() ?? $r->getMtowFrom();
        $kinds  = $r->getRateKind() !== null ? [$r->getRateKind()] : ['charter', 'school'];
        $monday = $ref->modify('monday this week');
        $won = $own = [];
        foreach ($kinds as $kind) {
            for ($d = 1; $d <= 7; $d++) {
                foreach ($cuts as $i => $q) {
                    $end  = $cuts[$i + 1] ?? 96;
                    $at   = $monday->modify('+' . ($d - 1) . ' day')->setTime(intdiv($q, 4), ($q % 4) * 15);
                    $best = self::calculate($rules, $at, $kind, $r->getAircraftId(), $mtow, $r->getNoiseClass())['rule'];
                    $hit  = self::matches($r, $at, $kind, $r->getAircraftId(), $mtow, $r->getNoiseClass());
                    for ($k = $q; $k < $end; $k++) {
                        $won[$kind][$d][$k] = $best === $r;
                        $own[$kind][$d][$k] = $hit;
                    }
                }
            }
        }
        if ($won === $own) {
            return null;
        }
        $texts = [];
        foreach ($kinds as $kind) {
            $t = self::describeSlots($won[$kind]);
            $texts[$kind] = $t;
        }
        if (count(array_unique($texts)) === 1) {
            $t = reset($texts);

            if ($t === '') {
                // eine gültige Pauschale verdrängt alle anderen Regeln des Platzes
                $flat = array_filter($rules, static fn (LandingFeeRule $x) => $x->isFlat() && $x !== $r);

                return $flat ? self::UNUSED_FLAT : self::UNUSED;
            }

            return $t;
        }

        return implode(' · ', array_map(static fn ($k, $t) => ($k === 'school' ? 'Schule' : 'Charter') . ': ' . ($t === '' ? 'nie' : $t), array_keys($texts), $texts));
    }

    /** Fasst Viertelstunden je Wochentag zu Text zusammen („Mo–Fr, Sa bis 13:00"). @param array<int, array<int, bool>> $slots */
    private static function describeSlots(array $slots): string
    {
        $names = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];
        $hm    = static fn (int $q) => sprintf('%d:%02d', intdiv($q, 4), ($q % 4) * 15);
        $parts = [];
        $run   = [];   // aufeinanderfolgende ganze Tage
        $flush = static function () use (&$run, &$parts, $names) {
            if ($run) {
                $parts[] = count($run) > 2 ? $names[$run[0]] . '–' . $names[end($run)] : implode(', ', array_map(static fn ($d) => $names[$d], $run));
                $run = [];
            }
        };
        foreach ($slots as $d => $qs) {
            if (!in_array(false, $qs, true)) {
                $run[] = $d;
                continue;
            }
            $flush();
            $ranges = [];
            $start  = null;
            for ($q = 0; $q <= 96; $q++) {
                $on = $q < 96 && $qs[$q];
                if ($on && $start === null) {
                    $start = $q;
                } elseif (!$on && $start !== null) {
                    $ranges[] = $start === 0 ? 'bis ' . $hm($q) : ($q === 96 ? 'ab ' . $hm($start) : $hm($start) . '–' . $hm($q));
                    $start = null;
                }
            }
            if ($ranges) {
                $parts[] = $names[$d] . ' ' . implode(', ', $ranges);
            }
        }
        $flush();

        return $parts === ['Mo–So'] ? 'täglich' : implode(', ', $parts);
    }

    /** Wandelt Cent in einen Betrag mit zwei Nachkommastellen ("1250" -> "12.50"). */
    private static function money(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100);
    }
}
