<?php

namespace App\Tests\Unit\Billing;

use App\Billing\OpenItems;
use PHPUnit\Framework\TestCase;

/** Verteilung der Zahlungen auf Rechnungen: älteste zuerst, gezielte Zahlung zuerst auf ihre Rechnung. */
final class OpenItemsTest extends TestCase
{
    /** Kurzform einer Buchung. */
    private static function e(int $id, string $date, float $amount, ?int $invoice = null, ?string $target = null): array
    {
        return ['id' => $id, 'date' => $date, 'amount' => $amount, 'invoice' => $invoice, 'target' => $target];
    }

    /** Teilzahlung: die ältere Rechnung wird ganz, die jüngere teilweise bezahlt. */
    public function testOldestFirst(): void
    {
        $d = OpenItems::allocate([self::e(1, '2026-01-01', -100, 11), self::e(2, '2026-02-01', -80, 12), self::e(3, '2026-03-01', 130)]);
        self::assertSame([0.0, 50.0], [$d[1]['rest'], $d[2]['rest']]);
        self::assertSame(30.0, $d[2]['paid']);
    }

    /** Guthaben vor der Rechnung gleicht sie aus (Vorauszahlung); Überzahlung bleibt Guthaben (keine offene Rechnung). */
    public function testPrepaymentCoversLaterInvoice(): void
    {
        $d = OpenItems::allocate([self::e(1, '2026-01-01', 1000), self::e(2, '2026-02-01', -300, 12)]);
        self::assertSame(0.0, $d[2]['rest']);
    }

    /** Zahlung mit Rechnungsnummer geht zuerst auf diese Rechnung, der Überschuss auf die älteste offene. */
    public function testTargetedPaymentFirst(): void
    {
        $d = OpenItems::allocate([self::e(1, '2026-01-01', -100, 11), self::e(2, '2026-02-01', -80, 12), self::e(3, '2026-03-01', 90, null, 'i12')]);
        self::assertSame([90.0, 0.0], [$d[1]['rest'], $d[2]['rest']]);
    }

    /** Ausbuchung eines Postens ohne Rechnung (Saldenvortrag) trifft genau diesen, nicht die älteste Rechnung. */
    public function testTargetByEntry(): void
    {
        $d = OpenItems::allocate([self::e(1, '2012-01-01', -50, 11), self::e(2, '2013-01-01', -1000), self::e(3, '2026-12-18', 1000, null, 'e2')]);
        self::assertSame([50.0, 0.0], [$d[1]['rest'], $d[2]['rest']]);
    }
}
