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

    public function testEditVersionAendertSichMitJedemBearbeitbarenFeld(): void
    {
        $b = $this->booking('0');
        $b->setItemstart(new \DateTime('2026-12-15 10:00'));
        $b->setItemstop(new \DateTime('2026-12-15 12:00'));
        $b->setChangeddate(new \DateTime('2026-12-13 09:00:00'));
        $b->setDescription('A');
        $v = Bookings::EditVersion($b);

        $this->assertSame($v, Bookings::EditVersion(clone $b), 'gleicher Stand, gleiche Kennung');
        $b->setDescription('B');
        $this->assertNotSame($v, Bookings::EditVersion($b), 'Beschreibung geaendert');
        $b->setDescription('A');
        $b->setItemstop(new \DateTime('2026-12-15 12:30'));
        $this->assertNotSame($v, Bookings::EditVersion($b), 'Ende geaendert');
    }

    /** Mikrosekunden (nur im Cache, nicht in der DB) duerfen keinen Konflikt ausloesen. */
    public function testEditVersionIgnoriertMikrosekunden(): void
    {
        $b = $this->booking('0');
        $b->setChangeddate(new \DateTime('2026-12-13 09:00:00.000000'));
        $v = Bookings::EditVersion($b);
        $b->setChangeddate(new \DateTime('2026-12-13 09:00:00.654321'));
        $this->assertSame($v, Bookings::EditVersion($b));
    }
}
