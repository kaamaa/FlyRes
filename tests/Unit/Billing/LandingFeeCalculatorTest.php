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
}
