<?php

namespace App\Tests\Unit\Billing;

use App\Billing\PriceTimeline;
use PHPUnit\Framework\TestCase;

/** Zeitleiste der Preise: gueltig bis, aktuell/kuenftig/abgeloest, Preis am Stichtag. */
final class PriceTimelineTest extends TestCase
{
    /** Erzeugt einen Testeintrag mit Gruppe und "gueltig ab". */
    private static function e(string $group, string $from): object
    {
        return new class ($group, new \DateTimeImmutable($from)) {
            /** Speichert Gruppe und Datum. */
            public function __construct(public string $group, private \DateTimeImmutable $from) {}
            /** Liefert das Datum, ab dem der Eintrag gilt. */
            public function getValidFrom(): \DateTimeImmutable { return $this->from; }
        };
    }

    /** Je Gruppe neueste zuerst, gueltig bis = Vortag des Nachfolgers, Status richtig. */
    public function testBuild(): void
    {
        $list = [self::e('A', '2024-04-01'), self::e('A', '2026-03-01'), self::e('A', '2027-04-01'), self::e('B', '2025-01-01')];
        $t    = PriceTimeline::build($list, fn ($e) => $e->group, new \DateTimeImmutable('2026-12-16 15:00'));

        self::assertSame(['A', 'B'], array_keys($t));
        self::assertSame(['kuenftig', 'aktuell', 'abgeloest'], array_column($t['A'], 'status'));
        self::assertNull($t['A'][0]['validTo']);
        self::assertSame('2027-03-31', $t['A'][1]['validTo']->format('Y-m-d'));
        self::assertSame('2026-02-28', $t['A'][2]['validTo']->format('Y-m-d'));
        self::assertSame('aktuell', $t['B'][0]['status']);
    }

    /** Ein Preis ab heute ist bereits aktuell. */
    public function testStartingTodayIsCurrent(): void
    {
        $t = PriceTimeline::build([self::e('A', '2026-12-16')], fn ($e) => $e->group, new \DateTimeImmutable('2026-12-16 08:00'));
        self::assertSame('aktuell', $t['A'][0]['status']);
    }

    /** Preis am Stichtag: spaetester Eintrag mit gueltig ab <= Stichtag. */
    public function testValidOn(): void
    {
        $list = [self::e('A', '2024-04-01'), self::e('A', '2026-03-01')];
        self::assertSame('2024-04-01', PriceTimeline::validOn($list, new \DateTimeImmutable('2026-02-28'))->getValidFrom()->format('Y-m-d'));
        self::assertSame('2026-03-01', PriceTimeline::validOn($list, new \DateTimeImmutable('2026-03-01 18:00'))->getValidFrom()->format('Y-m-d'));
        self::assertNull(PriceTimeline::validOn($list, new \DateTimeImmutable('2020-01-01')));
    }
}
