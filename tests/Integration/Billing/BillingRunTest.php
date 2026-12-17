<?php

namespace App\Tests\Integration\Billing;

use App\Billing\InvoiceDrafts;
use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Flight;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresAccounts;
use App\Entity\FresAircraft;
use App\Entity\FresClient;
use App\Tests\DatabaseTestCase;

/**
 * Abrechnungslauf (Stufe 3a): Entwürfe aus geprüften Flügen mit Positionen wie im Altsystem, Lauf rückgängig,
 * Probebetrieb zurücksetzen – und dass dabei nie Altbelege oder echte Rechnungen berührt werden.
 */
final class BillingRunTest extends DatabaseTestCase
{
    private FresClient $tenant;
    private FresAccounts $admin;
    private FresAccounts $pilot;
    private FresAccounts $fi;
    private FresAircraft $plane;
    private FlightType $school;
    private int $booking;

    /** Mandant mit Abrechnung (Probebetrieb), Preisen, Rabatt 10 %, einem geprüften Schulflug am 10.11.2026 und einem Altbeleg. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $cid          = $this->tenant->getId();
        $this->admin  = $this->createUser($this->tenant, 'sysadmin', ['ROLE_SYSTEM_ADMIN']);
        $this->pilot  = $this->createUser($this->tenant, 'pilot');
        $this->fi     = $this->createUser($this->tenant, 'lehrer', ['ROLE_FI']);
        $this->fi->setLastname('Lehrmann');
        $this->plane  = $this->createAircraft($this->tenant, 'D-EFLB');

        $this->school = (new FlightType($cid, 'A', 'Ausbildung'))->setWithInstructor(true)->setRateKind('school')->touchBy('test');
        $rule         = (new LandingFeeRule($cid, 'EDFV', new \DateTimeImmutable('2026-01-01'), '10.00000'))->setPriceBasis('netto')->touchBy('test');
        foreach ([(new ClientBilling($cid))->setEnabled(true)->setTestMail('test@example.com')->touchBy('test'), $this->school, $rule,
                  new TaxiRule($cid, new \DateTimeImmutable('2021-02-01'), 3, 2),
                  (new AircraftRate($cid, $this->plane->getId(), null, 'charter', new \DateTimeImmutable('2026-01-01'), '2.00000'))->touchBy('test'),
                  (new InstructorRate($cid, null, new \DateTimeImmutable('2026-01-01'), '0.50000'))->touchBy('test'),
                  (new AccountBilling($this->pilot->getId(), $cid))->setDiscountPct('10.00')] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();

        $conn = $this->em->getConnection();
        $conn->insert('FRes_airfield', ['airfield' => 'Worms', 'kennung' => 'EDFV']);
        $conn->insert('FRes_booking', ['clientid' => $cid, 'aircraftID' => $this->plane->getId(), 'itemstart' => '2026-11-10 10:00:00',
            'itemstop' => '2026-11-10 12:00:00', 'status' => '0', 'createdDate' => '2026-11-01 08:00:00',
            'owner_user_id' => $this->pilot->getId(), 'createdByUserID' => $this->pilot->getId(), 'flightinstructor' => $this->fi->getId()]);
        $this->booking = (int) $conn->lastInsertId();
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => '260001', 'doc_type' => 'R', 'invoice_date' => '2026-01-05',
            'account_id' => $this->pilot->getId(), 'net_total' => '1.00', 'gross_total' => '1.19', 'created_at' => '2026-01-05 00:00:00']);

        $this->loginAs($this->admin);
        // A: 50 Min. Block, 3 Landungen → Flugzeug 100,00 − 10 % = 90,00; Lehrer 25,00; Landegebühr 30,00 → netto 145,00, brutto 172,55
        $this->post('/web/abrechnung/flugbuch/speichern', ['flugzeug' => $this->plane->getId(), 'monat' => '2026-11', 'rows' => [[
            'id' => '', 'booking' => (string) $this->booking, 'date' => '2026-11-10', 'takeoff' => '0905', 'landing' => '0950',
            'dep' => 'EDFV', 'arr' => 'EDFV', 'landings' => '3', 'type' => (string) $this->school->getId(),
            'pilot' => (string) $this->pilot->getId(), 'instructor' => (string) $this->fi->getId(), 'invoice' => '', 'remark' => '']]]);
        $this->post('/web/abrechnung/flugbuch/pruefen', ['flugzeug' => $this->plane->getId(), 'monat' => '2026-11', 'aktion' => 'pruefen']);
        self::assertSame(Flight::STATUS_CHECKED, $this->flight()->getStatus());
    }

    /** Lauf: Seite zeigt den Kunden, Entwurf mit Positionen wie im Altsystem, Flug zugeordnet, danach rückgängig. */
    public function testRunAndUndo(): void
    {
        self::assertSame(200, $this->get('/web/abrechnung/lauf?stichtag=2026-11-30'));
        self::assertStringContainsString('Test, Pilot', $this->content());
        self::assertStringContainsString('172,55 €', $this->content());
        self::assertStringContainsString('Probebetrieb.', $this->content());
        self::assertMatchesRegularExpression('#class="fr-nav on" href="/web/abrechnung/lauf"#', $this->content(), 'Abrechnungslauf aktiv');
        self::assertDoesNotMatchRegularExpression('#class="fr-nav on" href="/web/abrechnung/stammdaten#', $this->content(), 'Stammdaten nicht aktiv');

        self::assertSame(302, $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]));
        $this->client->followRedirect();
        self::assertStringContainsString('1 Entwürfe mit 1 Flügen erstellt', $this->content());

        $conn = $this->em->getConnection();
        $inv  = $conn->fetchAssociative("SELECT * FROM fres_invoice WHERE source = 'flyres'");
        self::assertSame([null, 'entwurf', 'probe', '145.00', '172.55', (string) $this->pilot->getId()],
            [$inv['number'], $inv['status'], $inv['mode'], $inv['net_total'], $inv['gross_total'], (string) $inv['account_id']]);
        $lines = $conn->fetchAllAssociative('SELECT kind, text1, text2, quantity, unit, unit_price, discount_pct, net FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position', [$inv['id']]);
        self::assertSame(['F1', 'Flug EFLB(C172) von EDFV (09:05) nach', 'EDFV (09:50)  am 10.11.2026', '50.000', 'Min.', '2.00000', '10.00', '90.00'], array_values($lines[0]));
        self::assertSame(['FT', 'Fluglehrer: Lehrmann', null, '50.000', 'Min.', '0.50000', '0.00', '25.00'], array_values($lines[1]));
        self::assertSame(['LD', 'Landungen in Worms', null, '3.000', 'Ldg.', '10.00000', '0.00', '30.00'], array_values($lines[2]));
        self::assertSame((int) $inv['id'], $this->flight()->getInvoiceId());
        self::assertSame(Flight::STATUS_CHECKED, $this->flight()->getStatus(), 'Entwurf rechnet noch nicht ab');

        $this->get('/web/abrechnung/lauf?stichtag=2026-11-30');
        self::assertStringContainsString('Keine geprüften, noch offenen Flüge', $this->content());
        self::assertSame(200, $this->get('/web/abrechnung/rechnungen/' . $inv['id']));
        self::assertStringContainsString('Entwurf aus FlyRes', $this->content());
        $this->get('/web/abrechnung/rechnungen');
        self::assertStringNotContainsString('/web/abrechnung/rechnungen/' . $inv['id'] . '"', $this->content(), 'Entwürfe nicht im Belegarchiv');

        self::assertSame(302, $this->post('/web/abrechnung/lauf/' . $inv['run_id'] . '/rueckgaengig'));
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE source = 'flyres'"));
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_billing_run'));
        self::assertNull($this->flight()->getInvoiceId());
        self::assertSame(1, (int) $conn->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE number = '260001'"), 'Altbeleg bleibt');
    }

    /** Probebetrieb zurücksetzen: auch abgeschlossene Probe-Belege weg, Flüge wieder geprüft; echte bleiben und blockieren „Rückgängig". */
    public function testResetProbeAndRealProtection(): void
    {
        $drafts = static::getContainer()->get(InvoiceDrafts::class);
        $cid    = $this->tenant->getId();
        $conn   = $this->em->getConnection();
        $drafts->createRun($cid, 'probe', new \DateTimeImmutable('2026-11-30'), [$this->pilot->getId()], 'test');
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        // Abschluss simulieren (kommt in Schritt 3): Nummer, Status, Flug abgerechnet, Probe-Zähler
        $conn->executeStatement("UPDATE fres_invoice SET status = 'abgeschlossen', number = 'P-260001' WHERE id = ?", [$id]);
        $conn->executeStatement("UPDATE fres_flight SET status = 'abgerechnet' WHERE invoice_id = ?", [$id]);
        $conn->insert('fres_invoice_counter', ['clientid' => $cid, 'mode' => 'probe', 'year' => 2026, 'last_no' => 1]);

        self::assertSame(302, $this->post('/web/abrechnung/probe/zuruecksetzen'));
        $this->client->followRedirect();
        self::assertStringContainsString('1 Probe-Belege entfernt', $this->content());
        self::assertSame([Flight::STATUS_CHECKED, null], [$this->flight()->getStatus(), $this->flight()->getInvoiceId()]);
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice_counter'));
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice'), 'nur der Altbeleg bleibt');

        // Echter Lauf mit abgeschlossener Rechnung: Rückgängig verweigert, Zurücksetzen lässt ihn stehen
        $r = $drafts->createRun($cid, 'echt', new \DateTimeImmutable('2026-11-30'), [$this->pilot->getId()], 'test');
        $conn->executeStatement("UPDATE fres_invoice SET status = 'abgeschlossen', number = '260002' WHERE run_id = ?", [$r['run']]);
        self::assertFalse($drafts->undoRun($cid, $r['run'])['ok']);
        self::assertSame(0, $drafts->resetProbe($cid));
        self::assertFalse($drafts->deleteDraft($cid, (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE number = '260002'")));
        self::assertSame(2, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice'));
    }

    /** Fremder Mandant: kann Entwürfe nicht löschen, Läufe nicht rückgängig machen; Pilot ohne Recht bekommt 403. */
    public function testIsolationAndAccess(): void
    {
        $drafts = static::getContainer()->get(InvoiceDrafts::class);
        $r = $drafts->createRun($this->tenant->getId(), 'probe', new \DateTimeImmutable('2026-11-30'), [$this->pilot->getId()], 'test');
        $id = (int) $this->em->getConnection()->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        $other = $this->createTenant('Anderer')->getId();
        self::assertFalse($drafts->deleteDraft($other, $id));
        self::assertSame(0, $drafts->undoRun($other, $r['run'])['invoices']);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE source = 'flyres'"));

        $this->loginAs($this->pilot);
        self::assertSame(403, $this->get('/web/abrechnung/lauf'));
        self::assertSame(403, $this->post('/web/abrechnung/entwurf/' . $id . '/loeschen'));
    }

    // ------------------------------------------------------------------ Helfer

    /** Der Testflug, frisch aus der Datenbank. */
    private function flight(): Flight
    {
        $this->em->clear();

        return $this->em->getRepository(Flight::class)->findOneBy(['aircraftId' => $this->plane->getId(), 'isDeleted' => false]);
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
