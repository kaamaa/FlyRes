<?php

namespace App\Tests\Unit\Legacy;

use App\Legacy\PriceSteps;
use PHPUnit\Framework\TestCase;

/** Prueft die Ableitung von Preisstufen aus abgerechneten Einzelpreisen. */
final class PriceStepsTest extends TestCase
{
    /** Zwei Stufen; Wechsel am Monatsersten, weil im Maerz nur noch der neue Preis vorkommt. */
    public function testStepStartsAtFirstOfMonth(): void
    {
        $items = [['2025-01-10', '2.5'], ['2025-02-03', '2.5'], ['2025-02-20', '2.50000'],
                  ['2026-03-07', '2.9'], ['2026-03-09', '2.9'], ['2026-04-01', '2.9']];
        $s = PriceSteps::derive($items);
        self::assertCount(2, $s);
        self::assertSame(['2025-01-10', '2.50000', 3], [$s[0]['validFrom'], $s[0]['price'], $s[0]['count']]);
        self::assertSame(['2026-03-01', '2.90000', 3], [$s[1]['validFrom'], $s[1]['price'], $s[1]['count']]);
    }

    /** Kommt im Wechselmonat vorher noch der alte Preis vor, gilt der Tag der ersten neuen Position. */
    public function testStepStartsAtExactDayWhenOldPriceStillUsed(): void
    {
        $items = [['2026-02-01', '1'], ['2026-02-02', '1'], ['2026-02-03', '1'], ['2026-03-02', '1'],
                  ['2026-03-15', '2'], ['2026-03-16', '2'], ['2026-03-17', '2']];
        $s = PriceSteps::derive($items);
        self::assertSame('2026-03-15', $s[1]['validFrom']);
    }

    /** Einzelne Rabattpreise werden keine Stufe, sondern als Abweichung gezaehlt. */
    public function testRareDeviationsAreNotSteps(): void
    {
        $items = [['2026-01-01', '2'], ['2026-01-02', '2'], ['2026-01-03', '1.5'], ['2026-01-04', '2'], ['2026-02-01', '1.5']];
        $s = PriceSteps::derive($items);
        self::assertCount(1, $s);
        self::assertSame(2, $s[0]['deviations']);
    }

    /** Ein Ausreisser-Monat (A → B → A) ist kein Preiswechsel. */
    public function testFlickerIsRemoved(): void
    {
        $items = [];
        foreach (['2026-01', '2026-03'] as $m) {
            for ($d = 1; $d <= 4; $d++) {
                $items[] = ["$m-0$d", '2'];
            }
        }
        for ($d = 1; $d <= 4; $d++) {
            $items[] = ["2026-02-0$d", '1'];
        }
        $s = PriceSteps::derive($items);
        self::assertCount(1, $s);
        self::assertSame(4, $s[0]['deviations']);
    }

    /** Rundungsvarianten (1,76470 / 1,76471) sind dieselbe Stufe. */
    public function testRoundingVariantsAreOneStep(): void
    {
        $items = [['2026-01-01', '1.76470'], ['2026-01-02', '1.76470'], ['2026-01-03', '1.76470'],
                  ['2026-02-01', '1.76471'], ['2026-02-02', '1.76471'], ['2026-02-03', '1.76471']];
        $s = PriceSteps::derive($items);
        self::assertCount(1, $s);
        self::assertSame(6, $s[0]['count']);
    }

    /** Eine Stufe, der am Ende zu wenige Positionen bleiben, entfällt. */
    public function testWeakStepIsDropped(): void
    {
        $items = [['2026-01-01', '2'], ['2026-01-02', '2'], ['2026-01-03', '2'],
                  ['2026-02-01', '3'], ['2026-02-02', '3'], ['2026-01-20', '3']];
        $s = PriceSteps::derive($items);
        self::assertCount(1, $s);
        self::assertSame(3, $s[0]['deviations']);
    }

    /** Ohne Positionen gibt es keine Stufen. */
    public function testEmpty(): void
    {
        self::assertSame([], PriceSteps::derive([]));
    }
}
