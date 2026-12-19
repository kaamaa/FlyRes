<?php

namespace App\Tests\Unit\Billing;

use App\Billing\InvoiceDrafts;
use PHPUnit\Framework\TestCase;

/** Vorauszahlungsrabatt: Rabatt nur für ganze Positionen, solange das Guthaben reicht (Beispiele von Martin/Petra). */
final class CreditDiscountTest extends TestCase
{
    /** Eine Flugposition mit 5 % Rabatt: Bruttobetrag vor Rabatt, MwSt 0 der Einfachheit halber. */
    private static function line(float $full, float $pct = 5.0): array
    {
        return ['kind' => 'F1', 'discount' => $pct, 'vat' => 0.0, 'netFull' => $full, 'net' => round($full * (1 - $pct / 100), 2)];
    }

    /** 500 € Guthaben, Positionen 300/200/100: die ersten beiden passen (285 + 190), die dritte nicht mehr. */
    public function testWholePositionsUntilCreditIsUsed(): void
    {
        $lines = [self::line(300), self::line(200), self::line(100)];
        $rest  = InvoiceDrafts::limitDiscountToCredit($lines, 500.0);
        self::assertSame([5.0, 5.0, 0], array_column($lines, 'discount'));
        self::assertSame([285.0, 190.0, 100.0], array_column($lines, 'net'));
        self::assertSame(25.0, $rest);
    }

    /** 50 € übrig: eine 100-€-Position bekommt keinen Rabatt, eine spätere 25-€-Position passt und bekommt ihn. */
    public function testSmallerLaterPositionStillFits(): void
    {
        $lines = [self::line(100), self::line(25)];
        $rest  = InvoiceDrafts::limitDiscountToCredit($lines, 50.0);
        self::assertSame([0, 5.0], array_column($lines, 'discount'));
        self::assertSame(26.25, $rest);
    }

    /** Ohne Guthaben gibt es keinen Rabatt; Positionen ohne Rabatt (Landegebühr) bleiben unberührt. */
    public function testNoCreditNoDiscount(): void
    {
        $lines = [self::line(100), ['kind' => 'LD', 'discount' => 0, 'vat' => 0.0, 'net' => 30.0]];
        self::assertSame(0.0, InvoiceDrafts::limitDiscountToCredit($lines, 0.0));
        self::assertSame([0, 0], array_column($lines, 'discount'));
        self::assertSame([100.0, 30.0], array_column($lines, 'net'));
    }

    /**
     * „Mein Konto“-Vorschau rechnet wie der Lauf: 300 € Guthaben, Flug A (Flugzeug 200 + Lehrer 100, je 5 %) und Flug B
     * (Flugzeug 100): A passt ganz (190 + 95), für B reicht der Rest (15 €) nicht – B ohne Rabatt.
     */
    public function testMyAccountPreviewUsesSameLimit(): void
    {
        $flight = static fn (float $plane, float $teacher) => [
            'aircraft' => ['net' => $plane, 'vat' => 0.0], 'instructor' => $teacher ? ['net' => $teacher, 'vat' => 0.0] : null,
            'discount' => ['pct' => 5.0, 'aircraft' => -$plane * 0.05, 'instructor' => -$teacher * 0.05],
            'gross' => round(($plane + $teacher) * 0.95, 2)];
        $costs   = [1 => $flight(200, 100), 2 => $flight(100, 0)];
        $dropped = \App\Billing\CustomerAccount::limitDiscountToCredit($costs, [1, 2], 300.0);
        self::assertSame([2 => true], $dropped);
        self::assertSame(285.0, $costs[1]['gross']);
        self::assertSame(100.0, $costs[2]['gross'], 'ohne Rabatt voller Preis');
    }
}
