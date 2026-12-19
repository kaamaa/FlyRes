<?php

namespace App\Tests\Integration\Billing;

use App\Billing\InvoiceDrafts;
use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\Article;
use App\Entity\Billing\ArticlePrice;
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
        // Vorauszahlung 1.000 € (Rabatt gibt es nur mit Guthaben)
        $conn->insert('fres_ledger_entry', ['clientid' => $cid, 'account_id' => $this->pilot->getId(), 'entry_date' => '2026-10-01',
            'kind' => 'zahlung', 'amount' => '1000.00', 'mode' => 'echt', 'created_at' => '2026-10-01 10:00:00']);
        $conn->insert('FRes_airfield', ['airfield' => 'Worms', 'kennung' => 'EDFV']);
        $conn->insert('FRes_booking', ['clientid' => $cid, 'aircraftID' => $this->plane->getId(), 'itemstart' => '2026-11-10 10:00:00',
            'itemstop' => '2026-11-10 12:00:00', 'status' => '0', 'createdDate' => '2026-11-01 08:00:00',
            'owner_user_id' => $this->pilot->getId(), 'createdByUserID' => $this->pilot->getId(), 'flightinstructor' => $this->fi->getId()]);
        $this->booking = (int) $conn->lastInsertId();
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => '260001', 'doc_type' => 'R', 'invoice_date' => '2026-01-05',
            'account_id' => $this->pilot->getId(), 'net_total' => '1.00', 'gross_total' => '1.19', 'created_at' => '2026-01-05 00:00:00']);

        $this->loginAs($this->admin);
        // A: 50 Min. Block, 3 Landungen → Flugzeug 100,00 − 10 % = 90,00; Lehrer 25,00 − 10 % = 22,50; Landegebühr 30,00 → netto 142,50, brutto 169,58
        $this->post('/web/abrechnung/flugbuch/speichern', ['flugzeug' => $this->plane->getId(), 'monat' => '2026-11', 'rows' => [[
            'id' => '', 'booking' => (string) $this->booking, 'date' => '2026-11-10', 'takeoff' => '0905', 'landing' => '0950',
            'dep' => 'EDFV', 'arr' => 'EDFV', 'landings' => '3', 'type' => (string) $this->school->getId(),
            'pilot' => (string) $this->pilot->getId(), 'instructor' => (string) $this->fi->getId(), 'invoice' => '', 'remark' => '']]]);
        $this->post('/web/abrechnung/flugbuch/pruefen', ['flugzeug' => $this->plane->getId(), 'monat' => '2026-11', 'aktion' => 'pruefen']);
        self::assertSame(Flight::STATUS_CHECKED, $this->flight()->getStatus());
    }

    /**
     * Preisgruppe „Fluglehrer": gilt automatisch für Fluglehrer ohne eigene Preisgruppe (Charter 1,00 statt 2,00 €/Min.),
     * nicht für normale Piloten; eine ausdrücklich zugeordnete andere Gruppe hat Vorrang; inaktiv = Standardpreis.
     */
    public function testInstructorPriceGroup(): void
    {
        $cid   = $this->tenant->getId();
        $group = new \App\Entity\Billing\PriceGroup($cid, \App\Entity\Billing\PriceGroup::INSTRUCTORS);
        $other = new \App\Entity\Billing\PriceGroup($cid, 'Verein');
        $this->em->persist($group);
        $this->em->persist($other);
        $this->em->flush();
        foreach ([[$group, '1.00000'], [$other, '1.50000']] as [$g, $p]) {
            $this->em->persist((new AircraftRate($cid, $this->plane->getId(), $g, 'charter', new \DateTimeImmutable('2025-05-24'), $p))->touchBy('test'));
        }
        $this->em->flush();
        // Preisberechnung ohne gemerkte Entities (der Container kann nach Requests ein eigenes EntityManager-Exemplar haben)
        $calc = function (int $account): array {
            static::getContainer()->get('doctrine')->getManager()->clear();
            $f = $this->flight()->setPilotAccountId($account)->setInstructorAccountId(null);

            return static::getContainer()->get(\App\Billing\FlightCost::class)->forFlights($this->tenant->getId(), [$f], [$f->getFlightTypeId() => 'charter'], true)[0];
        };
        $cost = function (int $account): float {
            static::getContainer()->get('doctrine')->getManager()->clear();
            $f = $this->flight()->setPilotAccountId($account)->setInstructorAccountId(null);
            $kinds = [$f->getFlightTypeId() => 'charter'];

            return static::getContainer()->get(\App\Billing\FlightCost::class)->forFlights($this->tenant->getId(), [$f], $kinds, true)[0]['aircraft']['net'];
        };
        self::assertSame(50.0, $cost($this->fi->getId()), 'Fluglehrer: 50 Min. × 1,00');
        $this->em->persist((new AccountBilling($this->fi->getId(), $cid))->setDiscountPct('5.00'));
        $this->em->flush();
        $disc = $calc($this->fi->getId());
        self::assertSame([50.0, null], [$disc['aircraft']['net'], $disc['discount']], 'Fluglehrer-Preis statt Kundenrabatt, nicht beides');
        $this->em->getConnection()->executeStatement('DELETE FROM fres_account_billing WHERE account_id = ?', [$this->fi->getId()]);
        $this->em->clear();
        self::assertSame(-10.0, $calc($this->pilot->getId())['discount']['aircraft'], 'Pilot zum Standardpreis: Rabatt 10 % bleibt');
        self::assertSame(100.0, $cost($this->pilot->getId()), 'Pilot: Standardpreis');

        $this->em->persist((new AccountBilling($this->fi->getId(), $cid))->setPriceGroup($this->em->find(\App\Entity\Billing\PriceGroup::class, $other->getId())));
        $this->em->flush();
        self::assertSame(75.0, $cost($this->fi->getId()), 'eigene Gruppe hat Vorrang');

        $this->em->getConnection()->executeStatement('DELETE FROM fres_account_billing WHERE account_id = ?', [$this->fi->getId()]);
        $this->em->getConnection()->executeStatement('UPDATE fres_price_group SET active = 0 WHERE id = ?', [$group->getId()]);
        self::assertSame(100.0, $cost($this->fi->getId()), 'Gruppe inaktiv → Standardpreis');
    }

    /** Lauf: Seite zeigt den Kunden, Entwurf mit Positionen wie im Altsystem, Flug zugeordnet, danach rückgängig. */
    public function testRunAndUndo(): void
    {
        self::assertSame(200, $this->get('/web/abrechnung/lauf?stichtag=2026-11-30'));
        self::assertStringContainsString('Test, Pilot', $this->content());
        self::assertStringContainsString('169,58 €', $this->content());
        self::assertStringContainsString('Probebetrieb.', $this->content());
        self::assertMatchesRegularExpression('#class="fr-nav on" href="/web/abrechnung/monat"#', $this->content(), 'Monatsabrechnung aktiv');
        self::assertDoesNotMatchRegularExpression('#class="fr-nav on" href="/web/abrechnung/stammdaten#', $this->content(), 'Stammdaten nicht aktiv');

        self::assertSame(302, $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]));
        $this->client->followRedirect();
        self::assertStringContainsString('1 Entwürfe mit 1 Flügen erstellt', $this->content());

        $conn = $this->em->getConnection();
        $inv  = $conn->fetchAssociative("SELECT * FROM fres_invoice WHERE source = 'flyres'");
        self::assertSame([null, 'entwurf', 'probe', '142.50', '169.58', (string) $this->pilot->getId()],
            [$inv['number'], $inv['status'], $inv['mode'], $inv['net_total'], $inv['gross_total'], (string) $inv['account_id']]);
        $lines = $conn->fetchAllAssociative('SELECT kind, text1, text2, quantity, unit, unit_price, discount_pct, net FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position', [$inv['id']]);
        self::assertSame(['F1', 'Flug EFLB(C172) von EDFV (09:05) nach', 'EDFV (09:50)  am 10.11.2026', '50.000', 'Min.', '2.00000', '10.00', '90.00'], array_values($lines[0]));
        self::assertSame(['FT', 'Fluglehrer: Lehrmann', null, '50.000', 'Min.', '0.50000', '10.00', '22.50'], array_values($lines[1]));
        self::assertSame(['LD', 'Landungen in Worms', null, '3.000', 'Ldg.', '10.00000', '0.00', '30.00'], array_values($lines[2]));
        self::assertSame((int) $inv['id'], $this->flight()->getInvoiceId());
        self::assertSame(Flight::STATUS_CHECKED, $this->flight()->getStatus(), 'Entwurf rechnet noch nicht ab');

        $this->get('/web/abrechnung/lauf?stichtag=2026-11-30');
        self::assertStringContainsString('Keine geprüften, noch offenen Flüge', $this->content());
        self::assertSame(200, $this->get('/web/abrechnung/rechnungen/' . $inv['id']));
        self::assertStringContainsString('Entwurf aus FlyRes', $this->content());
        $this->get('/web/abrechnung/rechnungen');
        self::assertStringNotContainsString('<td><a href="/web/abrechnung/rechnungen/' . $inv['id'] . '"', $this->content(), 'Entwürfe nicht in der Liste des Belegarchivs (nur als geöffneter Reiter)');

        self::assertSame(302, $this->post('/web/abrechnung/lauf/' . $inv['run_id'] . '/rueckgaengig'));
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE source = 'flyres'"));
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM fres_ledger_entry WHERE kind <> 'zahlung'"));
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

    /** Abschließen im Probebetrieb: P-Nummer, Flug abgerechnet, PDF mit eingebetteter XML und XML im Ordner probe/, Mail nur an die Test-Adresse. */
    public function testCloseProbeAndReset(): void
    {
        $conn = $this->em->getConnection();
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");

        // Ohne Absenderdaten: kein Abschluss, Hinweis auf der Laufseite
        $this->get('/web/abrechnung/lauf');
        self::assertStringContainsString('Zum Abschließen fehlen in den Einstellungen noch', $this->content());
        $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen');
        $this->client->followRedirect();
        self::assertStringContainsString('In den Einstellungen fehlt noch: Name, Straße', $this->content());

        $this->completeSettings();
        self::assertSame(200, $this->get('/web/abrechnung/rechnungen/' . $id . '/vorschau'));
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        // Noch nicht kontrolliert → kein Abschluss; dann kontrollieren
        $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen');
        $this->client->followRedirect();
        self::assertStringContainsString('noch nicht kontrolliert', $this->content());
        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);

        // Anschrift des Kunden fehlt noch → Meldung; dann ergänzen
        $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen');
        $this->client->followRedirect();
        self::assertStringContainsString('Beim Kunden fehlt die Anschrift', $this->content());
        $conn->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Hauptstr. 1', '67547', 'Worms', $this->pilot->getId()]);

        self::assertSame(302, $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen'));
        self::assertEmailCount(0);   // Abschließen verschickt nichts – das macht der Versand

        $inv = $conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ?', [$id]);
        self::assertSame(['P-' . date('y') . '0001', 'abgeschlossen', 'probe', 'Worms'], [$inv['number'], $inv['status'], $inv['mode'], $inv['city']]);
        self::assertStringStartsWith('probe/' . $this->tenant->getId() . '/' . date('Y') . '/RP-', $inv['pdf_path']);
        self::assertSame(Flight::STATUS_BILLED, $this->flight()->getStatus());
        // Kundenkonto: Probe-Buchung −169,58 (zählt nicht)
        self::assertSame(['-169.58', 'probe', 'rechnung'], array_values($conn->fetchAssociative('SELECT amount, mode, kind FROM fres_ledger_entry WHERE invoice_id = ?', [$id])));
        $pdf = stream_get_contents(static::getContainer()->get(\App\Billing\InvoiceArchive::class)->readStream($inv['pdf_path']));
        self::assertStringStartsWith('%PDF', $pdf);
        self::assertStringContainsString('xrechnung.xml', $pdf, 'E-Rechnung eingebettet');
        $xml = stream_get_contents(static::getContainer()->get(\App\Billing\InvoiceArchive::class)->readStream($inv['xml_path']));
        self::assertStringContainsString('xrechnung_3.0', $xml);
        self::assertStringContainsString('<ram:ChargeAmount>2.00000</ram:ChargeAmount>', $xml);
        self::assertStringContainsString('<ram:GrandTotalAmount>169.58</ram:GrandTotalAmount>', $xml);

        // Probe-Dateien zählen nicht zum Archiv
        $check = static::getContainer()->get(\App\Billing\InvoiceArchiveCheck::class)->run();
        self::assertSame([[], []], [$check['problems'], $check['unknown']]);

        // In der Belegliste mit Kennzeichen, Ansicht mit PDF-Link
        $this->get('/web/abrechnung/rechnungen');
        self::assertStringContainsString('P-' . date('y') . '0001', $this->content());
        self::assertStringContainsString('Probebetrieb – gilt nicht', $this->content());
        self::assertSame(200, $this->get('/web/abrechnung/rechnungen/' . $id . '/pdf'));

        // Zurücksetzen: Beleg, Dateien, Zähler weg; Flug wieder geprüft und frei
        $this->post('/web/abrechnung/probe/zuruecksetzen');
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE source = 'flyres'"));
        self::assertSame([Flight::STATUS_CHECKED, null], [$this->flight()->getStatus(), $this->flight()->getInvoiceId()]);
        $files = array_keys(static::getContainer()->get(\App\Billing\InvoiceArchive::class)->listFiles());
        self::assertSame([], array_values(array_filter($files, static fn ($p) => str_starts_with($p, 'probe/'))));
    }

    /** Storno einer abgeschlossenen Rechnung: Stornobeleg, Gegenbuchung, Flug wieder frei, Korrektur-Entwurf; Lauf-Rückgabe nimmt das Storno mit. */
    public function testCancelInvoice(): void
    {
        $conn = $this->em->getConnection();
        $this->completeSettings();
        $conn->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Hauptstr. 1', '67547', 'Worms', $this->pilot->getId()]);
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        $runId = (int) $conn->fetchOne('SELECT run_id FROM fres_invoice WHERE id = ?', [$id]);
        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);
        $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen');
        $number = $conn->fetchOne('SELECT number FROM fres_invoice WHERE id = ?', [$id]);

        $this->get('/web/abrechnung/rechnungen/' . $id);
        self::assertStringContainsString('Stornieren …', $this->content());
        // ohne Grund nicht
        $this->post('/web/abrechnung/rechnungen/' . $id . '/stornieren', ['grund' => ' ']);
        $this->client->followRedirect();
        self::assertStringContainsString('Bitte gib einen Grund', $this->content());

        $this->post('/web/abrechnung/rechnungen/' . $id . '/stornieren', ['grund' => 'falscher Preis', 'neu' => '1']);
        $st = $conn->fetchAssociative("SELECT * FROM fres_invoice WHERE doc_type = 'T'");
        self::assertSame(['abgeschlossen', 'probe', $number, '-169.58', 'P-' . date('y') . '0002', 'Storno-Grund: falscher Preis'],
            [$st['status'], $st['mode'], $st['cancels_number'], $st['gross_total'], $st['number'], $st['title']]);
        self::assertSame((int) $st['id'], (int) $conn->fetchOne('SELECT cancelled_by_id FROM fres_invoice WHERE id = ?', [$id]));
        self::assertSame(
            $conn->fetchFirstColumn('SELECT net FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position', [$id]),
            $conn->fetchFirstColumn('SELECT net FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position', [$st['id']]), 'Positionen wie die Rechnung (positiv)');
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice_line WHERE invoice_id = ? AND flight_id IS NOT NULL', [$st['id']]));
        self::assertSame(['169.58', 'probe'], array_values($conn->fetchAssociative('SELECT amount, mode FROM fres_ledger_entry WHERE invoice_id = ?', [$st['id']])));
        self::assertSame('169.58', number_format((float) $st['balance_after'] - (float) $st['balance_before'], 2, '.', ''), 'Kontostand steigt um den Storno-Betrag');
        $xml = stream_get_contents(static::getContainer()->get(\App\Billing\InvoiceArchive::class)->readStream($st['xml_path']));
        self::assertStringContainsString('<ram:TypeCode>381</ram:TypeCode>', $xml);
        self::assertStringContainsString('<ram:IssuerAssignedID>' . $number . '</ram:IssuerAssignedID>', $xml);
        self::assertStringContainsString('<ram:GrandTotalAmount>169.58</ram:GrandTotalAmount>', $xml);

        // Korrektur-Entwurf mit denselben Positionen, der Flug hängt daran (geprüft, nicht abgerechnet)
        $draft = $conn->fetchAssociative("SELECT * FROM fres_invoice WHERE doc_type = 'R' AND status = 'entwurf'");
        self::assertSame('/web/abrechnung/rechnungen/' . $draft['id'], $this->client->getResponse()->headers->get('Location'));
        self::assertSame(['169.58', 'Korrektur zu Rechnung ' . $number, null], [$draft['gross_total'], $draft['subject'], $draft['run_id']]);
        self::assertSame([Flight::STATUS_CHECKED, (int) $draft['id']], [$this->flight()->getStatus(), $this->flight()->getInvoiceId()]);

        // zweites Storno geht nicht; Storno selbst nicht stornierbar
        $this->post('/web/abrechnung/rechnungen/' . $id . '/stornieren', ['grund' => 'nochmal']);
        $this->client->followRedirect();
        self::assertStringContainsString('schon storniert', $this->content());
        $this->get('/web/abrechnung/rechnungen/' . $st['id']);
        self::assertStringNotContainsString('Stornieren …', $this->content());
        self::assertStringContainsString('Hebt ', $this->content());

        // Lauf rückgängig: Rechnung und ihr Probe-Storno sind weg, der Korrektur-Entwurf bleibt
        $this->post('/web/abrechnung/lauf/' . $runId . '/rueckgaengig');
        self::assertSame([(int) $draft['id']], array_map('intval', $conn->fetchFirstColumn("SELECT id FROM fres_invoice WHERE source = 'flyres'")));
    }

    /** Freie Gutschrift: Positionen positiv, Summe negativ, Buchung als Guthaben; Speichern übernimmt die Zeile „neue Position" mit. */
    public function testCreditNoteAndSaveTakesNewLine(): void
    {
        $conn = $this->em->getConnection();
        $this->completeSettings();
        $conn->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Hauptstr. 1', '67547', 'Worms', $this->pilot->getId()]);
        $this->post('/web/abrechnung/rechnungen/neu', ['konto' => $this->pilot->getId(), 'art' => 'G']);
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres' AND doc_type = 'G'");
        self::assertGreaterThan(0, $id);

        // Speichern (automatisch, wie vor der Vorschau) nimmt die ausgefüllte neue Zeile mit; leere Vorbelegung zählt nicht
        $neu = ['text1' => 'Erstattung Landegebühr', 'text2' => '', 'date' => '', 'qty' => '1', 'unit' => 'Stk.', 'price' => '100', 'discount' => '0', 'vat' => '19', 'article' => ''];
        $this->client->request('POST', '/web/abrechnung/entwurf/' . $id . '/positionen', ['neu' => $neu], [], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_X_FR_AUTOSAVE' => '1']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(['ok' => true, 'errors' => []], json_decode($this->content(), true));
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', ['neu' => ['text1' => '', 'price' => '', 'qty' => '1', 'unit' => 'Stück', 'vat' => '19', 'article' => '']]);
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice_line WHERE invoice_id = ?', [$id]));
        self::assertSame(['-100.00', '-119.00'], array_values($conn->fetchAssociative('SELECT net_total, gross_total FROM fres_invoice WHERE id = ?', [$id])));
        $this->get('/web/abrechnung/rechnungen/' . $id);
        self::assertStringNotContainsString('0 € oder', $this->content());

        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);
        $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen');
        self::assertSame(['abgeschlossen', '119.00'], array_values($conn->fetchAssociative(
            'SELECT i.status, l.amount FROM fres_invoice i JOIN fres_ledger_entry l ON l.invoice_id = i.id WHERE i.id = ?', [$id])));
        $xml = stream_get_contents(static::getContainer()->get(\App\Billing\InvoiceArchive::class)->readStream(
            $conn->fetchOne('SELECT xml_path FROM fres_invoice WHERE id = ?', [$id])));
        self::assertStringContainsString('<ram:TypeCode>381</ram:TypeCode>', $xml);
        // Gutschriften lassen sich nicht stornieren
        $this->get('/web/abrechnung/rechnungen/' . $id);
        self::assertStringNotContainsString('Stornieren …', $this->content());
    }

    /** Versand: Abschließen verschickt nichts; Probe-Mails nur an die Test-Adresse; Papier-Kunden abhaken; einzeln an andere Adresse. */
    public function testDispatch(): void
    {
        $conn = $this->em->getConnection();
        $this->completeSettings();
        $conn->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Hauptstr. 1', '67547', 'Worms', $this->pilot->getId()]);
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);
        $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen');
        self::assertEmailCount(0);
        $number = $conn->fetchOne('SELECT number FROM fres_invoice WHERE id = ?', [$id]);

        // Versandseite: per Mail offen, mit Kundenadresse; Belegansicht nennt den vorgesehenen Weg
        self::assertSame(200, $this->get('/web/abrechnung/versand'));
        self::assertStringContainsString('Per Mail – offen (1)', $this->content());
        self::assertStringContainsString('pilot@example.com', $this->content());
        self::assertStringContainsString('Probebetrieb:', $this->content());
        $this->get('/web/abrechnung/rechnungen/' . $id);
        self::assertStringContainsString('Noch nicht versendet.', $this->content());

        // Probe: Mail geht an die Test-Adresse, mit PDF und XML; Beleg gilt als versendet
        $this->post('/web/abrechnung/versand/mails');
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertSame(['test@example.com'], array_map(fn ($a) => $a->getAddress(), $mail->getTo()));
        self::assertSame('[PROBE] Rechnung ' . $number . ' – Testverein e. V.', $mail->getSubject());
        self::assertStringContainsString('ginge diese Mail an: pilot@example.com', $mail->getTextBody());
        self::assertStringContainsString('über 169,58 €', $mail->getTextBody());
        $html = $mail->getHtmlBody();
        self::assertStringContainsString('<p style="margin:0 0 1em;">Guten Tag Pilot', $html);
        self::assertStringContainsString('Viele Grüße<br>' . "\n" . 'Testverein e. V.</p>', $html, 'Gruß und Absender in einem Absatz');
        self::assertStringContainsString('ginge diese Mail an: pilot@example.com', $html);
        self::assertStringNotContainsString("Buchhaltung –\n", $mail->getTextBody(), 'kein harter Umbruch im Satz');
        self::assertSame(['R' . $number . '.pdf', 'R' . $number . '.xml'], array_map(fn ($p) => $p->getFilename(), $mail->getAttachments()));
        self::assertSame(['mail', 'pilot@example.com'], array_values($conn->fetchAssociative('SELECT sent_channel, sent_to FROM fres_invoice WHERE id = ?', [$id])));
        $this->get('/web/abrechnung/versand');
        self::assertStringContainsString('Per Mail – offen (0)', $this->content());
        self::assertStringContainsString('Mail an pilot@example.com', $this->content());

        // Erneut senden an andere Adresse, eigener Betreff und Text mit Platzhaltern
        $this->em->clear();
        $s = $this->em->find(ClientBilling::class, $this->tenant->getId());
        $s->setMailTemplate('Ihre {art} {nummer}', "Hallo {name}, fällig am {faellig}. <b>Danke</b>", 'buero@example.com');
        $this->em->flush();
        $this->post('/web/abrechnung/rechnungen/' . $id . '/senden', ['an' => 'kasse@example.com', 'zurueck' => 'beleg']);
        $mail = self::getMailerMessage();
        self::assertSame('[PROBE] Ihre Rechnung ' . $number, $mail->getSubject());
        self::assertSame([], $mail->getBcc(), 'Im Probebetrieb keine Kopie ans Büro');
        self::assertStringContainsString('Hallo Pilot', $mail->getTextBody());
        self::assertStringContainsString('&lt;b&gt;Danke&lt;/b&gt;', $mail->getHtmlBody(), 'Text aus den Einstellungen wird maskiert');
        self::assertSame('kasse@example.com', $conn->fetchOne('SELECT sent_to FROM fres_invoice WHERE id = ?', [$id]));
        // ungültige Adresse
        $this->post('/web/abrechnung/rechnungen/' . $id . '/senden', ['an' => 'kaputt', 'zurueck' => 'beleg']);
        $this->client->followRedirect();
        self::assertStringContainsString('Die Mail-Adresse ist ungültig', $this->content());

        // Papier-Kunde: steht bei „per Post", wird abgehakt
        $conn->executeStatement('UPDATE fres_invoice SET sent_at = NULL, sent_channel = NULL, sent_to = NULL WHERE id = ?', [$id]);
        $conn->executeStatement('UPDATE fres_account_billing SET invoice_by_mail = 0 WHERE account_id = ?', [$this->pilot->getId()]);
        $this->get('/web/abrechnung/versand');
        self::assertStringContainsString('Per Post – offen (1)', $this->content());
        self::assertStringContainsString('Kunde bekommt die Rechnung auf Papier', $this->content());
        $this->post('/web/abrechnung/versand/mails');
        self::assertEmailCount(0, 'Papier-Belege gehen nicht per Mail');
        // Sammeldruck: alle Papier-Belege als ein PDF (archiviertes PDF unverändert übernommen), hakt nichts ab
        self::assertSame(200, $this->get('/web/abrechnung/versand/drucken'));
        self::assertStringStartsWith('%PDF', $this->client->getInternalResponse()->getContent());
        self::assertSame('0', $this->client->getResponse()->headers->get('X-FlyRes-Skipped'));
        self::assertNull($conn->fetchOne('SELECT sent_channel FROM fres_invoice WHERE id = ?', [$id]), 'Drucken hakt nicht ab');
        $this->post('/web/abrechnung/versand/post', ['ids' => [$id]]);
        self::assertSame('post', $conn->fetchOne('SELECT sent_channel FROM fres_invoice WHERE id = ?', [$id]));

        // Fremder Mandant: sein Beleg lässt sich nicht verschicken
        $this->loginAs($this->createUser($other = $this->createTenant('Andere'), 'fremdadmin', ['ROLE_SYSTEM_ADMIN']));
        $this->em->persist((new ClientBilling($other->getId()))->setEnabled(true)->setTestMail('x@example.com')->touchBy('test'));
        $this->em->flush();
        $this->post('/web/abrechnung/rechnungen/' . $id . '/senden', ['an' => 'a@example.com']);
        self::assertEmailCount(0);
    }

    /** Shop: Verkäufe erfassen/ändern/löschen; Lauf nimmt offene bis zum Stichtag mit; Position löschen bzw. Lauf rückgängig gibt sie frei. */
    public function testShop(): void
    {
        $conn = $this->em->getConnection();
        $cid = $this->tenant->getId();
        $acc = $this->pilot->getId();
        $oil = (new Article($cid, 'ÖL', 'Motoröl'))->setUnit('Liter')->setGroupName('Werkstatt');
        $this->em->persist($oil);
        $this->em->persist(new ArticlePrice($oil, null, new \DateTimeImmutable('2020-01-01'), '15.00000', '19.00'));
        $this->em->flush();

        self::assertSame(200, $this->get('/web/abrechnung/shop?q=pilot'));
        self::assertStringContainsString('Verkauf erfassen', $this->content());
        self::assertSame(200, $this->get('/web/abrechnung/shop/' . $acc));
        self::assertStringContainsString('Motoröl – 17,85 € brutto / Liter', $this->content());

        $save = fn (array $v, ?int $id = null) => $this->post('/web/abrechnung/shop/' . $acc . '/speichern',
            ['v' => $v + ['text1' => '', 'text2' => '', 'qty' => '', 'unit' => '', 'price' => '', 'discount' => '0', 'vat' => '', 'article' => '']] + ($id ? ['id' => $id] : []));
        $save(['article' => (string) $oil->getId(), 'qty' => '2', 'date' => '2026-11-15']);
        $save(['text1' => 'Karte EDFV', 'qty' => '1', 'unit' => 'Stk.', 'price' => '10', 'vat' => '7', 'date' => '2026-11-20']);
        $save(['text1' => 'Sonnenbrille', 'qty' => '1', 'unit' => 'Stk.', 'price' => '20', 'vat' => '19', 'date' => '2026-12-05']);
        $save(['text1' => 'nur Text', 'date' => '2026-11-20']);
        $this->client->followRedirect();
        self::assertStringContainsString('Bitte gib Menge, Einzelpreis und MwSt an.', $this->content());
        $items = $conn->fetchAllAssociative('SELECT id, article_id, text1, unit, quantity, unit_price, vat_rate, net FROM fres_account_item WHERE account_id = ? ORDER BY id', [$acc]);
        self::assertCount(3, $items);
        self::assertSame([(string) $oil->getId(), 'Motoröl', 'Liter', '2.000', '15.00000', '19.00', '30.00'], array_slice(array_values(array_map('strval', $items[0])), 1));
        [$oilId, $mapId, $glassId] = array_map(fn ($i) => (int) $i['id'], $items);

        // ändern und löschen (nur offene)
        $save(['text1' => 'Karte EDFV', 'qty' => '1', 'unit' => 'Stk.', 'price' => '12', 'vat' => '7', 'date' => '2026-11-20'], $mapId);
        self::assertSame('12.00', $conn->fetchOne('SELECT net FROM fres_account_item WHERE id = ?', [$mapId]));
        $this->get('/web/abrechnung/shop/' . $acc . '?bearbeiten=' . $oilId);
        self::assertStringContainsString("sel.value = '" . $oil->getId() . "'", $this->content(), 'bisheriger Artikel vorgewählt');
        $this->post('/web/abrechnung/shop/' . $acc . '/' . $glassId . '/loeschen');
        self::assertSame('1', (string) $conn->fetchOne('SELECT is_deleted FROM fres_account_item WHERE id = ?', [$glassId]));
        $this->get('/web/abrechnung/shop');
        self::assertStringContainsString('Offene Verkäufe (2)', $this->content());

        // fremder Kunde → 404
        $other = $this->createUser($this->createTenant('Andere'), 'fremd');
        self::assertSame(404, $this->get('/web/abrechnung/shop/' . $other->getId()));

        // zweiter Kunde nur mit Shop-Verkauf
        $buyer = $this->createUser($this->tenant, 'kaeufer');
        $this->em->persist(new AccountBilling($buyer->getId(), $cid));
        $this->em->flush();
        $this->post('/web/abrechnung/shop/' . $buyer->getId() . '/speichern', ['v' => ['article' => (string) $oil->getId(), 'qty' => '1', 'date' => '2026-11-02',
            'text1' => '', 'text2' => '', 'unit' => '', 'price' => '', 'discount' => '0', 'vat' => '']]);

        // Lauf bis 30.11.: Flug + Öl + Karte beim Piloten, Öl beim Käufer (nur Shop)
        $this->get('/web/abrechnung/lauf?stichtag=2026-11-30');
        self::assertStringContainsString('value="' . $buyer->getId() . '" checked', $this->content());
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$acc, $buyer->getId()]]);
        $inv = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres' AND account_id = ?", [$acc]);
        $shopLines = $conn->fetchAllAssociative('SELECT kind, text1, net, account_item_id, article_id FROM fres_invoice_line WHERE invoice_id = ? AND account_item_id IS NOT NULL ORDER BY position', [$inv]);
        self::assertSame([['AT', 'Motoröl', '30.00', (string) $oilId, (string) $oil->getId()], ['MA', 'Karte EDFV', '12.00', (string) $mapId, null]],
            array_map(fn ($l) => array_map(fn ($v) => $v === null ? null : (string) $v, array_values($l)), $shopLines));
        self::assertSame('218.12', $conn->fetchOne('SELECT gross_total FROM fres_invoice WHERE id = ?', [$inv]), '(142,50 + 30) × 1,19 + 12 × 1,07');
        self::assertSame([$inv, $inv], array_map('intval', $conn->fetchFirstColumn('SELECT invoice_id FROM fres_account_item WHERE id IN (?, ?) ORDER BY id', [$oilId, $mapId])));
        $buyerInv = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres' AND account_id = ?", [$buyer->getId()]);
        self::assertSame(['17.85'], $conn->fetchFirstColumn('SELECT gross_total FROM fres_invoice WHERE id = ?', [$buyerInv]));

        // abgerechnet: nicht mehr änderbar; Kundenseite zeigt ihn unter „Zuletzt abgerechnet"
        $save(['text1' => 'Karte EDFV', 'qty' => '1', 'unit' => 'Stk.', 'price' => '1', 'vat' => '7', 'date' => '2026-11-20'], $mapId);
        $this->client->followRedirect();
        self::assertStringContainsString('nicht mehr offen', $this->content());
        self::assertStringContainsString('Zuletzt abgerechnet', $this->content());

        // Position im Entwurf löschen → Verkauf wieder offen
        $lid = (int) $conn->fetchOne('SELECT id FROM fres_invoice_line WHERE invoice_id = ? AND account_item_id = ?', [$inv, $mapId]);
        $this->post('/web/abrechnung/entwurf/' . $inv . '/position/' . $lid . '/loeschen');
        self::assertNull($conn->fetchOne('SELECT invoice_id FROM fres_account_item WHERE id = ?', [$mapId]));

        // Storno der Käufer-Rechnung: mit Korrektur-Entwurf wandert der Verkauf mit, ohne wird er wieder offen
        $this->completeSettings();
        $conn->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Weg 2', '67547', 'Worms', $buyer->getId()]);
        $this->post('/web/abrechnung/entwurf/' . $buyerInv . '/kontrolle', ['kontrolliert' => '1']);
        $this->post('/web/abrechnung/entwurf/' . $buyerInv . '/abschliessen');
        $this->post('/web/abrechnung/rechnungen/' . $buyerInv . '/stornieren', ['grund' => 'falscher Kunde', 'neu' => '1']);
        $fix = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE account_id = ? AND status = 'entwurf'", [$buyer->getId()]);
        $buyerItem = (int) $conn->fetchOne('SELECT id FROM fres_account_item WHERE account_id = ?', [$buyer->getId()]);
        self::assertSame($fix, (int) $conn->fetchOne('SELECT invoice_id FROM fres_account_item WHERE id = ?', [$buyerItem]));
        self::assertSame($buyerItem, (int) $conn->fetchOne('SELECT account_item_id FROM fres_invoice_line WHERE invoice_id = ?', [$fix]));
        $this->post('/web/abrechnung/entwurf/' . $fix . '/loeschen');
        self::assertNull($conn->fetchOne('SELECT invoice_id FROM fres_account_item WHERE id = ?', [$buyerItem]), 'Entwurf gelöscht → Verkauf offen');

        // Lauf rückgängig → alle Verkäufe wieder offen
        $runId = (int) $conn->fetchOne('SELECT run_id FROM fres_invoice WHERE id = ?', [$inv]);
        $this->post('/web/abrechnung/lauf/' . $runId . '/rueckgaengig');
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_account_item WHERE invoice_id IS NOT NULL'));
    }

    /**
     * Sonderpreise: Regel aus Kunde, Flugzeug, €/h brutto und gültig ab; ersetzt den Flugzeugpreis auch bei Schulung
     * (Lehrer extra), spätere Regel greift erst ab ihrem Tag, doppelte Regel am selben Tag abgelehnt, Löschen → Normalpreis.
     */
    public function testSpecialRates(): void
    {
        $conn = $this->em->getConnection();
        self::assertSame(200, $this->get('/web/abrechnung/stammdaten/flugzeuge?neu=1&fuer=kunden'));
        self::assertStringContainsString('Einzelne Kunden (Sonderpreis)', $this->content());

        // ohne Kunde → Meldung, nichts angelegt
        self::assertSame(200, $this->post('/web/abrechnung/sonderpreis/speichern', ['aircraft_id' => $this->plane->getId(), 'price_per_hour' => '59,50', 'valid_from' => '2026-11-01']));
        self::assertStringContainsString('mindestens einen Kunden', $this->content());
        $rule = ['aircraft_id' => $this->plane->getId(), 'price_per_hour' => '59,50', 'valid_from' => '2026-11-01', 'accounts' => [$this->pilot->getId()]];
        self::assertSame(302, $this->post('/web/abrechnung/sonderpreis/speichern', $rule));
        self::assertSame('0.83333', $conn->fetchOne('SELECT price_per_min FROM fres_special_rate'), '59,50 €/h brutto = 0,83333 €/Min netto');
        self::assertSame(200, $this->post('/web/abrechnung/sonderpreis/speichern', $rule));
        self::assertStringContainsString('schon einen Sonderpreis', $this->content());
        // spätere Regel (ab Dezember) gilt nicht für den Novemberflug
        self::assertSame(302, $this->post('/web/abrechnung/sonderpreis/speichern', ['valid_from' => '2026-12-01', 'price_per_hour' => '10'] + $rule));
        // Sonderpreis steht beim Flugzeug in derselben Tabelle wie die anderen Preise, mit Normalpreis zur Info
        $this->get('/web/abrechnung/stammdaten/flugzeuge');
        self::assertStringContainsString('59,50', $this->content());
        self::assertStringContainsString('normal 142,80 €/h', $this->content());
        self::assertStringContainsString('Pilot Test', $this->content());
        // Auswahl „Kunden mit Sonderpreis“ bietet nur Kunden mit Sonderpreis an (mit Flugzeug)
        preg_match('~Sonderpreise von.*?</select>~s', $this->content(), $sel);
        self::assertStringContainsString('kunde=' . $this->pilot->getId(), $sel[0]);
        self::assertStringContainsString($this->plane->getKennung(), $sel[0]);
        self::assertSame(1, substr_count($sel[0], 'kunde='), 'nur der eine Kunde mit Sonderpreis');
        // Filter: nur die Sonderpreise dieses Kunden, nicht der Normalpreis
        $this->get('/web/abrechnung/stammdaten/flugzeuge?kunde=' . $this->pilot->getId());
        self::assertStringContainsString('Sonderpreise von', $this->content());
        self::assertStringContainsString('59,50', $this->content());
        self::assertStringNotContainsString('142,80</td>', $this->content(), 'Normalpreis-Zeile ausgeblendet');

        // Schulungsflug A (50 Min.): Flugzeug 50 × 0,83333 = 41,67 − 10 % Rabatt; Lehrer 25,00 − 10 %
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $inv   = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        $lines = $conn->fetchAllAssociative('SELECT kind, unit_price, net FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position', [$inv]);
        self::assertSame(['F1', '0.83333', '37.50'], array_values($lines[0]));
        self::assertSame(['FT', '0.50000', '22.50'], array_values($lines[1]));
        $id = (int) $conn->fetchOne("SELECT id FROM fres_special_rate WHERE valid_from = '2026-11-01'");
        self::assertSame($id, (int) $conn->fetchOne("SELECT special_rate_id FROM fres_invoice_line WHERE invoice_id = ? AND kind = 'F1'", [$inv]), 'Zeile merkt sich die Regel');
        $this->get('/web/abrechnung/rechnungen/' . $inv);
        self::assertStringContainsString('Sonderpreis ab 01.11.2026 (59,50 €/h)', $this->content());
        // Löschen gesperrt, solange die Regel auf einem Entwurf steht
        self::assertSame(200, $this->post('/web/abrechnung/sonderpreis/' . $id . '/loeschen'));
        self::assertStringContainsString('steht auf einem Rechnungsentwurf', $this->content());
        self::assertSame('0', (string) $conn->fetchOne('SELECT is_deleted FROM fres_special_rate WHERE id = ?', [$id]));
        $this->post('/web/abrechnung/lauf/' . $conn->fetchOne('SELECT run_id FROM fres_invoice WHERE id = ?', [$inv]) . '/rueckgaengig');

        // Beenden: nicht vor Beginn; Ende 05.11. → Flug vom 10.11. wieder zum normalen Preis, Regel als beendet nur mit „alle“
        self::assertSame(200, $this->post('/web/abrechnung/sonderpreis/' . $id . '/beenden', ['valid_to' => '2026-10-01']));
        self::assertStringContainsString('nicht vor dem Beginn', $this->content());
        self::assertSame(302, $this->post('/web/abrechnung/sonderpreis/' . $id . '/beenden', ['valid_to' => '2026-11-05']));
        self::assertSame('2026-11-05', $conn->fetchOne('SELECT valid_to FROM fres_special_rate WHERE id = ?', [$id]));
        $this->get('/web/abrechnung/stammdaten/flugzeuge?anzeige=alle');
        self::assertStringContainsString('01.11.2026 – 05.11.2026', $this->content());
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $inv = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres' AND status = 'entwurf'");
        self::assertSame(['2.00000', null], array_values($conn->fetchAssociative("SELECT unit_price, special_rate_id FROM fres_invoice_line WHERE invoice_id = ? AND kind = 'F1'", [$inv])));
        $this->post('/web/abrechnung/lauf/' . $conn->fetchOne('SELECT run_id FROM fres_invoice WHERE id = ?', [$inv]) . '/rueckgaengig');

        // Löschen (Kennzeichen, steht auf keinem Beleg mehr) → wieder normaler Preis; fremder Mandant 404
        $conn->executeStatement('UPDATE fres_special_rate SET valid_to = NULL WHERE id = ?', [$id]);
        $other = $this->createTenant('Anderer Verein');
        self::assertSame(404, $this->post('/web/abrechnung/sonderpreis/' . ($id + 1000) . '/loeschen'));
        self::assertSame(302, $this->post('/web/abrechnung/sonderpreis/' . $id . '/loeschen'));
        self::assertSame('1', (string) $conn->fetchOne('SELECT is_deleted FROM fres_special_rate WHERE id = ?', [$id]));
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        self::assertSame('2.00000', $conn->fetchOne("SELECT l.unit_price FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id
            WHERE i.source = 'flyres' AND l.kind = 'F1' ORDER BY l.id DESC LIMIT 1"));
        self::assertNotNull($other->getId());
    }

    /**
     * Vergleich Altsystem: der vom Altsystem abgerechnete Flug wird mit FlyRes-Preisen nachgerechnet. Anderer Schulungspreis
     * (Altsystem ohne Rabatt) → −12,50 € mit benannter Ursache; gleicher Betrag mit Rabatt auf den ganzen Preis → keine Abweichung.
     */
    public function testLegacyComparison(): void
    {
        $conn = $this->em->getConnection();
        $conn->insert('fres_invoice', ['clientid' => $this->tenant->getId(), 'number' => '261234', 'doc_type' => 'R', 'invoice_date' => '2026-11-30',
            'account_id' => $this->pilot->getId(), 'net_total' => '142.50', 'gross_total' => '169.58', 'source' => 'altsystem', 'status' => 'abgeschlossen',
            'created_at' => '2026-11-30 00:00:00']);
        $inv = (int) $conn->lastInsertId();
        foreach ([['F1', 50, '2.50000', '0.00', '125.00'], ['LD', 3, '10.00000', '0.00', '30.00']] as $i => [$kind, $qty, $price, $disc, $net]) {
            $conn->insert('fres_invoice_line', ['invoice_id' => $inv, 'position' => $i + 1, 'kind' => $kind, 'quantity' => $qty, 'unit_price' => $price,
                'discount_pct' => $disc, 'vat_rate' => '19.00', 'net' => $net, 'gross' => $net, 'flight_id' => $this->flight()->getId()]);
        }
        self::assertSame(200, $this->get('/web/abrechnung/vergleich?von=2026-11-01&bis=2026-11-30'));
        $html = html_entity_decode($this->content());
        self::assertStringContainsString('Schulung: anderer Gesamtpreis (Flugzeug + Lehrer)', $html);
        self::assertStringContainsString('-12,50 €', $html);
        self::assertStringContainsString('R261234', $html);
        self::assertStringContainsString('kunde=' . $this->pilot->getId(), $html, 'Kunden: Flüge zeigen');
        // Filter Kunde: eigener Kunde zeigt den Flug, fremde Konto-ID zeigt keinen
        $this->get('/web/abrechnung/vergleich?von=2026-11-01&bis=2026-11-30&kunde=' . $this->pilot->getId());
        self::assertStringContainsString('R261234', $this->content());
        self::assertStringContainsString('alle zeigen', $this->content());
        $this->get('/web/abrechnung/vergleich?von=2026-11-01&bis=2026-11-30&kunde=999999');
        self::assertStringNotContainsString('R261234', $this->content());

        // gleicher Betrag (Altsystem: 10 % auf den ganzen Schulungspreis) → keine Abweichung, nur anders aufgeteilt
        $conn->executeStatement("UPDATE fres_invoice_line SET net = '112.50', discount_pct = '10.00' WHERE kind = 'F1' AND invoice_id = ?", [$inv]);
        $this->get('/web/abrechnung/vergleich?von=2026-11-01&bis=2026-11-30');
        self::assertStringContainsString('Keine Abweichungen', $this->content());

        $this->loginAs($this->pilot);
        self::assertSame(403, $this->get('/web/abrechnung/vergleich'));
    }

    /** Lauf komplett abschließen; das Archiv löscht nur unter probe/. */
    public function testCloseRunAndArchiveGuard(): void
    {
        $this->completeSettings();
        $this->em->getConnection()->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Hauptstr. 1', '67547', 'Worms', $this->pilot->getId()]);
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $run = (int) $this->em->getConnection()->fetchOne('SELECT id FROM fres_billing_run');
        // nicht kontrollierte Entwürfe bleiben liegen
        $this->post('/web/abrechnung/lauf/' . $run . '/abschliessen');
        $this->client->followRedirect();
        self::assertStringContainsString('1 Entwurf ist noch nicht kontrolliert', $this->content());
        $id = (int) $this->em->getConnection()->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);
        $this->get('/web/abrechnung/lauf');
        self::assertStringContainsString('1 von 1 kontrolliert', $this->content());
        $this->post('/web/abrechnung/lauf/' . $run . '/abschliessen');
        $this->client->followRedirect();
        self::assertStringContainsString('1 Belege abgeschlossen. Versenden kannst du sie unter Abrechnung → Versand.', $this->content());

        $this->expectException(\LogicException::class);
        static::getContainer()->get(\App\Billing\InvoiceArchive::class)->discardProbe($this->tenant->getId() . '/2026/R260001.pdf');
    }

    /**
     * Kontrolle und Korrektur im Entwurf: Landegebühr ändern (Regelwert bleibt, Hinweis, Haken fällt weg), Fehler speichern
     * nichts, Position ergänzen und löschen, Abweichungsliste bei den Landegebühren; im Probebetrieb bleibt der Flug unverändert.
     */
    public function testDraftControlAndCorrection(): void
    {
        $conn = $this->em->getConnection();
        $conn->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Hauptstr. 1', '67547', 'Worms', $this->pilot->getId()]);
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        $ld = $conn->fetchAssociative("SELECT * FROM fres_invoice_line WHERE invoice_id = ? AND kind = 'LD'", [$id]);
        self::assertSame(['10.00000', '10.00000', '3.000'], [$ld['rule_price'], $ld['unit_price'], $ld['quantity']]);

        self::assertSame(200, $this->get('/web/abrechnung/rechnungen/' . $id));
        self::assertStringContainsString('Noch nicht kontrolliert', $this->content());
        self::assertStringContainsString('Keine Auffälligkeiten', $this->content(), 'Rabatt mit Guthaben: kein Hinweis');
        self::assertStringContainsString('Regel 10,00', $this->content());
        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);
        self::assertNotNull($conn->fetchOne('SELECT checked_at FROM fres_invoice WHERE id = ?', [$id]));

        $row = fn (string $price) => ['pos' => [$ld['id'] => ['text1' => $ld['text1'], 'text2' => '', 'qty' => '3', 'unit' => 'Ldg.', 'price' => $price, 'discount' => '0', 'vat' => '19']]];
        // ungültige Zahl: nichts gespeichert, Haken bleibt
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', $row('zwölf'));
        $this->client->followRedirect();
        self::assertStringContainsString('keine gültige Zahl', $this->content());
        self::assertNotNull($conn->fetchOne('SELECT checked_at FROM fres_invoice WHERE id = ?', [$id]));

        // Landegebühr auf 12,50 € je Landung: 37,50 netto, Summe 150,00 / brutto 178,50, Haken weg, Regelwert bleibt
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', $row('12,50'));
        $l = $conn->fetchAssociative('SELECT * FROM fres_invoice_line WHERE id = ?', [$ld['id']]);
        self::assertSame(['37.50', '44.63', '10.00000'], [$l['net'], $l['gross'], $l['rule_price']]);
        self::assertStringEndsWith(':sysadmin', $l['edited_by']);
        $inv = $conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ?', [$id]);
        self::assertSame(['150.00', '178.50', null], [$inv['net_total'], $inv['gross_total'], $inv['checked_at']]);
        $this->client->followRedirect();
        self::assertStringContainsString('Landegebühr von Hand geändert (Regel 10,00 €, jetzt 12,50 € je Landung)', $this->content());
        self::assertStringContainsString('Regeln EDFV ansehen', $this->content());
        self::assertSame('30.00000', $this->flight()->getLandingFee(), 'Probebetrieb: Flug bleibt unverändert');

        // freie Position ergänzen und wieder löschen
        $this->post('/web/abrechnung/entwurf/' . $id . '/position/neu', ['neu' => ['text1' => 'Kniebrett KB-2', 'qty' => '1', 'unit' => 'Stück', 'price' => '24,37', 'discount' => '0', 'vat' => '19']]);
        $new = $conn->fetchAssociative("SELECT * FROM fres_invoice_line WHERE invoice_id = ? AND kind = 'MA'", [$id]);
        self::assertSame(['4', '24.37'], [(string) $new['position'], $new['net']]);
        self::assertSame('174.37', $conn->fetchOne('SELECT net_total FROM fres_invoice WHERE id = ?', [$id]));
        $this->post('/web/abrechnung/entwurf/' . $id . '/position/' . $new['id'] . '/loeschen');
        self::assertSame(3, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice_line WHERE invoice_id = ?', [$id]));
        self::assertSame('150.00', $conn->fetchOne('SELECT net_total FROM fres_invoice WHERE id = ?', [$id]));

        // Abweichungsliste bei den Landegebühren
        $this->get('/web/abrechnung/stammdaten/landegebuehren');
        self::assertStringContainsString('In Rechnungen korrigierte Landegebühren', $this->content());
        self::assertStringContainsString('12,50 €', $this->content());

        // Fremder Mandant kommt an den Entwurf nicht heran
        $other = $this->createTenant();
        $this->loginAs($this->createUser($other, 'fremd', ['ROLE_SYSTEM_ADMIN']));
        $this->em->persist((new ClientBilling($other->getId()))->setEnabled(true)->touchBy('test'));
        $this->em->flush();
        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);
        self::assertNull($conn->fetchOne('SELECT checked_at FROM fres_invoice WHERE id = ?', [$id]));
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', $row('1'));
        self::assertSame('37.50', $conn->fetchOne('SELECT net FROM fres_invoice_line WHERE id = ?', [$ld['id']]));

        // Pilot ohne Admin-Recht darf nicht kontrollieren
        $this->loginAs($this->pilot);
        self::assertSame(403, $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']));
    }

    /** Echtbetrieb: die korrigierte Landegebühr landet beim Abschließen am Flug (Status manuell). */
    public function testRealCloseWritesCorrectedFeeToFlight(): void
    {
        $conn = $this->em->getConnection();
        $this->completeSettings();
        $conn->executeStatement("UPDATE fres_client_billing SET invoice_mode = 'echt' WHERE clientid = ?", [$this->tenant->getId()]);
        $conn->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Hauptstr. 1', '67547', 'Worms', $this->pilot->getId()]);
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        $ld = $conn->fetchAssociative("SELECT * FROM fres_invoice_line WHERE invoice_id = ? AND kind = 'LD'", [$id]);
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', ['pos' => [$ld['id'] => ['text1' => $ld['text1'], 'text2' => '', 'qty' => '3',
            'unit' => 'Ldg.', 'price' => '12,5', 'discount' => '0', 'vat' => '19']]]);
        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);
        $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen');
        self::assertSame('abgeschlossen', $conn->fetchOne('SELECT status FROM fres_invoice WHERE id = ?', [$id]));
        $f = $this->flight();
        self::assertSame(['37.50000', Flight::FEE_MANUAL, Flight::STATUS_BILLED], [$f->getLandingFee(), $f->getLandingFeeState(), $f->getStatus()]);
        // Kundenkonto: echte Buchung −178,50 (150,00 netto + 19 %)
        self::assertSame(['-178.50', 'echt'], array_values($conn->fetchAssociative('SELECT amount, mode FROM fres_ledger_entry WHERE invoice_id = ?', [$id])));
        $this->get('/web/abrechnung/konten/' . $this->pilot->getId());
        self::assertStringContainsString('-178,50', $this->content());

        // Versand im Echtbetrieb: an den Kunden, Kopie ans Büro, Antworten an den Absender; Probe-Belege bleiben liegen
        $conn->executeStatement('UPDATE fres_client_billing SET mail_bcc = ? WHERE clientid = ?', ['buero@example.com', $this->tenant->getId()]);
        $this->post('/web/abrechnung/versand/mails');
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertSame(['pilot@example.com'], array_map(fn ($a) => $a->getAddress(), $mail->getTo()));
        self::assertSame(['buero@example.com'], array_map(fn ($a) => $a->getAddress(), $mail->getBcc()));
        self::assertSame(['info@example.com'], array_map(fn ($a) => $a->getAddress(), $mail->getReplyTo()));
        self::assertSame('Testverein e. V.', $mail->getFrom()[0]->getName());
        self::assertStringStartsWith('Rechnung ', $mail->getSubject());
        self::assertStringNotContainsString('PROBE', $mail->getTextBody());
        self::assertSame('pilot@example.com', $conn->fetchOne('SELECT sent_to FROM fres_invoice WHERE id = ?', [$id]));
    }

    /**
     * Phase D: „Mein Konto" erst nach Freigabe (Admin vorher als Vorschau), zeigt noch nicht Abgerechnetes und Reservierungen
     * ohne Flug; nach dem echten Abschluss Kontostand alt/neu am Beleg, Rechnung als PDF nur für den eigenen Kunden.
     */
    public function testCustomerAccountAndBalancesOnInvoice(): void
    {
        $conn = $this->em->getConnection();
        $cid = $this->tenant->getId();
        // ohne Vorauszahlung und ohne Rabatt: Kontostand startet bei 0
        $conn->executeStatement("DELETE FROM fres_ledger_entry WHERE kind = 'zahlung'");
        $conn->executeStatement('UPDATE fres_account_billing SET discount_pct = 0 WHERE account_id = ?', [$this->pilot->getId()]);
        $this->em->clear();
        // Gestern reserviert, Flug noch nicht eingetragen
        $y = new \DateTimeImmutable('yesterday');
        $conn->insert('FRes_booking', ['clientid' => $cid, 'aircraftID' => $this->plane->getId(), 'itemstart' => $y->format('Y-m-d 10:00:00'),
            'itemstop' => $y->format('Y-m-d 11:00:00'), 'status' => '0', 'createdDate' => '2026-11-01 08:00:00',
            'owner_user_id' => $this->pilot->getId(), 'createdByUserID' => $this->pilot->getId()]);

        // Noch nicht freigegeben: Kunde sieht nichts, Admin bekommt die Vorschau
        $this->loginAs($this->pilot);
        self::assertSame(404, $this->get('/web/mein-konto'));
        $this->get('/web/meine-daten');
        self::assertStringNotContainsString('Mein Konto', $this->content());
        $this->loginAs($this->admin);
        self::assertSame(200, $this->get('/web/mein-konto'));
        self::assertStringContainsString('Vorschau', $this->content());

        // Freigegeben über die Einstellungen
        $conn->executeStatement('UPDATE fres_client_billing SET customer_portal = 1 WHERE clientid = ?', [$cid]);
        $this->loginAs($this->pilot);
        self::assertSame(200, $this->get('/web/mein-konto'));
        $c = $this->content();
        self::assertStringNotContainsString('Vorschau', $c);
        self::assertStringContainsString('184,45 €', $c, 'geprüfter Flug mit Kosten (brutto)');
        self::assertStringContainsString('-184,45 €', $c, 'danach voraussichtlich');
        self::assertStringContainsString('der Flug ist noch nicht eingetragen', $c);
        self::assertStringContainsString('ohne die Reservierungen', $c);

        // Echt abschließen: Kontostand alt 0,00 / neu −184,45 am Beleg und im Konto
        $this->loginAs($this->admin);
        $this->completeSettings();
        $conn->executeStatement("UPDATE fres_client_billing SET invoice_mode = 'echt' WHERE clientid = ?", [$cid]);
        $conn->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Hauptstr. 1', '67547', 'Worms', $this->pilot->getId()]);
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);
        $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen');
        $inv = $conn->fetchAssociative('SELECT number, status, balance_before, balance_after FROM fres_invoice WHERE id = ?', [$id]);
        self::assertSame(['abgeschlossen', '0.00', '-184.45'], [$inv['status'], $inv['balance_before'], $inv['balance_after']]);

        $this->loginAs($this->pilot);
        $this->get('/web/mein-konto');
        $c = $this->content();
        self::assertStringContainsString('Rechnung ' . $inv['number'], $c);
        self::assertStringContainsString('offen – bitte überweisen', $c);
        self::assertStringContainsString('0 Flüge', $c, 'abgerechneter Flug ist nicht mehr offen');
        self::assertSame(200, $this->get('/web/mein-konto/rechnung/' . $id));
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        // Anderer Kunde: fremde Rechnung gibt es für ihn nicht, sein Konto ist leer
        $this->loginAs($this->createUser($this->tenant, 'pilot2'));
        self::assertSame(404, $this->get('/web/mein-konto/rechnung/' . $id));
        $this->get('/web/mein-konto');
        self::assertStringNotContainsString($inv['number'], $this->content());
        self::assertStringContainsString('Noch keine Rechnungen', $this->content());
    }

    /**
     * Freie Einzelrechnung (Werkstatt): Kunde suchen, leeren Entwurf anlegen, Positionen mit 19 %, 7 % und reiner Textzeile,
     * kontrollieren, abschließen; Buchung aufs Konto, Textzeile in der E-Rechnung als Hinweis statt als Position.
     */
    public function testSingleInvoice(): void
    {
        $conn = $this->em->getConnection();
        $conn->executeStatement('UPDATE FRes_accounts SET firstname = ?, lastname = ? WHERE id = ?', ['Michael', 'Dürre', $this->pilot->getId()]);
        $conn->executeStatement('UPDATE fres_account_billing SET street = ?, zip = ?, city = ? WHERE account_id = ?', ['Hauptstr. 1', '67547', 'Worms', $this->pilot->getId()]);

        $this->get('/web/abrechnung/rechnungen');
        self::assertStringContainsString('Neue Rechnung', $this->content());
        $this->get('/web/abrechnung/rechnungen/neu?q=' . rawurlencode('michael duerre'));
        self::assertStringContainsString('Dürre, Michael', $this->content());
        self::assertStringContainsString('Rechnung anlegen', $this->content());

        // Fremdes Konto geht nicht
        $other = $this->createUser($this->createTenant('Andere'), 'fremd');
        $this->post('/web/abrechnung/rechnungen/neu', ['konto' => $other->getId()]);
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE source = 'flyres'"));

        $this->post('/web/abrechnung/rechnungen/neu', ['konto' => $this->pilot->getId()]);
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        self::assertSame('/web/abrechnung/rechnungen/' . $id, $this->client->getResponse()->headers->get('Location'));
        $inv = $conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ?', [$id]);
        self::assertSame(['entwurf', null, 'probe', 'Michael Dürre'], [$inv['status'], $inv['run_id'], $inv['mode'], $inv['name1']]);
        self::assertSame((int) $this->flight()->getInvoiceId(), 0, 'Flug bleibt frei');

        $add = fn (array $r) => $this->post('/web/abrechnung/entwurf/' . $id . '/position/neu', ['neu' => $r + ['text2' => '', 'date' => '', 'discount' => '0', 'unit' => '']]);
        $add(['text1' => 'Arbeiten laut Auftrag vom 10.12.', 'qty' => '', 'price' => '', 'vat' => '']);
        $add(['text1' => 'Arbeitszeit Werkstatt', 'qty' => '2', 'unit' => 'Std.', 'price' => '80,00', 'vat' => '19']);
        $add(['text1' => 'Kraftstoff', 'qty' => '10', 'unit' => 'l', 'price' => '2', 'vat' => '7']);
        $lines = array_map('array_values', $conn->fetchAllAssociative('SELECT kind, quantity, net FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position', [$id]));
        self::assertSame([['TE', '0.000', '0.00'], ['MA', '2.000', '160.00'], ['MA', '10.000', '20.00']], $lines);
        $inv = $conn->fetchAssociative('SELECT net_total, gross_total FROM fres_invoice WHERE id = ?', [$id]);
        self::assertSame(['180.00', '211.80'], [$inv['net_total'], $inv['gross_total']], '160 × 1,19 + 20 × 1,07');

        // Artikel: heute gültiger Standardpreis; Artikel mit Preis erst in der Zukunft oder inaktive werden nicht angeboten
        $cid = $this->tenant->getId();
        $oil = (new Article($cid, 'ÖL', 'Motoröl Sport Plus 4'))->setUnit('Liter')->setGroupName('Werkstatt');
        $future = (new Article($cid, 'TK', 'Theoriekurs UL'))->setUnit('Stk.');
        $old = (new Article($cid, 'ALT', 'Altes Zubehör'))->setUnit('Stk.')->setActive(false);
        foreach ([$oil, $future, $old, new ArticlePrice($oil, null, new \DateTimeImmutable('2020-01-01'), '10.00000', '19.00'),
                  new ArticlePrice($oil, null, new \DateTimeImmutable('2024-01-01'), '15.00000', '7.00'),
                  new ArticlePrice($future, null, new \DateTimeImmutable('+1 year'), '630.25210'),
                  new ArticlePrice($old, null, new \DateTimeImmutable('2020-01-01'), '1.00000')] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();
        $this->get('/web/abrechnung/rechnungen/' . $id);
        self::assertStringContainsString('Motoröl Sport Plus 4 – 16,05 € brutto / Liter', $this->content());
        self::assertStringContainsString('<optgroup label="Werkstatt">', $this->content());
        self::assertStringNotContainsString('Theoriekurs UL', $this->content());
        self::assertStringNotContainsString('Altes Zubehör', $this->content());
        $add(['article' => (string) $old->getId(), 'text1' => '', 'qty' => '1', 'price' => '', 'vat' => '']);
        $this->client->followRedirect();
        self::assertStringContainsString('Diesen Artikel gibt es nicht', $this->content());
        $add(['article' => (string) $oil->getId(), 'text1' => '', 'qty' => '4', 'price' => '', 'vat' => '']);
        $l = $conn->fetchAssociative('SELECT kind, article_id, text1, unit, quantity, unit_price, vat_rate, net FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position DESC LIMIT 1', [$id]);
        self::assertSame(['AT', (string) $oil->getId(), 'Motoröl Sport Plus 4', 'Liter', '4.000', '15.00000', '7.00', '60.00'], array_values(array_map('strval', $l)));
        $lid = (int) $conn->fetchOne('SELECT id FROM fres_invoice_line WHERE invoice_id = ? AND kind = ?', [$id, 'AT']);
        $this->post('/web/abrechnung/entwurf/' . $id . '/position/' . $lid . '/loeschen');
        self::assertSame('211.80', $conn->fetchOne('SELECT gross_total FROM fres_invoice WHERE id = ?', [$id]));

        // Bestehende freie Position: Artikel zuordnen, Hinweis „Artikel: …", wieder entfernen; ungültiger Artikel wird abgelehnt
        $mid = (int) $conn->fetchOne("SELECT id FROM fres_invoice_line WHERE invoice_id = ? AND text1 = 'Kraftstoff'", [$id]);
        $row = fn (array $x) => ['pos' => [$mid => $x + ['text1' => 'Kraftstoff', 'text2' => '', 'qty' => '10', 'unit' => 'l', 'price' => '2', 'discount' => '0', 'vat' => '7']]];
        $this->get('/web/abrechnung/rechnungen/' . $id);
        self::assertStringContainsString('Artikel zuordnen', $this->content());
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', $row(['article' => (string) $oil->getId(), 'text1' => 'Motoröl Sport Plus 4', 'unit' => 'Liter', 'price' => '15']));
        self::assertSame(['AT', (string) $oil->getId(), '150.00'], array_values(array_map('strval',
            $conn->fetchAssociative('SELECT kind, article_id, net FROM fres_invoice_line WHERE id = ?', [$mid]))));
        $this->get('/web/abrechnung/rechnungen/' . $id);
        self::assertStringContainsString('Artikel: <b>Motoröl Sport Plus 4</b>', $this->content());
        self::assertStringContainsString('× Artikel entfernen', $this->content());
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', $row(['article' => (string) $old->getId()]));
        $this->client->followRedirect();
        self::assertStringContainsString('Diesen Artikel gibt es nicht oder er hat heute keinen gültigen Preis (Position 3)', $this->content());
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', $row(['article' => '', 'text1' => 'Motoröl Sport Plus 4', 'unit' => 'Liter', 'price' => '15']));
        self::assertSame(['MA', null, 'Motoröl Sport Plus 4'], array_values($conn->fetchAssociative('SELECT kind, article_id, text1 FROM fres_invoice_line WHERE id = ?', [$mid])),
            'Verknüpfung weg, Text bleibt');
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', $row([]));   // zurück auf den alten Stand

        // Ansicht: Textzeile ohne Zahlen, keine „von Hand ergänzt"-Hinweise; Speichern ändert nichts
        $this->get('/web/abrechnung/rechnungen/' . $id);
        self::assertStringNotContainsString('von Hand ergänzt', $this->content());
        $ids = $conn->fetchFirstColumn('SELECT id FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position', [$id]);
        $this->post('/web/abrechnung/entwurf/' . $id . '/positionen', ['pos' => [
            $ids[0] => ['text1' => 'Arbeiten laut Auftrag vom 10.12.', 'text2' => '', 'qty' => '', 'unit' => '', 'price' => '', 'discount' => '', 'vat' => ''],
            $ids[1] => ['text1' => 'Arbeitszeit Werkstatt', 'text2' => '', 'qty' => '2', 'unit' => 'Std.', 'price' => '80,00', 'discount' => '0', 'vat' => '19']]]);
        $this->client->followRedirect();
        self::assertStringNotContainsString('fr-msg err', $this->content());
        self::assertSame('211.80', $conn->fetchOne('SELECT gross_total FROM fres_invoice WHERE id = ?', [$id]));

        // Auf der Seite „Neue Rechnung" als angefangene Einzelrechnung
        $this->get('/web/abrechnung/rechnungen/neu');
        self::assertStringContainsString('href="/web/abrechnung/rechnungen/' . $id . '"', $this->content());

        // Abschließen: Buchung aufs Konto, E-Rechnung mit 2 Positionen und der Textzeile als Hinweis
        $this->completeSettings();
        $this->post('/web/abrechnung/entwurf/' . $id . '/kontrolle', ['kontrolliert' => '1']);
        $this->post('/web/abrechnung/entwurf/' . $id . '/abschliessen');
        $inv = $conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ?', [$id]);
        self::assertSame('abgeschlossen', $inv['status']);
        self::assertSame(['-211.80', 'probe'], array_values($conn->fetchAssociative('SELECT amount, mode FROM fres_ledger_entry WHERE invoice_id = ?', [$id])));
        $xml = stream_get_contents(static::getContainer()->get(\App\Billing\InvoiceArchive::class)->readStream($inv['xml_path']));
        self::assertStringContainsString('Arbeiten laut Auftrag vom 10.12.', $xml);
        self::assertSame(2, substr_count($xml, '<ram:IncludedSupplyChainTradeLineItem>'));
        self::assertStringContainsString('<ram:GrandTotalAmount>211.80</ram:GrandTotalAmount>', $xml);
    }

    /** Beleg-Reiter: geöffneter Entwurf bekommt einen Reiter; nach dem Löschen des Entwurfs verschwindet er. */
    public function testInvoiceTabsDropDeletedDraft(): void
    {
        $conn = $this->em->getConnection();
        $this->post('/web/abrechnung/lauf/anlegen', ['stichtag' => '2026-11-30', 'konten' => [$this->pilot->getId()]]);
        $id = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE source = 'flyres'");
        $old = (int) $conn->fetchOne("SELECT id FROM fres_invoice WHERE number = '260001'");
        $this->get('/web/abrechnung/rechnungen/' . $old);
        $this->get('/web/abrechnung/rechnungen/' . $id . '?von=liste');   // Entwurf eines Laufs öffnet sonst in der Monatsabrechnung
        self::assertStringContainsString('<a class="fr-tablink" href="/web/abrechnung/rechnungen/' . $id . '"', $this->content());
        self::assertStringContainsString('<a class="fr-tablink" href="/web/abrechnung/rechnungen/' . $old . '"', $this->content());
        self::assertStringContainsString('Entwurf', $this->content());
        $this->post('/web/abrechnung/entwurf/' . $id . '/loeschen');
        $this->get('/web/abrechnung/rechnungen/' . $old);
        self::assertStringNotContainsString('href="/web/abrechnung/rechnungen/' . $id . '"', $this->content());
        self::assertStringContainsString('<a class="fr-tablink" href="/web/abrechnung/rechnungen/' . $old . '"', $this->content());
    }

    /** Briefpapier: falsches Format abgelehnt, A4-Bild gespeichert, angezeigt und entfernt. */
    public function testLetterhead(): void
    {
        $make = function (int $w, int $h): string {
            $f = tempnam(sys_get_temp_dir(), 'bp') . '.jpg';
            imagejpeg(imagecreatetruecolor($w, $h), $f);

            return $f;
        };
        $upload = fn (string $f) => $this->client->request('POST', '/web/abrechnung/briefpapier', [], [
            'briefpapier' => new \Symfony\Component\HttpFoundation\File\UploadedFile($f, 'bp.jpg', 'image/jpeg', null, true)], ['HTTP_ORIGIN' => 'http://localhost']);

        $upload($make(1500, 1000));
        $this->client->followRedirect();
        self::assertStringContainsString('ganze A4-Seite im Hochformat', $this->content());
        $upload($make(1240, 1754));
        $this->client->followRedirect();
        self::assertStringContainsString('Briefpapier gespeichert', $this->content());
        self::assertStringContainsString('Briefpapier ist hinterlegt', $this->content(), 'Vorschau und klarer Stand statt „Keine Datei ausgewählt"');
        self::assertStringContainsString('Neues Briefpapier hochladen (ersetzt das jetzige)', $this->content());
        self::assertStringContainsString('id="lh-up" class="fr-btn" type="submit" disabled', $this->content(), 'Hochladen erst nach Dateiwahl');
        self::assertSame(200, $this->get('/web/abrechnung/briefpapier/bild'));
        $this->post('/web/abrechnung/briefpapier', ['entfernen' => '1']);
        self::assertSame(404, $this->get('/web/abrechnung/briefpapier/bild'));
    }

    // ------------------------------------------------------------------ Helfer

    /** Trägt alle Absenderangaben ein, die die E-Rechnung braucht. */
    private function completeSettings(): void
    {
        $this->em->clear();
        $s = $this->em->find(ClientBilling::class, $this->tenant->getId());
        $s->setSenderName('Testverein e. V.')->setSenderStreet('Am Flugplatz 1')->setSenderZip('67547')->setSenderCity('Worms')
          ->setSenderPhone('06241 1234')->setSenderEmail('info@example.com')->setContactName('Frau Muster')
          ->setVatId('DE123456789')->setIban('DE02120300000000202051')->setBic('BYLADEM1001');
        $this->em->flush();
    }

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
