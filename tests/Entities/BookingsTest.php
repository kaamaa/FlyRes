<?php
namespace App\Tests\Entities;

use App\Entities\Bookings;
use App\Entity\FresBooking;
use PHPUnit\Framework\TestCase;

class BookingsTest extends TestCase
{
    private function booking(string $status): FresBooking
    {
        $b = new FresBooking();
        $b->setStatus($status);
        return $b;
    }

    public function testAktiveBuchungIstAenderbar(): void
    {
        $this->assertTrue(Bookings::IsBookingActive($this->booking('0')));
    }

    public function testStornierteUndHistorischGeloeschteSindNichtAktiv(): void
    {
        foreach (['storniert', 'user_geloescht', 'flugzeug_geloescht'] as $status) {
            $this->assertFalse(Bookings::IsBookingActive($this->booking($status)), $status);
        }
    }

    public function testOhneBuchungNichtAktiv(): void
    {
        $this->assertFalse(Bookings::IsBookingActive(null));
    }

    /** PHP-Liste und DQL/SQL-Filter muessen dieselben Status ausschliessen. */
    public function testInaktivListePasstZuDenFilterKonstanten(): void
    {
        foreach (Bookings::INACTIVE_STATUSES as $status) {
            $this->assertStringContainsString("b.status <> '$status'", Bookings::ACTIVE_STATUS_DQL);
            $this->assertStringContainsString("a.status <> '$status'", Bookings::ACTIVE_STATUS_DQL_A);
            $this->assertStringContainsString("status <> '$status'", Bookings::ACTIVE_STATUS_SQL);
        }
        $this->assertSame(count(Bookings::INACTIVE_STATUSES), substr_count(Bookings::ACTIVE_STATUS_DQL, '<>'));
    }
}
