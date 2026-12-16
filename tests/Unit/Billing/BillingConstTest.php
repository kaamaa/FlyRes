<?php

namespace App\Tests\Unit\Billing;

use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\BillingConst;
use App\Entity\Billing\FlightType;
use PHPUnit\Framework\TestCase;

final class BillingConstTest extends TestCase
{
    /** Wochentage werden sortiert, Doppelte und Fremdzeichen entfernt. */
    public function testWeekdaysAreSortedAndDeduplicated(): void
    {
        self::assertSame('1235', BillingConst::normalizeWeekdays('53211'));
        self::assertSame('67', BillingConst::normalizeWeekdays('7x6 0 8'));
    }

    /** Ohne gültigen Wochentag gibt es einen Fehler. */
    public function testWeekdaysMustNotBeEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BillingConst::normalizeWeekdays('089');
    }

    /** Flugzeugpreis mit Preisart "none" wird abgelehnt. */
    public function testUnknownRateKindIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AircraftRate(1, 1, null, 'none', new \DateTimeImmutable(), '1.0');
    }

    /** Flugart erlaubt "none" und schreibt das Kürzel groß. */
    public function testFlightTypeAcceptsNoneAndUppercasesCode(): void
    {
        $t = (new FlightType(1, 'w', 'Werkstatt'))->setRateKind(BillingConst::RATE_NONE);
        self::assertSame('W', $t->getCode());
        self::assertSame('none', $t->getRateKind());
    }
}
