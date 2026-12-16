<?php

namespace App\Tests\Integration\Legacy;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\AccountDiscount;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\Flight;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresAccounts;
use App\Entity\FresAircraft;
use App\Entity\FresClient;
use App\Legacy\FlightImporter;
use App\Legacy\FlightSource;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\DbfWriter;

/**
 * Übernahme der Altsystem-Flüge (Stufe 2e): abgerechnete und blockierte Flüge werden übernommen (Zeiten, Lehrer über
 * lehrer.DBF, Landegebühr aus der Rechnung, Reservierung verknüpft), offene und unbekannte Kunden nicht; in FlyRes erfasste
 * Flüge werden verglichen statt überschrieben; ein zweiter Lauf aktualisiert statt zu verdoppeln; Abgleich mit der Rechnung.
 */
final class LegacyFlightImportTest extends DatabaseTestCase
{
    private string $dir;
    private FresClient $tenant;
    private FresAccounts $pilot;
    private FresAccounts $fi;
    private FresAircraft $plane;
    private int $booking;

    /** Mandant mit Flugarten, Preisen, Rollzeit 3/2, Landegebühr EDFV 10 €, Kunde 1234, Reservierung und Altsystem-Dateien. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $cid          = $this->tenant->getId();
        $this->pilot  = $this->createUser($this->tenant, 'pilot');
        $this->fi     = $this->createUser($this->tenant, 'lehrer', ['ROLE_FI']);
        $this->plane  = $this->createAircraft($this->tenant, 'D-EASH');
        foreach ([
            (new FlightType($cid, 'A', 'Ausbildung'))->setWithInstructor(true)->setRateKind('school')->touchBy('t'),
            (new FlightType($cid, 'C', 'Charter'))->setRateKind('charter')->touchBy('t'),
            (new AircraftRate($cid, $this->plane->getId(), null, 'charter', new \DateTimeImmutable('2026-01-01'), '2.00000'))->touchBy('t'),
            (new InstructorRate($cid, null, new \DateTimeImmutable('2026-01-01'), '0.50000'))->touchBy('t'),
            (new LandingFeeRule($cid, 'EDFV', new \DateTimeImmutable('2026-01-01'), '10.00000'))->setPriceBasis('netto')->touchBy('t'),
            new TaxiRule($cid, new \DateTimeImmutable('2021-02-01'), 3, 2),
            (new AccountBilling($this->pilot->getId(), $cid))->setLegacyCustomerNumber('1234'),
            (new AccountBilling($this->fi->getId(), $cid))->setLegacyCustomerNumber('7777'),
        ] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();
        $conn = $this->em->getConnection();
        $conn->insert('FRes_booking', ['clientid' => $cid, 'aircraftID' => $this->plane->getId(), 'itemstart' => '2026-11-10 10:00:00',
            'itemstop' => '2026-11-10 12:00:00', 'status' => '0', 'createdDate' => '2026-11-01 08:00:00',
            'owner_user_id' => $this->pilot->getId(), 'createdByUserID' => $this->pilot->getId()]);
        $this->booking = (int) $conn->lastInsertId();

        $this->dir = sys_get_temp_dir() . '/flyres-fluege-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/daten', 0777, true);
        $f = ['FLUGNR', 'DATUM', 'KENNUNG', 'KUNDENNR', 'LEHRER', 'FLUGART', 'STARTZEIT', 'LANDEZEIT', 'OFFBLOCK', 'ONBLOCK', 'FLUGDAUER',
              'STARTNACH', 'LANDUNGAUS', 'LANDUNGEN', 'RECHNUNGNR', 'RECHARTS', 'BEMERKUNG'];
        $row = static fn (array $o) => $o + ['DATUM' => '20261110', 'KENNUNG' => 'EASH', 'KUNDENNR' => '1234', 'LEHRER' => 'TL', 'FLUGART' => 'A',
            'STARTZEIT' => '09:05', 'LANDEZEIT' => '09:50', 'OFFBLOCK' => '09:02', 'ONBLOCK' => '09:52', 'FLUGDAUER' => '00:50',
            'STARTNACH' => 'EDFV', 'LANDUNGAUS' => 'EDFV', 'LANDUNGEN' => '3', 'RECHNUNGNR' => 'R260001', 'RECHARTS' => 'gedruckt', 'BEMERKUNG' => ''];
        DbfWriter::write($this->dir . '/daten/flugbuch.DBF', $f, [
            $row(['FLUGNR' => '100']),
            $row(['FLUGNR' => '101', 'DATUM' => '20261111', 'RECHNUNGNR' => '', 'RECHARTS' => 'offen']),
            $row(['FLUGNR' => '102', 'DATUM' => '20261112', 'KUNDENNR' => '9999']),
            $row(['FLUGNR' => '103', 'DATUM' => '20261113', 'LEHRER' => '', 'FLUGART' => 'C', 'RECHNUNGNR' => '', 'RECHARTS' => 'blockiert', 'LANDUNGAUS' => 'EDFM']),
            $row(['FLUGNR' => '104', 'DATUM' => '20261114', 'LEHRER' => 'XX', 'FLUGART' => 'C', 'STARTZEIT' => '14:00', 'LANDEZEIT' => '14:30', 'OFFBLOCK' => '13:57', 'ONBLOCK' => '14:32', 'FLUGDAUER' => '00:35']),
            $row(['FLUGNR' => '105', 'DATUM' => '20261115', '_deleted' => '1']),
            $row(['FLUGNR' => '106', 'DATUM' => '20261116', 'LEHRER' => 'OL']),
            $row(['FLUGNR' => '107', 'DATUM' => '20261117', 'KUNDENNR' => '5678']),
            $row(['FLUGNR' => '108', 'DATUM' => '20261118', 'LEHRER' => 'TT']),
            $row(['FLUGNR' => '109', 'DATUM' => '20261119', 'LEHRER' => '']),   // Schulflug ohne Lehrer-Kürzel
            // blockiert 2025: Charter mit „ASW" → ohne Rechnung (Vereinskonto); Charter ohne Hinweis bleibt Klärung
            $row(['FLUGNR' => '110', 'DATUM' => '20250610', 'LEHRER' => '', 'FLUGART' => 'C', 'RECHNUNGNR' => '', 'RECHARTS' => 'blockiert', 'BEMERKUNG' => 'ASW!']),
            $row(['FLUGNR' => '111', 'DATUM' => '20250611', 'LEHRER' => '', 'FLUGART' => 'C', 'RECHNUNGNR' => '', 'RECHARTS' => 'blockiert']),
            // blockiert 2025: Fluglehrer fliegt selbst → ohne Rechnung (Fluglehrerflug)
            $row(['FLUGNR' => '113', 'DATUM' => '20250612', 'KUNDENNR' => '7777', 'LEHRER' => '', 'FLUGART' => 'C', 'RECHNUNGNR' => '', 'RECHARTS' => 'blockiert']),
            // blockiert 2022 ohne Hinweis → ohne Rechnung (Sonstiges, verjährt)
            $row(['FLUGNR' => '112', 'DATUM' => '20220301', 'LEHRER' => '', 'FLUGART' => 'C', 'RECHNUNGNR' => '', 'RECHARTS' => 'blockiert']),
        ]);
        // 5678 = zweite Kundennummer derselben Person wie 1234 (gleicher Name) → wird über den Namen zugeordnet
        DbfWriter::write($this->dir . '/daten/piloten.DBF', ['KUNDENNR', 'NAME', 'VORNAME'], [
            ['KUNDENNR' => '1234', 'NAME' => 'Test', 'VORNAME' => 'Pilot'],
            ['KUNDENNR' => '5678', 'NAME' => 'Test', 'VORNAME' => 'Pilot'],
            ['KUNDENNR' => '9999', 'NAME' => 'Anders', 'VORNAME' => 'Jemand'],
            ['KUNDENNR' => '7777', 'NAME' => 'Fi', 'VORNAME' => 'Selbst'],
        ]);
        DbfWriter::write($this->dir . '/daten/lehrer.DBF', ['LEHRER', 'NAME', 'VORNAME', 'KNR'], [
            ['LEHRER' => 'TL', 'NAME' => 'Test', 'VORNAME' => 'Lehrer', 'KNR' => ''],
            // früherer Lehrer: nur noch als gelöschter Satz, Name im Format „Nachname, Vorname"
            ['LEHRER' => 'OL', 'NAME' => 'Test, Lehrer', 'VORNAME' => '', 'KNR' => '', '_deleted' => '1'],
        ]);
        DbfWriter::write($this->dir . '/daten/rechposi.DBF', ['FLUGNR', 'PA', 'MENGE', 'EP', 'GP', 'RABATT', 'LEISTUNGSDATUM', 'DATUM', 'LANDUNGAUS'], [
            ['FLUGNR' => '100', 'PA' => 'F1', 'MENGE' => '50', 'EP' => '2.50000', 'GP' => '125.00', 'RABATT' => '0', 'LEISTUNGSDATUM' => '20261110', 'DATUM' => '20261130'],
            ['FLUGNR' => '100', 'PA' => 'FT', 'MENGE' => '50', 'EP' => '0.00000', 'GP' => '0.00', 'RABATT' => '0', 'LEISTUNGSDATUM' => '20261110', 'DATUM' => '20261130'],
            ['FLUGNR' => '100', 'PA' => 'LD', 'MENGE' => '3', 'EP' => '10.00000', 'GP' => '30.00', 'RABATT' => '0', 'LEISTUNGSDATUM' => '20261110', 'DATUM' => '20261130'],
        ]);
    }

    /** Räumt die Altsystem-Testdateien weg. */
    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/daten/*') ?: []);
        @rmdir($this->dir . '/daten');
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** Übernahme, Abgleich und Wiederholung. */
    public function testImport(): void
    {
        $res = $this->run_(true);
        self::assertSame(['gelesen' => 13, 'neu' => 12, 'aktualisiert' => 0, 'mit Reservierung' => 1, 'abgerechnet' => 6, 'ohne Rechnung (blockiert, eingeordnet)' => 3, 'Klärung (blockiert)' => 2,
            'Charter mit Lehrer ohne Lehrerpreis' => 0, 'offen: ohne Rechnung (bis 2022)' => 0, 'offen: Klärung' => 0, 'offen: erfasst (2026)' => 1], $res['stats']);
        self::assertSame(1, $res['unknown']['Kunde']);
        self::assertSame(1, $res['aliases']);
        self::assertSame(['XX' => 1], $res['unknown']['Lehrer']);

        $f = $this->flights();
        self::assertCount(12, $f);
        [$z, $x, $y, $v] = array_splice($f, 0, 4);   // die Flüge von 2022 und 2025 zuerst
        self::assertSame([Flight::STATUS_NO_CHARGE, 'lehrer'], [$v->getStatus(), $v->getNoChargeReason()]);
        self::assertSame([Flight::STATUS_NO_CHARGE, 'sonstiges', 'im Altsystem blockiert'], [$z->getStatus(), $z->getNoChargeReason(), $z->getRemark()]);
        self::assertSame([Flight::STATUS_NO_CHARGE, 'verein'], [$x->getStatus(), $x->getNoChargeReason()]);
        self::assertSame(Flight::STATUS_BLOCKED, $y->getStatus());
        [$a, $open, $b, $c, $d, $e, $g, $h] = $f;
        // im Altsystem offen (2026): erfasst zur Abrechnung in FlyRes, Landegebühr nach FlyRes-Regel (3 × 10)
        self::assertSame([Flight::STATUS_CAPTURED, 'im Altsystem nie abgerechnet', Flight::FEE_RULE, 30.0],
            [$open->getStatus(), $open->getRemark(), $open->getLandingFeeState(), (float) $open->getLandingFee()]);
        // Schulflug ohne Kürzel: Lehrerminuten wie im Altsystem (Schulpreis), berechnet zum Lehrerpreis für alle
        self::assertSame([null, 50], [$h->getInstructorAccountId(), $h->getInstructorMinutes()]);
        $kinds = \App\Billing\FlightLog::typeKinds(self::getContainer()->get(\App\Billing\FlightLog::class)->typesById($this->tenant->getId()));
        $cost  = self::getContainer()->get(\App\Billing\FlightCost::class)->forFlights($this->tenant->getId(), [$h], $kinds)[$h->getId()];
        self::assertSame([100.0, 25.0], [$cost['aircraft']['net'], $cost['instructor']['net']]);
        self::assertSame($this->fi->getId(), $g->getInstructorAccountId(), 'Vorgabe TT wie TL');
        self::assertSame($this->pilot->getId(), $e->getPilotAccountId(), 'zweite Kundennummer → gleiches Konto');
        self::assertSame($this->fi->getId(), $d->getInstructorAccountId(), 'gelöschter Lehrer-Satz zählt mit');
        self::assertSame([Flight::STATUS_BILLED, '260001', 100, Flight::SOURCE_LEGACY], [$a->getStatus(), $a->getLegacyInvoiceNo(), $a->getLegacyFlightNo(), $a->getSource()]);
        self::assertSame($this->booking, $a->getBookingId(), 'Reservierung 10–12 Uhr Ortszeit = 09–11 UTC');
        self::assertSame($this->fi->getId(), $a->getInstructorAccountId(), 'Lehrer über lehrer.DBF (Name)');
        self::assertSame(['09:02', '09:52', 50, 45, 50], [$a->getOffblockUtc()->format('H:i'), $a->getOnblockUtc()->format('H:i'),
            $a->getBlockMinutes(), $a->getFlightMinutes(), $a->getInstructorMinutes()]);
        self::assertSame([30.0, Flight::FEE_MANUAL], [(float) $a->getLandingFee(), $a->getLandingFeeState()]);
        self::assertSame([Flight::STATUS_BLOCKED, 'im Altsystem blockiert', 'EDFM', null], [$b->getStatus(), $b->getRemark(), $b->getArrIcao(), $b->getInstructorAccountId()]);
        self::assertNull($c->getInstructorAccountId(), 'unbekanntes Kürzel → ohne Lehrer');

        // Abgleich: 2,00 × 50 + 0,50 × 50 = 125,00 = Rechnung; 3 × 10 = 30 = Rechnung; Block 45 + 3 + 2 = 50
        self::assertSame(1, $res['compare']['n']);
        self::assertSame(1, $res['compare']['price']['ok']);
        self::assertSame(1, $res['compare']['fee']['ok']);
        self::assertSame(1, $res['compare']['block']['ok']);

        // In FlyRes entschieden: Klärungsfall 111 auf erfasst gesetzt → ein weiterer Lauf lässt ihn so
        $y = $this->em->find(Flight::class, $y->getId());
        $y->setStatus(Flight::STATUS_CAPTURED)->touchBy('martin');
        $this->em->flush();

        // Zweiter Lauf: aktualisiert, keine Doppel
        $res = $this->run_(true);
        self::assertSame([0, 11], [$res['stats']['neu'], $res['stats']['aktualisiert']]);
        self::assertSame(1, $res['skip']['in FlyRes schon entschieden (unverändert)']);
        self::assertSame(3, $res['stats']['ohne Rechnung (blockiert, eingeordnet)'], 'eigene Einordnung wird erneuert');
        self::assertCount(12, $this->flights());
        self::assertSame(Flight::STATUS_CAPTURED, $this->em->find(Flight::class, $y->getId())->getStatus());
    }

    /** Probelauf schreibt nichts; ein in FlyRes erfasster Flug zur gleichen Zeit wird verglichen statt übernommen. */
    public function testDryRunAndCapturedFlight(): void
    {
        $res = $this->run_(false);
        self::assertSame(12, $res['stats']['neu']);
        self::assertCount(0, $this->flights());

        $this->em->getConnection()->insert('fres_flight', ['clientid' => $this->tenant->getId(), 'aircraft_id' => $this->plane->getId(),
            'flight_type_id' => $this->em->getRepository(FlightType::class)->findOneBy(['code' => 'C', 'clientid' => $this->tenant->getId()])->getId(),
            'pilot_account_id' => $this->pilot->getId(), 'flight_date' => '2026-11-14', 'takeoff_utc' => '2026-11-14 14:05:00', 'landing_utc' => '2026-11-14 14:35:00',
            'offblock_utc' => '2026-11-14 14:02:00', 'onblock_utc' => '2026-11-14 14:37:00', 'flight_minutes' => 30, 'block_minutes' => 35,
            'dep_icao' => 'EDFV', 'arr_icao' => 'EDFV', 'landings' => 1, 'status' => 'erfasst', 'source' => 'erfasst', 'created_at' => '2026-11-20 10:00:00']);
        $res = $this->run_(true);
        self::assertSame(11, $res['stats']['neu']);
        self::assertCount(1, $res['compare']['both']);
        self::assertSame(104, $res['compare']['both'][0]['no']);
    }

    // ------------------------------------------------------------------ Helfer

    /**
     * Charterflug mit Lehrer, Lehrer im Altsystem 0 € → keine Lehrerminuten; Rabatt-Zeiträume und frühere
     * Landegebühr-Regeln (vor der vorhandenen Regel ab 2026) aus den Rechnungen.
     */
    public function testCharterWithInstructorAndHistories(): void
    {
        $f = ['FLUGNR', 'DATUM', 'KENNUNG', 'KUNDENNR', 'LEHRER', 'FLUGART', 'STARTZEIT', 'LANDEZEIT', 'OFFBLOCK', 'ONBLOCK', 'FLUGDAUER',
              'STARTNACH', 'LANDUNGAUS', 'LANDUNGEN', 'RECHNUNGNR', 'RECHARTS', 'BEMERKUNG'];
        $flights = $pos = [];
        // September 2025: 10 % Rabatt, Oktober: 0 % (Werktage); Flug 200 Charter mit Lehrer
        foreach (['20250902', '20250903', '20250904', '20251007', '20251008', '20251009'] as $i => $d) {
            $no = (string) (200 + $i);
            $flights[] = ['FLUGNR' => $no, 'DATUM' => $d, 'KENNUNG' => 'EASH', 'KUNDENNR' => '1234', 'LEHRER' => $i === 0 ? 'TL' : '', 'FLUGART' => 'C',
                'STARTZEIT' => '09:05', 'LANDEZEIT' => '09:50', 'OFFBLOCK' => '09:02', 'ONBLOCK' => '09:52', 'FLUGDAUER' => '00:50',
                'STARTNACH' => 'EDFV', 'LANDUNGAUS' => 'EDFV', 'LANDUNGEN' => '1', 'RECHNUNGNR' => 'R25' . $no, 'RECHARTS' => 'gedruckt', 'BEMERKUNG' => ''];
            $pct = $i < 3 ? '10' : '0';
            $pos[] = ['FLUGNR' => $no, 'PA' => 'F1', 'MENGE' => '50', 'EP' => '2.00000', 'GP' => '90.00', 'RABATT' => $pct, 'LEISTUNGSDATUM' => $d, 'DATUM' => $d, 'LANDUNGAUS' => ''];
            $pos[] = ['FLUGNR' => $no, 'PA' => 'FT', 'MENGE' => '50', 'EP' => '0.00000', 'GP' => '0.00', 'RABATT' => '0', 'LEISTUNGSDATUM' => $d, 'DATUM' => $d, 'LANDUNGAUS' => ''];
            $pos[] = ['FLUGNR' => $no, 'PA' => 'LD', 'MENGE' => '1', 'EP' => '8.00000', 'GP' => '8.00', 'RABATT' => '0', 'LEISTUNGSDATUM' => $d, 'DATUM' => $d, 'LANDUNGAUS' => 'EDFV'];
        }
        DbfWriter::write($this->dir . '/daten/flugbuch.DBF', $f, $flights);
        DbfWriter::write($this->dir . '/daten/rechposi.DBF', ['FLUGNR', 'PA', 'MENGE', 'EP', 'GP', 'RABATT', 'LEISTUNGSDATUM', 'DATUM', 'LANDUNGAUS'], $pos);

        $res = $this->run_(true, '2025-01-01');
        self::assertSame(1, $res['stats']['Charter mit Lehrer ohne Lehrerpreis']);
        $first = $this->flights()[0];
        self::assertSame([true, 0], [$first->getInstructorAccountId() !== null, $first->getInstructorMinutes()]);

        self::assertSame(['konten' => 1, 'zeitraeume' => 2], $res['discounts']);
        $disc = $this->em->getRepository(AccountDiscount::class)->findBy(['clientid' => $this->tenant->getId()], ['validTo' => 'ASC']);
        self::assertSame([['2025-09-01', '2025-09-30', '10.00'], ['2025-10-01', '2025-10-09', '0.00']],
            array_map(static fn (AccountDiscount $d) => [$d->getValidFrom()->format('Y-m-d'), $d->getValidTo()->format('Y-m-d'), $d->getDiscountPct()], $disc));

        self::assertSame(['EDFV' => 1], $res['feeRules']);
        $rule = $this->em->getRepository(LandingFeeRule::class)->findOneBy(['clientid' => $this->tenant->getId(), 'remark' => FlightImporter::DISCOUNT_REMARK]);
        self::assertSame(['2025-09-01', '2025-12-31', '8.00000', 'charter', '12345'],
            [$rule->getValidFrom()->format('Y-m-d'), $rule->getValidTo()->format('Y-m-d'), $rule->getPrice(), $rule->getRateKind(), $rule->getWeekdays()]);
        self::assertSame(6, $res['compare']['fee']['ok'] ?? 0, 'Landegebühr passt zur abgeleiteten Regel');

        // zweiter Lauf ersetzt die abgeleiteten Einträge statt sie zu verdoppeln
        $this->run_(true);
        self::assertCount(2, $this->em->getRepository(AccountDiscount::class)->findBy(['clientid' => $this->tenant->getId()]));
    }

    /** Startet die Übernahme (ab 2022-01-01, Abgleich ab $compareFrom, Vorgabe: Kürzel TT wie TL). */
    private function run_(bool $write, string $compareFrom = '2026-01-01'): array
    {
        $this->em->clear();

        return self::getContainer()->get(FlightImporter::class)->run($this->tenant->getId(), new FlightSource($this->dir), '2022-01-01', $compareFrom, $write, 'test', ['TT' => 'TL']);
    }

    /** @return list<Flight> Flüge des Mandanten nach Start */
    private function flights(): array
    {
        $this->em->clear();

        return $this->em->getRepository(Flight::class)->findBy(['clientid' => $this->tenant->getId(), 'isDeleted' => false], ['takeoffUtc' => 'ASC']);
    }
}
