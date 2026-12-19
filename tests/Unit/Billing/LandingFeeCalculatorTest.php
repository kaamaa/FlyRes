<?php

namespace App\Tests\Unit\Billing;

use App\Billing\LandingFeeCalculator;
use App\Entity\Billing\LandingFeeRule;
use PHPUnit\Framework\TestCase;

/** Landegebuehr: passende Regel finden, spezifischste gewinnt, netto/brutto. */
final class LandingFeeCalculatorTest extends TestCase
{
    private int $nextId = 1;

    /** Erzeugt eine Regel fuer EDFZ ab 2026-01-01 mit Preis (netto) und gesetzter ID. */
    private function rule(string $price, string $from = '2026-01-01'): LandingFeeRule
    {
        $r = new LandingFeeRule(1, 'EDFZ', new \DateTimeImmutable($from), $price);
        (new \ReflectionProperty(LandingFeeRule::class, 'id'))->setValue($r, $this->nextId++);

        return $r;
    }

    /** Liefert den Nettobetrag fuer eine Landung (Standard: Mittwoch 14 Uhr, Schule, Flugzeug 7, 1111 kg). */
    private function fee(array $rules, string $at = '2026-06-17 14:00', ?string $kind = 'school', ?int $ac = 7, ?int $mtow = 1111, ?string $noise = null): ?string
    {
        return LandingFeeCalculator::calculate($rules, new \DateTimeImmutable($at), $kind, $ac, $mtow, $noise)['net'];
    }

    /** Ohne Regel: kein Betrag. */
    public function testNoRule(): void
    {
        self::assertNull($this->fee([]));
    }

    /** Konkretes Flugzeug schlaegt Gewichtsklasse schlaegt allgemeine Regel. */
    public function testMostSpecificWins(): void
    {
        $all    = $this->rule('20.00');
        $weight = $this->rule('15.00')->setMtowRange(1000, 1200);
        $plane  = $this->rule('12.00')->setAircraftId(7);
        self::assertSame('12.00', $this->fee([$all, $weight, $plane]));
        self::assertSame('15.00', $this->fee([$all, $weight, $plane], ac: 8));
        self::assertSame('20.00', $this->fee([$all, $weight, $plane], ac: 8, mtow: 2000));
        self::assertSame('20.00', $this->fee([$all, $weight], ac: 8, mtow: null), 'MTOW unbekannt: Gewichtsregel passt nicht');
    }

    /** Wochenende, Uhrzeit und Schule/Charter als Bedingungen. */
    public function testWeekdayTimeAndKind(): void
    {
        $week    = $this->rule('10.00')->setWeekdays('12345');
        $weekend = $this->rule('14.00')->setWeekdays('67');
        $evening = $this->rule('18.00')->setWeekdays('12345')->setTimeRange(new \DateTimeImmutable('18:00'), null);
        $charter = $this->rule('11.00')->setWeekdays('12345')->setRateKind('charter');
        $rules   = [$week, $weekend, $evening, $charter];

        self::assertSame('10.00', $this->fee($rules));
        self::assertSame('14.00', $this->fee($rules, '2026-06-20 14:00'), 'Samstag');
        self::assertSame('18.00', $this->fee($rules, '2026-06-17 18:00'), 'ab 18 Uhr');
        self::assertSame('10.00', $this->fee($rules, '2026-06-17 17:59'));
        self::assertSame('11.00', $this->fee($rules, kind: 'charter'));
    }

    /** Gueltigkeit: alte Regel endet, neue gilt ab Datum; bei Gleichstand gewinnt die neuere. */
    public function testValidity(): void
    {
        $old = $this->rule('9.00', '2020-01-01')->setValidTo(new \DateTimeImmutable('2025-12-31'));
        $new = $this->rule('11.00', '2026-01-01');
        self::assertSame('9.00', $this->fee([$old, $new], '2025-12-31 10:00'));
        self::assertSame('11.00', $this->fee([$old, $new], '2026-01-01 10:00'));
        self::assertNull($this->fee([$old, $new], '2019-06-01 10:00'));

        $older = $this->rule('8.00', '2024-01-01');
        self::assertSame('11.00', $this->fee([$older, $new]), 'gleich spezifisch: spaeteres gueltig ab');
    }

    /** Laermschutzklasse muss passen (Gross-/Kleinschreibung egal). */
    public function testNoiseClass(): void
    {
        $quiet = $this->rule('8.00')->setNoiseClass('Kap. 10');
        $all   = $this->rule('12.00');
        self::assertSame('8.00', $this->fee([$quiet, $all], noise: 'kap. 10'));
        self::assertSame('12.00', $this->fee([$quiet, $all], noise: null));
    }

    /** Brutto erfasste Gebuehr wird auf netto zurueckgerechnet und umgekehrt. */
    public function testNetGross(): void
    {
        $gross = $this->rule('11.90')->setPriceBasis('brutto');
        self::assertSame(['10.00', '11.90'], LandingFeeCalculator::netGross($gross));
        $net = $this->rule('10.00');
        self::assertSame(['10.00', '11.90'], LandingFeeCalculator::netGross($net));
        $zero = $this->rule('7.00')->setVatRate('0.00');
        self::assertSame(['7.00', '7.00'], LandingFeeCalculator::netGross($zero));
    }

    /**
     * „wirkt": Worms-Muster – Schule Mo–Fr und Sa bis 13 Uhr günstiger; die allgemeine Regel „Sa, So" greift für die
     * Schule also nur Sa ab 13:00 und So. Eine Regel ohne Überschneidung braucht keinen Hinweis.
     */
    public function testEffectiveShowsWhenARuleReallyApplies(): void
    {
        $week     = $this->rule('8.70')->setWeekdays('12345');
        $weekend  = $this->rule('10.15')->setWeekdays('67');
        $school   = $this->rule('6.89')->setWeekdays('12345')->setRateKind('school');
        $schoolSa = $this->rule('6.89')->setWeekdays('6')->setRateKind('school')->setTimeRange(null, new \DateTimeImmutable('13:00'));
        $rules    = [$week, $weekend, $school, $schoolSa];
        $day      = new \DateTimeImmutable('2026-12-17');

        self::assertSame('Charter: Sa, So · Schule: Sa ab 13:00, So', LandingFeeCalculator::effective($weekend, $rules, $day));
        self::assertSame('Charter: Mo–Fr · Schule: nie', LandingFeeCalculator::effective($week, $rules, $day));
        self::assertNull(LandingFeeCalculator::effective($school, $rules, $day), 'greift genau wie eingetragen');
        self::assertNull(LandingFeeCalculator::effective($schoolSa, $rules, $day));
        // doppelte Regel: die ältere (kleinere ID) kommt nie zum Zug – das soll auffallen
        $a = $this->rule('5.00');
        $b = $this->rule('5.00');
        self::assertSame('wird zurzeit nie angewendet (andere Regeln gehen vor)', LandingFeeCalculator::effective($a, [$a, $b], $day));
        self::assertNull(LandingFeeCalculator::effective($b, [$a, $b], $day));
    }

    /** Eine gültige Pauschale verdrängt alle anderen Regeln des Platzes – das steht bei ihnen dabei. */
    public function testFlatRateMarksOtherRulesUnused(): void
    {
        $day  = new \DateTimeImmutable('2026-06-17');
        $flat = $this->rule('4.58333')->setFlat(true);
        $week = $this->rule('6.72')->setWeekdays('12345');
        self::assertSame(LandingFeeCalculator::UNUSED_FLAT, LandingFeeCalculator::effective($week, [$flat, $week], $day));
        self::assertNull(LandingFeeCalculator::effective($flat, [$flat, $week], $day), 'die Pauschale selbst gilt wie erfasst');
    }
}
