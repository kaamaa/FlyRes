<?php

namespace App\Tests\Integration\Billing;

use App\Billing\FlightTimes;
use App\Entity\Billing\Flight;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresBooking;
use App\Tests\DatabaseTestCase;

/** Flug speichern und neu laden: UTC-Zeiten bleiben UTC, Minuten und Flugtag stimmen; „kein Flug“ an der Reservierung. */
final class FlightEntityTest extends DatabaseTestCase
{
    /** Ein Sommerflug kommt nach dem Neuladen mit denselben UTC-Zeiten und Ortszeit-Flugtag zurück. */
    public function testRoundTripKeepsUtc(): void
    {
        $t     = $this->createTenant();
        $plane = $this->createAircraft($t, 'D-EFLG');
        $pilot = $this->createUser($t, 'pilot1');
        $type  = (new FlightType($t->getId(), 'A', 'Ausbildung'))->setWithInstructor(true)->touchBy('test');
        $this->em->persist($type);
        $this->em->flush();

        $rules = [new TaxiRule($t->getId(), new \DateTimeImmutable('2026-11-01'), 5, 2)];
        $utc   = new \DateTimeZone('UTC');
        $times = FlightTimes::calculate(new \DateTimeImmutable('2026-07-04 22:30', $utc), new \DateTimeImmutable('2026-07-04 23:10', $utc), $rules, 'EDFV', $plane->getId(), false, true);

        $f = (new Flight($t->getId(), $plane->getId(), $type->getId(), $pilot->getId(), 'edfv', 'edfv'))
            ->applyTimes($times)->setLandings(3)->touchBy('test');
        $this->em->persist($f);
        $this->em->flush();
        $id = $f->getId();
        $this->em->clear();

        $raw = $this->em->getConnection()->fetchAssociative('SELECT takeoff_utc, offblock_utc, flight_date FROM fres_flight WHERE id = ?', [$id]);
        self::assertSame('2026-07-04 22:30:00', $raw['takeoff_utc'], 'in der Datenbank steht UTC');
        self::assertSame('2026-07-05', $raw['flight_date'], 'Flugtag in Ortszeit');

        $g = $this->em->find(Flight::class, $id);
        self::assertSame('2026-07-04 22:30 UTC', $g->getTakeoffUtc()->format('Y-m-d H:i T'));
        self::assertSame('00:30', FlightTimes::toLocal($g->getTakeoffUtc())->format('H:i'));
        self::assertSame(40, $g->getFlightMinutes());
        self::assertSame(40, $g->getBlockMinutes(), 'Regel ab 01.11.2026 gilt im Juli noch nicht');
        self::assertSame(40, $g->getInstructorMinutes());
        self::assertSame('EDFV', $g->getDepIcao());
        self::assertSame(Flight::STATUS_CAPTURED, $g->getStatus());
        self::assertTrue($g->isEditable());
        self::assertSame($pilot->getId(), $g->getBilledAccountId());
    }

    /** „Kein Flug“ wird an der Reservierung vermerkt und wieder aufgehoben. */
    public function testBookingNoFlight(): void
    {
        $t     = $this->createTenant();
        $plane = $this->createAircraft($t, 'D-EFLH');
        $pilot = $this->createUser($t, 'pilot2');
        $this->loginAs($pilot);
        $res = $this->api('POST', '/api/bookings', [
            'aircraftId' => $plane->getId(), 'start' => (new \DateTimeImmutable('+2 days 10:00'))->format('Y-m-d\TH:i'),
            'end' => (new \DateTimeImmutable('+2 days 12:00'))->format('Y-m-d\TH:i'),
        ]);
        self::assertSame(201, $res[0]);
        $id = (int) $res[1]['id'];

        $b = $this->reloadBooking($id);
        $b->setCapture(FresBooking::CAPTURE_NO_FLIGHT, 'Wetter');
        $this->em->flush();
        $this->em->clear();
        self::assertSame('kein_flug', $this->reloadBooking($id)->getCaptureState());
        self::assertSame('Wetter', $this->reloadBooking($id)->getCaptureNote());
        $this->expectException(\InvalidArgumentException::class);
        $this->reloadBooking($id)->setCapture('egal');
    }
}
