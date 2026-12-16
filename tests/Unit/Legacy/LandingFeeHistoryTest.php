<?php

namespace App\Tests\Unit\Legacy;

use App\Legacy\LandingFeeHistory;
use PHPUnit\Framework\TestCase;

/** Prüft die Ableitung früherer Landegebühr-Regeln aus abgerechneten Landungen. */
final class LandingFeeHistoryTest extends TestCase
{
    /** Tagesart: werktags, Samstag vor 13 Uhr, sonst Wochenende. */
    public function testDayClass(): void
    {
        self::assertSame('wd', LandingFeeHistory::dayClass(new \DateTimeImmutable('2025-09-05 18:00')));   // Freitag
        self::assertSame('sa', LandingFeeHistory::dayClass(new \DateTimeImmutable('2025-09-06 12:59')));
        self::assertSame('we', LandingFeeHistory::dayClass(new \DateTimeImmutable('2025-09-06 13:00')));
        self::assertSame('we', LandingFeeHistory::dayClass(new \DateTimeImmutable('2025-09-07 09:00')));   // Sonntag
    }

    /** Schulung = Charter und alle Tagesarten gleich → eine Regel für alle; Preiswechsel → zwei Stufen bis zur vorhandenen Regel. */
    public function testMergedSteps(): void
    {
        $h = new LandingFeeHistory();
        // je Mo, Sa früh, So: März 5,55, Juni 6,00
        foreach ([['2025-03-03', '2025-06-02'], ['2025-03-08', '2025-06-07'], ['2025-03-09', '2025-06-08']] as [$old, $new]) {
            foreach (['school', 'charter'] as $k) {
                for ($i = 0; $i < 3; $i++) {
                    $h->add('EDFV', 7, $k, new \DateTimeImmutable("{$old} 10:00"), 5.55);
                    $h->add('EDFV', 7, $k, new \DateTimeImmutable("{$new} 10:00"), 6.00);
                }
            }
        }
        $rules = $h->build(['EDFV' => '2026-01-01']);
        self::assertSame([['1234567', null, null, '2025-03-01', '2025-05-31', '5.55'], ['1234567', null, null, '2025-06-01', '2025-12-31', '6.00']],
            array_map(static fn ($r) => [$r['weekdays'], $r['timeTo'], $r['rateKind'], $r['validFrom'], $r['validTo'], $r['price']], $rules));
    }

    /** Unterschiedliche Preise je Art und Tagesart → getrennte Regeln; Samstag früh eigene Regel bis 13 Uhr; nichts ab der vorhandenen Regel. */
    public function testSplitRules(): void
    {
        $h = new LandingFeeHistory();
        for ($i = 0; $i < 3; $i++) {
            $h->add('EDFV', 7, 'school', new \DateTimeImmutable('2025-03-03 10:00'), 4.20);
            $h->add('EDFV', 7, 'charter', new \DateTimeImmutable('2025-03-03 10:00'), 5.55);
            $h->add('EDFV', 7, 'school', new \DateTimeImmutable('2025-03-08 10:00'), 4.20);
            $h->add('EDFV', 7, 'school', new \DateTimeImmutable('2025-03-09 10:00'), 5.55);
            $h->add('EDFV', 7, 'school', new \DateTimeImmutable('2026-02-02 10:00'), 9.99);   // nach Beginn der vorhandenen Regeln
        }
        $rules = $h->build(['EDFV' => '2026-01-01']);
        self::assertSame([
            ['6', '13:00', 'school', '4.20'], ['67', null, 'school', '5.55'],
            ['12345', null, 'charter', '5.55'], ['12345', null, 'school', '4.20'],
        ], array_map(static fn ($r) => [$r['weekdays'], $r['timeTo'], $r['rateKind'], $r['price']], $rules));
        self::assertSame(['2025-12-31'], array_values(array_unique(array_column($rules, 'validTo'))));
    }
}
