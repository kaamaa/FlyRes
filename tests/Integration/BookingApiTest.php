<?php

namespace App\Tests\Integration;

use App\Entity\FresBooking;
use App\Tests\DatabaseTestCase;

/**
 * Reservierungs-API (POST/PATCH/DELETE /api/bookings) gegen eine echte Datenbank.
 * Prueft Inhaber/Ersteller/Storno (docs/buchung-inhaber-plan.md), Ueberschneidungen,
 * Berechtigungen und die Mandantentrennung.
 */
final class BookingApiTest extends DatabaseTestCase
{
    private function slot(string $day = '+3 days', string $from = '10:00', string $to = '12:00'): array
    {
        $d = (new \DateTime($day))->format('Y-m-d');

        return ['start' => "$d $from", 'end' => "$d $to"];
    }

    private function book(int $aircraftId, array $slot, array $extra = []): array
    {
        return $this->api('POST', '/api/bookings', array_merge([
            'aircraftId'      => $aircraftId,
            'flightpurposeId' => 1,
        ], $slot, $extra));
    }

    public function testPilotBooksForHimself(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);

        [$status, $body] = $this->book($plane->getId(), $this->slot());

        self::assertSame(201, $status, json_encode($body));
        $b = $this->reloadBooking($body['id']);
        self::assertSame($pilot->getId(), $b->getOwnerUserId(), 'Inhaber = Pilot');
        self::assertSame($pilot->getId(), $b->getCreatedByUserId(), 'Ersteller = Pilot');
        self::assertSame($t->getId(), $b->getClientid());
        self::assertTrue(\App\Entities\Bookings::IsBookingActive($b));
    }

    public function testAdminBooksForPilot(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $admin = $this->createUser($t, 'admin', ['ROLE_PILOT', 'ROLE_ADMIN']);
        $plane = $this->createAircraft($t);
        $this->loginAs($admin);

        [$status, $body] = $this->book($plane->getId(), $this->slot(), ['createdForUserId' => $pilot->getId()]);

        self::assertSame(201, $status, json_encode($body));
        $b = $this->reloadBooking($body['id']);
        self::assertSame($pilot->getId(), $b->getOwnerUserId(), 'Inhaber = Pilot');
        self::assertSame($admin->getId(), $b->getCreatedByUserId(), 'Ersteller = Admin');
    }

    public function testPilotCannotBookForSomeoneElse(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $other = $this->createUser($t, 'other');
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);

        [$status, $body] = $this->book($plane->getId(), $this->slot(), ['createdForUserId' => $other->getId()]);

        self::assertSame(201, $status, json_encode($body));
        self::assertSame($pilot->getId(), $this->reloadBooking($body['id'])->getOwnerUserId(),
            'createdForUserId wird fuer Nicht-Admins ignoriert');
    }

    public function testOverlappingBookingIsRejected(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);

        self::assertSame(201, $this->book($plane->getId(), $this->slot('+3 days', '10:00', '12:00'))[0]);
        [$status, $body] = $this->book($plane->getId(), $this->slot('+3 days', '11:00', '13:00'));

        self::assertSame(422, $status);
        self::assertNotEmpty($body['errors']);
        self::assertSame(1, $this->countBookings($plane->getId()));
    }

    public function testAdjacentBookingIsAllowed(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);

        self::assertSame(201, $this->book($plane->getId(), $this->slot('+3 days', '10:00', '12:00'))[0]);
        [$status, $body] = $this->book($plane->getId(), $this->slot('+3 days', '12:00', '14:00'));

        self::assertSame(201, $status, 'Direkt anschliessende Buchung muss gehen: ' . json_encode($body));
    }

    public function testCancelledSlotCanBeBookedAgain(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);

        [, $first] = $this->book($plane->getId(), $this->slot());
        self::assertSame(200, $this->api('DELETE', '/api/bookings/' . $first['id'])[0]);

        [$status, $body] = $this->book($plane->getId(), $this->slot());
        self::assertSame(201, $status, 'Stornierte Buchung darf den Slot nicht blockieren: ' . json_encode($body));
    }

    public function testCancelRecordsWhoAndWhenAndOnlyOnce(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);
        [, $body] = $this->book($plane->getId(), $this->slot());

        [$status] = $this->api('DELETE', '/api/bookings/' . $body['id']);
        self::assertSame(200, $status);

        $b = $this->reloadBooking($body['id']);
        self::assertSame('storniert', (string) $b->getStatus());
        self::assertSame($pilot->getId(), $b->getCancelledByUserId());
        self::assertNotNull($b->getCancelledAt());
        $cancelledAt = $b->getCancelledAt()->format('Y-m-d H:i:s');

        [$status2, $body2] = $this->api('DELETE', '/api/bookings/' . $body['id']);
        self::assertSame(409, $status2, 'Zweites Storno wird abgelehnt');
        self::assertSame('not_active', $body2['error']);
        self::assertSame($cancelledAt, $this->reloadBooking($body['id'])->getCancelledAt()->format('Y-m-d H:i:s'));

        [$status3] = $this->api('PATCH', '/api/bookings/' . $body['id'], $this->slot());
        self::assertSame(409, $status3, 'Stornierte Buchung ist nicht mehr aenderbar');
    }

    public function testPilotCannotCancelForeignBookingButAdminCan(): void
    {
        $t     = $this->createTenant();
        $owner = $this->createUser($t, 'owner');
        $other = $this->createUser($t, 'other');
        $admin = $this->createUser($t, 'admin', ['ROLE_PILOT', 'ROLE_ADMIN']);
        $plane = $this->createAircraft($t);
        $this->loginAs($owner);
        [, $body] = $this->book($plane->getId(), $this->slot());

        $this->loginAs($other);
        self::assertSame(403, $this->api('DELETE', '/api/bookings/' . $body['id'])[0]);
        self::assertTrue(\App\Entities\Bookings::IsBookingActive($this->reloadBooking($body['id'])));

        $this->loginAs($admin);
        self::assertSame(200, $this->api('DELETE', '/api/bookings/' . $body['id'])[0]);
        self::assertSame($admin->getId(), $this->reloadBooking($body['id'])->getCancelledByUserId());
    }

    public function testUpdateRecordsEditorAndKeepsCreator(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $admin = $this->createUser($t, 'admin', ['ROLE_PILOT', 'ROLE_ADMIN']);
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);
        [, $body] = $this->book($plane->getId(), $this->slot());

        $this->loginAs($admin);
        [$status, $res] = $this->api('PATCH', '/api/bookings/' . $body['id'], array_merge(
            ['aircraftId' => $plane->getId(), 'flightpurposeId' => 1],
            $this->slot('+3 days', '13:00', '15:00')
        ));

        self::assertSame(200, $status, json_encode($res));
        $b = $this->reloadBooking($body['id']);
        self::assertSame('13:00', $b->getItemstart()->format('H:i'));
        self::assertSame($pilot->getId(), $b->getOwnerUserId(), 'Inhaber bleibt');
        self::assertSame($pilot->getId(), $b->getCreatedByUserId(), 'Ersteller bleibt');
        self::assertSame($admin->getId(), $b->getUpdatedByUserId(), 'Geaendert von = Admin');
    }

    public function testStaleVersionIsRejected(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);
        [, $body] = $this->book($plane->getId(), $this->slot());

        [, $detail] = $this->api('GET', '/api/bookings/' . $body['id']);
        $version = $detail['edit']['version'];
        $change  = fn (string $from, string $to) => array_merge(
            ['aircraftId' => $plane->getId(), 'flightpurposeId' => 1, 'version' => $version],
            $this->slot('+3 days', $from, $to)
        );

        self::assertSame(200, $this->api('PATCH', '/api/bookings/' . $body['id'], $change('13:00', '15:00'))[0]);
        [$status, $res] = $this->api('PATCH', '/api/bookings/' . $body['id'], $change('16:00', '17:00'));

        self::assertSame(409, $status, 'Zweites Speichern mit altem Stand ueberschreibt nicht');
        self::assertSame('conflict', $res['error']);
        self::assertSame('13:00', $this->reloadBooking($body['id'])->getItemstart()->format('H:i'));
    }

    public function testOtherTenantSeesNothing(): void
    {
        $a      = $this->createTenant('Verein A');
        $b      = $this->createTenant('Verein B');
        $pilotA = $this->createUser($a, 'pilot_a');
        $adminB = $this->createUser($b, 'admin_b', ['ROLE_PILOT', 'ROLE_ADMIN']);
        $plane  = $this->createAircraft($a);
        $this->loginAs($pilotA);
        [, $body] = $this->book($plane->getId(), $this->slot());

        $this->loginAs($adminB);
        self::assertSame(404, $this->api('GET', '/api/bookings/' . $body['id'])[0], 'Detail');
        self::assertSame(404, $this->api('DELETE', '/api/bookings/' . $body['id'])[0], 'Storno');
        self::assertSame(404, $this->api('PATCH', '/api/bookings/' . $body['id'], $this->slot())[0], 'Aendern');

        [$status, $list] = $this->api('GET', '/api/bookings?view=all');
        self::assertSame(200, $status);
        self::assertNotContains($body['id'], array_column($list, 'id'), 'Liste');
        self::assertTrue(\App\Entities\Bookings::IsBookingActive($this->reloadBooking($body['id'])));
    }

    public function testAdminOfOtherTenantCannotBookForeignAircraft(): void
    {
        $a      = $this->createTenant('Verein A');
        $b      = $this->createTenant('Verein B');
        $adminB = $this->createUser($b, 'admin_b', ['ROLE_PILOT', 'ROLE_ADMIN']);
        $planeA = $this->createAircraft($a);
        $this->loginAs($adminB);

        [$status] = $this->book($planeA->getId(), $this->slot());

        self::assertNotSame(201, $status, 'Flugzeug eines anderen Vereins darf nicht buchbar sein');
        self::assertSame(0, $this->countBookings($planeA->getId()));
    }

    public function testCrossOriginWriteIsDenied(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);

        [$status, $body] = $this->book($plane->getId(), $this->slot(), []);
        self::assertSame(201, $status);

        $this->client->request('DELETE', '/api/bookings/' . $body['id'], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example',
        ]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertTrue(\App\Entities\Bookings::IsBookingActive($this->reloadBooking($body['id'])));
    }

    public function testNotLoggedInGets401(): void
    {
        self::assertSame(401, $this->api('GET', '/api/bookings')[0]);
    }

    public function testMailsGoToNullTransportOnly(): void
    {
        if (!checkdnsrr('example.com')) {
            self::markTestSkipped('Kein DNS: Users::IsMailAdressValid prueft Mail-Domains per DNS.');
        }
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');
        $plane = $this->createAircraft($t);
        $this->loginAs($pilot);

        $this->client->enableProfiler();
        [$status] = $this->book($plane->getId(), $this->slot());
        self::assertSame(201, $status);

        // Buchungsmail an den Inhaber, aber nur in den Null-Transport (kein echter Versand)
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', 'pilot@example.com');
        self::assertSame('null://null', $_SERVER['MAILER_DSN']);
    }

    private function countBookings(int $aircraftId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM FRes_booking WHERE aircraftID = ?', [$aircraftId]
        );
    }
}
