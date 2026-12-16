<?php

namespace App\Tests\Integration\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Flight;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresAccounts;
use App\Entity\FresAircraft;
use App\Entity\FresClient;
use App\Tests\DatabaseTestCase;

/**
 * Seite „Abrechnung → Flugbuch" (Stufe 2b): Rechte, Vorbelegung aus Reservierungen, Speichern mit Blockzeit und
 * Landegebühr, Fehler (nichts gespeichert, Eingaben bleiben), „kein Flug", Löschen und Mandantentrennung.
 */
final class FlightLogPagesTest extends DatabaseTestCase
{
    private FresClient $tenant;
    private FresAccounts $admin;
    private FresAccounts $pilot;
    private FresAccounts $fi;
    private FresAircraft $plane;
    private FlightType $school;
    private FlightType $charter;
    private int $booking;

    /** Mandant mit eingeschalteter Abrechnung, Flugarten, Rollzeit 3/2, Landegebühr EDFV 10 €, eine Reservierung im November 2026. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $cid          = $this->tenant->getId();
        $this->admin  = $this->createUser($this->tenant, 'sysadmin', ['ROLE_SYSTEM_ADMIN']);
        $this->pilot  = $this->createUser($this->tenant, 'pilot');
        $this->fi     = $this->createUser($this->tenant, 'lehrer', ['ROLE_FI']);
        $this->plane  = $this->createAircraft($this->tenant, 'D-EFLB');

        $this->school  = (new FlightType($cid, 'A', 'Ausbildung'))->setWithInstructor(true)->setRateKind('school')->touchBy('test');
        $this->charter = (new FlightType($cid, 'C', 'Charter'))->setRateKind('charter')->touchBy('test');
        $rule          = (new LandingFeeRule($cid, 'EDFV', new \DateTimeImmutable('2026-01-01'), '10.00000'))->setPriceBasis('netto')->touchBy('test');
        foreach ([(new ClientBilling($cid))->setEnabled(true)->touchBy('test'), $this->school, $this->charter, $rule,
                  new TaxiRule($cid, new \DateTimeImmutable('2021-02-01'), 3, 2)] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();

        $conn = $this->em->getConnection();
        $conn->insert('FRes_booking', ['clientid' => $cid, 'aircraftID' => $this->plane->getId(), 'itemstart' => '2026-11-10 10:00:00',
            'itemstop' => '2026-11-10 12:00:00', 'status' => '0', 'createdDate' => '2026-11-01 08:00:00',
            'owner_user_id' => $this->pilot->getId(), 'createdByUserID' => $this->pilot->getId(), 'flightinstructor' => $this->fi->getId()]);
        $this->booking = (int) $conn->lastInsertId();

        $this->loginAs($this->admin);
    }

    /** Nur mit Recht „Abrechnung": Pilot bekommt 403 und keinen Menüpunkt; Admin sieht Seite und Menüpunkt. */
    public function testAccess(): void
    {
        self::assertSame(200, $this->get('/web/abrechnung/flugbuch'));
        self::assertStringContainsString('href="/web/abrechnung/flugbuch"', $this->content());
        $this->loginAs($this->pilot);
        self::assertSame(403, $this->get('/web/abrechnung/flugbuch'));
        self::assertSame(403, $this->post('/web/abrechnung/flugbuch/speichern', ['flugzeug' => $this->plane->getId()]));
    }

    /** Die Reservierung erscheint vorbelegt (Pilot, Lehrer, Flugart mit Lehrer) und zählt als offen. */
    public function testBookingIsPrefilled(): void
    {
        self::assertSame(200, $this->get($this->url()));
        $html = $this->content();
        self::assertStringContainsString('name="noflight[' . $this->booking . ']"', $html);
        self::assertStringContainsString('<b>1 offen</b>', $html);
        self::assertStringContainsString('fl-pill amber">Vorschlag', $html);
        self::assertStringContainsString('name="rows[0][pilot]" value="' . $this->pilot->getId() . '"', $html);
        self::assertStringContainsString('value="Test, Pilot"', $html, 'Name steht im Suchfeld');
        self::assertStringNotContainsString('[invoice]', $html, 'kein Feld „Rechnung an"');
        preg_match('/name="rows\[0\]\[instructor\]".*?<\/select>/s', $html, $sel);
        self::assertStringContainsString('value="' . $this->fi->getId() . '"', $sel[0]);
        self::assertStringNotContainsString('value="' . $this->pilot->getId() . '"', $sel[0], 'nur Fluglehrer in der Lehrer-Auswahl');
        self::assertMatchesRegularExpression('/name="rows\[0\]\[instructor\]".*?<option value="' . $this->fi->getId() . '" selected/s', $html);
        self::assertMatchesRegularExpression('/name="rows\[0\]\[type\]".*?<option value="' . $this->school->getId() . '" selected/s', $html);
    }

    /** Zwei Abschnitte zur Reservierung und ein Flug ohne: Blockzeit, Lehrerzeit, Landegebühr × Landungen, leere Zeile übergangen. */
    public function testSaveFlights(): void
    {
        self::assertSame(302, $this->save([
            $this->row(['takeoff' => '0905', 'landing' => '0950', 'landings' => '3']),
            $this->row(['takeoff' => '09:52', 'landing' => '10:20', 'continued' => '1']),   // wird ignoriert
            $this->row(['booking' => '', 'date' => '2026-11-12', 'takeoff' => '1400', 'landing' => '1430', 'type' => $this->charter->getId(), 'instructor' => '', 'arr' => 'edfm']),
            $this->row(['booking' => '', 'takeoff' => '', 'landing' => '']),
        ]));
        $this->client->followRedirect();
        self::assertStringContainsString('Gespeichert: 3 Flüge.', $this->content());
        self::assertStringNotContainsString('offen</b>', $this->content());

        $f = $this->flights();
        self::assertCount(3, $f);
        self::assertSame([45, 50, 3, 30.0], [$f[0]->getFlightMinutes(), $f[0]->getBlockMinutes(), $f[0]->getLandings(), (float) $f[0]->getLandingFee()]);
        self::assertSame(50, $f[0]->getInstructorMinutes());
        self::assertSame($this->booking, $f[0]->getBookingId());
        self::assertSame(33, $f[1]->getBlockMinutes(), 'jeder Abschnitt volle Rollzeit: 28 + 3 + 2');
        self::assertSame('EDFM', $f[2]->getArrIcao());
        self::assertSame(Flight::FEE_PENDING, $f[2]->getLandingFeeState(), 'für EDFM keine Regel');
        self::assertSame(0, $f[2]->getInstructorMinutes());
        self::assertNull($f[2]->getBookingId());

        // Seite zeigt die gespeicherten Flüge wieder an
        self::assertSame(200, $this->get($this->url()));
        self::assertStringContainsString('value="09:05 09:50"', $this->content());
        self::assertStringContainsString('übernommen', $this->content());
        self::assertStringContainsString('↳ Abschnitt', $this->content());
        self::assertStringContainsString('ohne Reserv.', $this->content());
        self::assertStringContainsString('keine Regel', $this->content());
    }

    /** Das kombinierte Zeitfeld „Start Landung" (wie es die Seite schickt) in verschiedenen Schreibweisen. */
    public function testCombinedTimesField(): void
    {
        $rows = [];
        foreach (['0905 0950', '10:00-10:30', '1100/1145', '12001230', ''] as $i => $t) {
            $r = $this->row(['booking' => $i ? '' : (string) $this->booking, 'times' => $t, 'type' => $this->charter->getId(), 'instructor' => '']);
            unset($r['takeoff'], $r['landing']);
            $rows[] = $r;
        }
        self::assertSame(302, $this->save($rows));
        $f = $this->flights();
        self::assertSame(['09:05', '10:00', '11:00', '12:00'], array_map(static fn (Flight $x) => $x->getTakeoffUtc()->format('H:i'), $f));
        self::assertSame([45, 30, 45, 30], array_map(static fn (Flight $x) => $x->getFlightMinutes(), $f));

        $bad = $this->row(['booking' => '', 'times' => '0905']);
        unset($bad['takeoff'], $bad['landing']);
        self::assertSame(200, $this->save([$bad]));
        self::assertStringContainsString('Bitte gib Start und Landung als Uhrzeiten', $this->content());
        self::assertStringContainsString('value="0905"', $this->content(), 'Eingabe bleibt stehen');
    }

    /** Datum außerhalb des angezeigten Monats oder in der Zukunft wird abgelehnt. */
    public function testDateChecks(): void
    {
        self::assertSame(200, $this->save([$this->row(['booking' => '', 'date' => '2026-10-31', 'takeoff' => '0905', 'landing' => '0950'])]));
        self::assertStringContainsString('liegt nicht im angezeigten Monat 11/2026', $this->content());
        $future = (new \DateTimeImmutable('+3 days'))->format('Y-m-d');
        $this->post('/web/abrechnung/flugbuch/speichern', ['flugzeug' => $this->plane->getId(), 'monat' => substr($future, 0, 7),
            'rows' => [$this->row(['booking' => '', 'date' => $future, 'takeoff' => '0905', 'landing' => '0950'])]]);
        self::assertStringContainsString('liegt in der Zukunft', $this->content());
        self::assertCount(0, $this->flights());
    }

    /** Fehlerhafte Zeile: nichts gespeichert, Meldung an der Zeile, Eingaben bleiben stehen; Überschneidung wird erkannt. */
    public function testErrorsSaveNothing(): void
    {
        self::assertSame(200, $this->save([
            $this->row(['takeoff' => '0905', 'landing' => '0950']),
            $this->row(['takeoff' => '0930', 'landing' => '1000']),
            $this->row(['booking' => '', 'takeoff' => '1400', 'landing' => '', 'remark' => 'merkmich']),
        ]));
        $html = $this->content();
        self::assertStringContainsString('2 Zeilen sind nicht in Ordnung', $html);
        self::assertStringContainsString('Überschneidet sich mit dem Flug 09:05–09:50 UTC', $html);
        self::assertStringContainsString('Bitte gib Start und Landung', $html);
        self::assertStringContainsString('value="merkmich"', $html);
        self::assertCount(0, $this->flights());

        $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950'])]);
        self::assertSame(200, $this->save([$this->row(['booking' => '', 'takeoff' => '0940', 'landing' => '1010'])]));
        self::assertStringContainsString('Überschneidet sich mit dem gespeicherten Flug am 10.11.2026', $this->content());
        self::assertSame(200, $this->save([$this->row(['type' => $this->school->getId(), 'instructor' => '', 'takeoff' => '1500', 'landing' => '1530'])]));
        self::assertStringContainsString('bitte wähle den Lehrer', $this->content());
    }

    /** „Kein Flug" wird vermerkt und wieder aufgehoben; mit Flügen geht es nicht. Löschen markiert nur. */
    public function testNoFlightAndDelete(): void
    {
        self::assertSame(302, $this->save([$this->row(['takeoff' => '', 'landing' => ''])], [$this->booking => 'Wetter']));
        self::assertSame('kein_flug', $this->bookingCol('capture_state'));
        self::assertSame('Wetter', $this->bookingCol('capture_note'));
        $this->get($this->url());
        self::assertStringNotContainsString('offen</b>', $this->content());

        self::assertSame(302, $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950'])], [$this->booking => '']));
        self::assertNull($this->bookingCol('capture_state'));
        $id = $this->flights()[0]->getId();
        self::assertSame(200, $this->save([], [$this->booking => 'Technik']));
        self::assertStringContainsString('geht nur ohne Flüge', $this->content());

        self::assertSame(302, $this->save([$this->row(['id' => $id, 'takeoff' => '0905', 'landing' => '0950', 'delete' => '1'])], [$this->booking => 'Technik']));
        self::assertCount(0, $this->flights());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT is_deleted FROM fres_flight WHERE id = ?', [$id]), 'nur markiert');
        self::assertSame('kein_flug', $this->bookingCol('capture_state'));
    }

    /** Flugzeug und Flüge eines anderen Mandanten sind tabu. */
    public function testTenantIsolation(): void
    {
        $other      = $this->createTenant('Anderer Verein');
        $otherPlane = $this->createAircraft($other, 'D-EOTH');
        self::assertSame(302, $this->post('/web/abrechnung/flugbuch/speichern', ['flugzeug' => $otherPlane->getId(), 'monat' => '2026-11',
            'rows' => [$this->row(['booking' => '', 'takeoff' => '0905', 'landing' => '0950'])]]));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fres_flight'));
        $this->get('/web/abrechnung/flugbuch?flugzeug=' . $otherPlane->getId() . '&monat=2026-11');
        self::assertStringNotContainsString('D-EOTH', $this->content());

        self::assertSame(200, $this->save([$this->row(['id' => '999999', 'takeoff' => '0905', 'landing' => '0950'])]));
        self::assertStringContainsString('existiert nicht mehr', $this->content());
        self::assertSame(200, $this->save([$this->row(['pilot' => $this->createUser($other, 'fremd')->getId(), 'takeoff' => '0905', 'landing' => '0950'])]));
        self::assertStringContainsString('Bitte wähle den Piloten', $this->content());
    }

    // ------------------------------------------------------------------ Helfer

    /** Adresse der Arbeitsliste für November 2026. */
    private function url(): string
    {
        return '/web/abrechnung/flugbuch?flugzeug=' . $this->plane->getId() . '&monat=2026-11';
    }

    /** Eine Formularzeile zur Reservierung, mit Abweichungen. */
    private function row(array $over = []): array
    {
        return $over + ['id' => '', 'booking' => (string) $this->booking, 'date' => '2026-11-10', 'takeoff' => '', 'landing' => '',
            'dep' => 'EDFV', 'arr' => 'EDFV', 'landings' => '1', 'type' => (string) $this->school->getId(),
            'pilot' => (string) $this->pilot->getId(), 'instructor' => (string) $this->fi->getId(), 'invoice' => '', 'remark' => ''];
    }

    /** Schickt die Arbeitsliste ab und liefert den Status. */
    private function save(array $rows, array $noFlight = []): int
    {
        return $this->post('/web/abrechnung/flugbuch/speichern', ['flugzeug' => $this->plane->getId(), 'monat' => '2026-11', 'rows' => $rows, 'noflight' => $noFlight]);
    }

    /** @return list<Flight> nicht gelöschte Flüge des Testflugzeugs nach Startzeit */
    private function flights(): array
    {
        $this->em->clear();

        return $this->em->getRepository(Flight::class)->findBy(['aircraftId' => $this->plane->getId(), 'isDeleted' => false], ['takeoffUtc' => 'ASC']);
    }

    /** Liest eine Spalte der Test-Reservierung direkt aus der Datenbank. */
    private function bookingCol(string $col): ?string
    {
        $v = $this->em->getConnection()->fetchOne("SELECT {$col} FROM FRes_booking WHERE id = ?", [$this->booking]);

        return $v === false ? null : $v;
    }

    /** Ruft eine Seite per GET auf und liefert den Status. */
    private function get(string $uri): int
    {
        $this->client->request('GET', $uri);

        return $this->client->getResponse()->getStatusCode();
    }

    /** Schickt ein Formular per POST (mit Origin wie der Browser) und liefert den Status. */
    private function post(string $uri, array $fields = []): int
    {
        $this->client->request('POST', $uri, $fields, [], ['HTTP_ORIGIN' => 'http://localhost']);

        return $this->client->getResponse()->getStatusCode();
    }

    /** Liefert den Inhalt der letzten Antwort. */
    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }
}
