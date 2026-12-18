<?php

namespace App\Tests\Integration\Billing;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\AccountDiscount;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Flight;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\PriceGroup;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresAccounts;
use App\Entity\FresAircraft;
use App\Entity\FresClient;
use App\Tests\DatabaseTestCase;

/**
 * Seite „Abrechnung → Flugbuch" (Stufe 2b/2c): Rechte, Vorbelegung aus Reservierungen, Speichern mit Blockzeit und
 * Landegebühr, Fehler (nichts gespeichert, Eingaben bleiben), „kein Flug", Löschen, Mandantentrennung, Hinweise,
 * Klärung, Monatsprüfung und die Flugliste „Flüge & Prüfung".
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
        self::assertStringContainsString('href="/web/abrechnung/monat"', $this->content(), 'Menüpunkt Monatsabrechnung');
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
        self::assertStringContainsString('<b class="bad">1 offen</b>', $html);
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
            $this->row(['takeoff' => '09:52', 'landing' => '10:20']),   // 2 Min. nach der Landung wieder gestartet = Weiterflug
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
        self::assertSame(30, $f[1]->getBlockMinutes(), 'Weiterflug: 28 + 0 + 2');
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

    /** Hinweise: fehlender Flugzeug-/Lehrerpreis und Lücke in der Kette; mit Preisen verschwinden die Preis-Hinweise. */
    public function testWarnings(): void
    {
        $this->save([
            $this->row(['takeoff' => '0905', 'landing' => '0950']),
            $this->row(['booking' => '', 'date' => '2026-11-12', 'takeoff' => '1400', 'landing' => '1430', 'dep' => 'EDFM', 'type' => $this->charter->getId(), 'instructor' => '']),
        ]);
        $this->get($this->url());
        $html = $this->content();
        self::assertStringContainsString('Kein Flugzeugpreis (Schulung) am 10.11.2026', $html);
        self::assertStringContainsString('Kein Lehrerpreis am 10.11.2026', $html);
        self::assertStringContainsString('Start in EDFM, der Flug davor (10.11. 09:05) landete in EDFV', $html);
        self::assertStringContainsString('<b class="warn">2 mit Hinweis</b>', $html);

        $cid = $this->tenant->getId();
        foreach (['school', 'charter'] as $k) {
            $this->em->persist((new AircraftRate($cid, $this->plane->getId(), null, $k, new \DateTimeImmutable('2026-01-01'), '2.00000'))->touchBy('test'));
        }
        $this->em->persist((new InstructorRate($cid, null, new \DateTimeImmutable('2026-01-01'), '0.75000'))->touchBy('test'));
        $this->em->flush();
        $this->get($this->url());
        self::assertStringNotContainsString('Kein Flugzeugpreis', $this->content());
        self::assertStringNotContainsString('Kein Lehrerpreis', $this->content());
        self::assertStringContainsString('fehlt ein Flug?', $this->content(), 'Ketten-Hinweis bleibt');
    }

    /** „Zur Klärung zurückhalten" braucht eine Bemerkung und setzt den Status; Haken weg = wieder erfasst. */
    public function testHold(): void
    {
        self::assertSame(200, $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950', 'hold' => '1'])]));
        self::assertStringContainsString('Bitte schreib in die Bemerkung', $this->content());
        self::assertSame(302, $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950', 'hold' => '1', 'remark' => 'Zeiten unleserlich'])]));
        $f = $this->flights()[0];
        self::assertSame(Flight::STATUS_BLOCKED, $f->getStatus());
        $this->get($this->url());
        self::assertStringContainsString('>Klärung</span>', $this->content());
        self::assertSame(302, $this->save([$this->row(['id' => $f->getId(), 'takeoff' => '0905', 'landing' => '0950', 'remark' => 'ok'])]));
        self::assertSame(Flight::STATUS_CAPTURED, $this->flights()[0]->getStatus());
    }

    /** „Ohne Rechnung" mit Grund: Klärung und ohne Rechnung schließen sich aus, Sonstiges braucht Bemerkung, Rücknahme geht. */
    public function testNoCharge(): void
    {
        self::assertSame(200, $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950', 'hold' => '1', 'remark' => 'x', 'noCharge' => 'werkstatt'])]));
        self::assertStringContainsString('entweder zur Klärung oder ohne Rechnung', $this->content());
        self::assertSame(200, $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950', 'noCharge' => 'sonstiges'])]));
        self::assertStringContainsString('warum der Flug ohne Rechnung bleibt', $this->content());

        self::assertSame(302, $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950', 'noCharge' => 'werkstatt'])]));
        $f = $this->flights()[0];
        self::assertSame([Flight::STATUS_NO_CHARGE, 'werkstatt'], [$f->getStatus(), $f->getNoChargeReason()]);
        $this->get($this->url());
        self::assertStringContainsString('>ohne Rechnung</span>', $this->content());
        $this->get('/web/abrechnung/fluege?monat=2026-11&status=ohnerechnung');
        self::assertStringContainsString('Ohne Rechnung: Werkstattflug', $this->content());

        self::assertSame(302, $this->save([$this->row(['id' => $f->getId(), 'takeoff' => '0905', 'landing' => '0950'])]));
        $f = $this->flights()[0];
        self::assertSame([Flight::STATUS_CAPTURED, null], [$f->getStatus(), $f->getNoChargeReason()], 'zurückgenommen');
    }

    /**
     * Monat prüfen: nicht bei offener Reservierung. Geprüfte Flüge bleiben änderbar: unverändert gespeichert bleiben sie
     * geprüft, geändert geht nur dieser Flug zurück auf „erfasst". Flüge in einem Rechnungsentwurf sind ganz gesperrt.
     * „Prüfung aufheben" setzt den Monat zurück.
     */
    public function testMonthCheck(): void
    {
        $check = fn (string $a) => $this->post('/web/abrechnung/flugbuch/pruefen', ['flugzeug' => $this->plane->getId(), 'monat' => '2026-11', 'aktion' => $a]);
        self::assertSame(302, $check('pruefen'));
        $this->client->followRedirect();
        self::assertStringContainsString('Noch 1 Reservierung ist offen', $this->content());

        $loose = ['booking' => '', 'type' => $this->charter->getId(), 'instructor' => ''];
        $this->save([
            $this->row(['takeoff' => '0905', 'landing' => '0950']),
            $this->row($loose + ['date' => '2026-11-12', 'takeoff' => '1400', 'landing' => '1430']),
            $this->row($loose + ['date' => '2026-11-13', 'takeoff' => '1400', 'landing' => '1430']),
        ]);
        self::assertSame(302, $check('pruefen'));
        self::assertResponseRedirects('/web/abrechnung/monat?monat=2026-11', null, 'nach dem Prüfen zurück zur Monatsübersicht');
        $this->client->followRedirect();
        self::assertStringContainsString('D-EFLB November 2026 ist geprüft: 3 Flüge', $this->content());
        $this->get($this->url());
        self::assertStringContainsString('Prüfung aufheben', $this->content());
        self::assertMatchesRegularExpression('/name="rows\[0\]\[times\]" value="09:05 09:50"(?![^>]*disabled)[^>]*>/', $this->content(), 'geprüfter Flug ist änderbar');
        [$a, $b, $c] = $this->flights();
        $same = fn (Flight $f, array $over = []) => $this->row($over + ['id' => (string) $f->getId(), 'booking' => (string) ($f->getBookingId() ?? ''),
            'date' => $f->getTakeoffUtc()->format('Y-m-d'), 'takeoff' => $f->getTakeoffUtc()->format('Hi'), 'landing' => $f->getLandingUtc()->format('Hi'),
            'type' => (string) $f->getFlightTypeId(), 'instructor' => (string) ($f->getInstructorAccountId() ?? '')]);

        // ganze Liste gespeichert, nur bei einem Flug die Zeit korrigiert → nur der geht zurück auf „erfasst"
        self::assertSame(302, $this->save([$same($a, ['takeoff' => '0910']), $same($b), $same($c)]));
        $this->client->followRedirect();
        self::assertStringContainsString('1 geprüfter Flug wurde geändert', $this->content());
        [$a, $b, $c] = $this->flights();
        self::assertSame('09:10', $a->getTakeoffUtc()->format('H:i'));
        self::assertSame([Flight::STATUS_CAPTURED, Flight::STATUS_CHECKED, Flight::STATUS_CHECKED], [$a->getStatus(), $b->getStatus(), $c->getStatus()]);

        // im Rechnungsentwurf: gesperrt, Änderung wird nicht übernommen
        $conn = $this->em->getConnection();
        $conn->insert('fres_invoice', ['clientid' => $this->plane->getClientid(), 'doc_type' => 'R', 'status' => 'entwurf', 'mode' => 'probe', 'name1' => 'Test', 'invoice_date' => '2026-12-01',
            'net_total' => '0.00', 'gross_total' => '0.00', 'source' => 'flyres', 'created_at' => '2026-12-01 10:00:00']);
        $conn->executeStatement('UPDATE fres_flight SET invoice_id = ? WHERE id = ?', [(int) $conn->lastInsertId(), $c->getId()]);
        $this->get($this->url());
        self::assertStringContainsString('im Entwurf', $this->content());
        self::assertStringContainsString('Steht in einem Rechnungsentwurf', $this->content());
        $this->save([$same($c, ['takeoff' => '1300'])]);
        self::assertSame('14:00', $this->flights()[2]->getTakeoffUtc()->format('H:i'), 'Flug im Entwurf bleibt unverändert');

        self::assertSame(302, $check('aufheben'));
        self::assertSame(Flight::STATUS_CAPTURED, $this->flights()[1]->getStatus());
    }

    /** Flugliste: Monatsstand je Flugzeug, Filter nach Status und Suche, nur mit Recht. */
    public function testFlightsList(): void
    {
        self::assertSame(200, $this->get('/web/abrechnung/fluege?monat=2026-11'));
        self::assertStringContainsString('Reservierungen offen', $this->content());
        $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950', 'remark' => 'Platzrunden'])]);
        self::assertSame(200, $this->get('/web/abrechnung/fluege?monat=2026-11'));
        $html = $this->content();
        self::assertStringContainsString('Flüge (1)', $html);
        self::assertStringContainsString('Test, Pilot · Test, Lehrer', $html);
        self::assertStringContainsString('09:05–09:50', $html);
        self::assertStringContainsString('Platzrunden', $html);
        $this->get('/web/abrechnung/fluege?monat=2026-11&status=geprueft');
        self::assertStringContainsString('Flüge (0)', $this->content());
        $this->get('/web/abrechnung/fluege?monat=2026-11&q=platzr');
        self::assertStringContainsString('Flüge (1)', $this->content());
        $this->get('/web/abrechnung/fluege?monat=2026-11&q=xyz');
        self::assertStringContainsString('Flüge (0)', $this->content());

        $this->loginAs($this->pilot);
        self::assertSame(403, $this->get('/web/abrechnung/fluege'));
        self::assertSame(403, $this->post('/web/abrechnung/flugbuch/pruefen', ['flugzeug' => $this->plane->getId(), 'monat' => '2026-11']));
    }

    /** Rabatt-Geschichte: für einen Flug im früheren Zeitraum gilt der damalige Rabatt, danach der aktuelle. */
    public function testDiscountHistory(): void
    {
        $cid = $this->tenant->getId();
        $this->em->persist((new AircraftRate($cid, $this->plane->getId(), null, 'charter', new \DateTimeImmutable('2026-01-01'), '2.00000'))->touchBy('test'));
        $this->em->persist((new AccountBilling($this->pilot->getId(), $cid))->setDiscountPct('10.00'));
        $this->em->persist((new AccountDiscount($cid, $this->pilot->getId(), null, new \DateTimeImmutable('2026-11-30'), '20.00'))->touchBy('test'));
        $this->em->flush();

        $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950'])]);
        $this->get($this->url());
        self::assertStringContainsString('Rabatt 20 % = -20,00 €', $this->content(), 'Flug im November: damaliger Rabatt');

        $this->em->getConnection()->executeStatement('UPDATE fres_account_discount SET valid_to = ? WHERE account_id = ?', ['2026-10-31', $this->pilot->getId()]);
        $this->get($this->url());
        self::assertStringContainsString('Rabatt 10 % = -10,00 €', $this->content(), 'nach dem Zeitraum: aktueller Rabatt');
    }

    /**
     * Kostenvorschau: Schulung ohne Schulungspreis nimmt den Charterpreis, Lehrer separat, Rabatt nur aufs Flugzeug,
     * Landegebühr mit MwSt; Preisgruppe des Piloten geht vor Standard; Preis nach Flugtag.
     */
    public function testCosts(): void
    {
        $cid = $this->tenant->getId();
        $this->em->persist((new AircraftRate($cid, $this->plane->getId(), null, 'charter', new \DateTimeImmutable('2026-01-01'), '2.00000'))->touchBy('test'));
        $this->em->persist((new AircraftRate($cid, $this->plane->getId(), null, 'charter', new \DateTimeImmutable('2026-12-01'), '9.00000'))->touchBy('test'));
        $this->em->persist((new InstructorRate($cid, null, new \DateTimeImmutable('2026-01-01'), '0.50000'))->touchBy('test'));
        $this->em->persist((new AccountBilling($this->pilot->getId(), $cid))->setDiscountPct('10.00'));
        $this->em->flush();

        // A: 50 Min. Block → Flugzeug 100,00 − 10 % = 90,00; Lehrer 50 × 0,5 = 25,00 − 10 %; Landegebühr 3 × 10 = 30,00 → netto 142,50, brutto 169,58
        $this->save([$this->row(['takeoff' => '0905', 'landing' => '0950', 'landings' => '3'])]);
        $this->get($this->url());
        self::assertStringContainsString('169,58 €', $this->content());
        self::assertStringContainsString('Flugzeug 50 Min. × 2,00000 = 100,00 € (Charterpreis) · Rabatt 10 % = -12,50 € · Lehrer 50 Min. × 0,50000 = 25,00 € · Landegebühr 30,00 € · netto 142,50 €, brutto 169,58 €', $this->content());
        self::assertStringNotContainsString('Kein Flugzeugpreis', $this->content(), 'Schulung fällt auf Charter zurück');

        $this->get('/web/abrechnung/fluege?monat=2026-11');
        self::assertMatchesRegularExpression('/Summe \(€\).*?90,00.*?22,50.*?30,00.*?142,50.*?169,58/s', $this->content());

        // Preisgruppe des Piloten geht vor
        $group = (new PriceGroup($cid, 'Fluglehrer'))->touchBy('test');
        $this->em->persist($group);
        $this->em->persist((new AircraftRate($cid, $this->plane->getId(), $group, 'charter', new \DateTimeImmutable('2026-01-01'), '1.00000'))->touchBy('test'));
        $this->em->flush();
        $this->em->getRepository(AccountBilling::class)->findOneBy(['accountId' => $this->pilot->getId()])->setPriceGroup($group)->setDiscountPct('0.00');
        $this->em->flush();
        $this->get($this->url());
        self::assertStringContainsString('Flugzeug 50 Min. × 1,00000 = 50,00 € (Charterpreis) [Fluglehrer]', $this->content());

        // Lehrerpreis nur für diesen Schüler (0 €) geht dem Preis des Lehrers und „alle Lehrer“ vor; anderer Schüler zahlt normal
        $this->em->persist((new InstructorRate($cid, $this->fi->getId(), new \DateTimeImmutable('2026-01-01'), '0.80000'))->touchBy('test'));
        $this->em->persist((new InstructorRate($cid, $this->fi->getId(), new \DateTimeImmutable('2026-01-01'), '0.00000'))->setPilotAccountId($this->pilot->getId())->touchBy('test'));
        $other = $this->createUser($this->tenant, 'anderer');
        $this->em->persist((new InstructorRate($cid, $this->fi->getId(), new \DateTimeImmutable('2026-01-01'), '0.10000'))->setPilotAccountId($other->getId())->touchBy('test'));
        $this->em->flush();
        $this->get($this->url());
        self::assertStringContainsString('Lehrer 50 Min. × 0,00000 = 0,00 €', $this->content());
        $this->em->createQuery('DELETE FROM ' . InstructorRate::class . ' r WHERE r.pilotAccountId = :p')->setParameter('p', $this->pilot->getId())->execute();
        $this->get($this->url());
        self::assertStringContainsString('Lehrer 50 Min. × 0,80000 = 40,00 €', $this->content(), 'ohne Schüler-Preis: Preis des Lehrers');
    }

    /**
     * Weiterflug ohne Abstellen: derselbe Pilot startet höchstens 5 Minuten nach der Landung am selben Platz wieder →
     * keine Rollzeit vor dem Start (3), nur die 2 nach der Landung. Größere Pause oder anderer Platz = volle Rollzeit.
     */
    public function testContinuedFlightGetsNoTaxiBefore(): void
    {
        $base = ['type' => $this->charter->getId(), 'instructor' => '', 'booking' => ''];
        self::assertSame(302, $this->save([
            $this->row($base + ['takeoff' => '0900', 'landing' => '0930', 'arr' => 'EDFM']),
            $this->row($base + ['takeoff' => '0930', 'landing' => '1000', 'dep' => 'EDFM']),           // sofort weiter
            $this->row($base + ['takeoff' => '1010', 'landing' => '1040']),                             // 10 Min. Pause
        ]));
        $f = $this->flights();
        self::assertSame([35, 32, 35], array_map(static fn (Flight $x) => $x->getBlockMinutes(), $f));
        self::assertSame([false, true, false], array_map(static fn (Flight $x) => $x->isContinued(), $f));
        $this->get($this->url());
        self::assertStringContainsString('Weiterflug', $this->content());

        // später nachgetragen: schließt 4 Minuten an den gespeicherten Flug (Landung 10:40 in EDFV) an
        self::assertSame(302, $this->save([$this->row($base + ['takeoff' => '1044', 'landing' => '1100'])]));
        self::assertSame(18, $this->flights()[3]->getBlockMinutes(), '16 Min. Flug + 2 nach der Landung');
    }

    /**
     * Löschen und „nicht geflogen" einheitlich: erste Zeile einer Reservierung hat „nicht geflogen" (auch mit gespeichertem
     * Flug – der wird dabei gelöscht), selbst angelegte Zeilen (Abschnitt, Flug ohne Reservierung) eine Mülltonne.
     */
    public function testFlightDidNotTakePlace(): void
    {
        $this->save([
            $this->row(['takeoff' => '0905', 'landing' => '0950']),
            $this->row(['takeoff' => '0952', 'landing' => '1020']),
            $this->row(['booking' => '', 'date' => '2026-11-12', 'takeoff' => '1400', 'landing' => '1430']),
        ]);
        [$a, $leg, $loose] = $this->flights();
        $crawler = $this->client->request('GET', $this->url());
        self::assertStringNotContainsString('Grund:', $this->content(), 'ohne Grund (kennt die Buchhaltung nicht)');
        self::assertStringNotContainsString('Flug löschen</label>', $this->content(), 'kein verstecktes Häkchen mehr');
        self::assertCount(1, $crawler->filter('tbody.fl-item .fl-nfbtn'), 'nur die erste Zeile der Reservierung, auch wenn gespeichert');
        self::assertCount(2, $crawler->filter('tbody.fl-item .fl-trash'), 'Abschnitt und Flug ohne Reservierung');

        // Mülltonne beim Flug ohne Reservierung (wie der Browser: verstecktes Feld = 1)
        $form = $crawler->filter('#fl_form')->form();
        $idx = static function ($form, int $id): int {      // Zeilennummer eines gespeicherten Flugs im Formular
            for ($n = 0; $n < 20; $n++) {
                if ($form->has("rows[$n][id]") && (int) $form["rows[$n][id]"]->getValue() === $id) {
                    return $n;
                }
            }
            self::fail('Flug nicht im Formular');
        };
        $form['rows[' . $idx($form, $loose->getId()) . '][delete]'] = '1';
        $this->client->submit($form);
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertCount(2, $this->flights());

        // „nicht geflogen" an der Reservierung: ihre gespeicherten Flüge werden gelöscht
        $form = $this->client->request('GET', $this->url())->filter('#fl_form')->form();
        $form['rows[' . $idx($form, $a->getId()) . '][delete]'] = '1';
        $form['rows[' . $idx($form, $leg->getId()) . '][delete]'] = '1';
        $form['noflight[' . $this->booking . ']'] = 'nicht geflogen';
        $this->client->submit($form);
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->flights());
        self::assertSame('kein_flug', $this->bookingCol('capture_state'));
    }

    /**
     * Fehler vom 18.12.: Seite mit geprüftem Flug ohne Reservierung wie im Browser abschicken – dessen Flugart muss
     * mitkommen, sonst scheitert jedes Speichern („Bitte wähle die Flugart"). Geänderter Abschnitt wird gespeichert.
     */
    public function testEditCheckedPageWithLooseFlight(): void
    {
        $this->save([
            $this->row(['takeoff' => '1154', 'landing' => '1203']),
            $this->row(['takeoff' => '1203', 'landing' => '1300']),
            $this->row(['booking' => '', 'date' => '2026-11-10', 'takeoff' => '1422', 'landing' => '1452']),
        ]);
        $this->post('/web/abrechnung/flugbuch/pruefen', ['flugzeug' => $this->plane->getId(), 'monat' => '2026-11', 'aktion' => 'pruefen']);
        self::assertSame([Flight::STATUS_CHECKED, Flight::STATUS_CHECKED, Flight::STATUS_CHECKED], array_map(static fn ($f) => $f->getStatus(), $this->flights()));
        $form = $this->client->request('GET', $this->url())->filter('#fl_form')->form();
        $form['rows[0][times]'] = '10:54 1158';
        $this->client->submit($form);
        self::assertSame(302, $this->client->getResponse()->getStatusCode(), 'gespeichert, keine Fehlerzeile');
        $f = $this->flights();
        self::assertSame(['10:54', '11:58'], [$f[0]->getTakeoffUtc()->format('H:i'), $f[0]->getLandingUtc()->format('H:i')]);
        self::assertSame([Flight::STATUS_CAPTURED, Flight::STATUS_CHECKED, Flight::STATUS_CHECKED], array_map(static fn ($x) => $x->getStatus(), $f));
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
