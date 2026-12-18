<?php

namespace App\Tests\Integration\Billing;

use App\Billing\InvoiceArchive;
use App\Entity\Billing\ClientBilling;
use App\Entity\FresAccounts;
use App\Entity\FresClient;
use App\Tests\DatabaseTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Seite „Abrechnung → Rechnungen": nur für System-Admins mit eingeschalteter Abrechnung; Liste, Filter, Ansicht,
 * PDF aus dem Rechnungsarchiv; Kunden (auch der Rechnungsempfänger) sehen noch nichts; Mandantentrennung.
 */
final class InvoicePagesTest extends DatabaseTestCase
{
    private FresClient $tenant;
    private FresAccounts $admin;
    private FresAccounts $pilot;
    private int $invoiceId;
    private string $archiveDir;

    /** Mandant mit Abrechnung, eine Rechnung des Piloten mit PDF und eine ältere ohne PDF. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $cid = $this->tenant->getId();
        $this->admin = $this->createUser($this->tenant, 'sysadmin', ['ROLE_SYSTEM_ADMIN']);
        $this->pilot = $this->createUser($this->tenant, 'pilot');
        $this->em->persist((new ClientBilling($cid))->setEnabled(true)->touchBy('test'));
        $this->em->flush();

        $this->archiveDir = static::getContainer()->getParameter('kernel.cache_dir') . '/invoices';
        (new Filesystem())->remove($this->archiveDir);
        $tmp = tempnam(sys_get_temp_dir(), 'inv');
        file_put_contents($tmp, '%PDF-1.4 Rechnung 260001');
        $f = static::getContainer()->get(InvoiceArchive::class)->store(InvoiceArchive::pathFor($cid, new \DateTimeImmutable('2026-03-10'), 'R260001.pdf'), $tmp);
        unlink($tmp);

        $conn = $this->em->getConnection();
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => '260001', 'doc_type' => 'R', 'invoice_date' => '2026-03-10',
            'account_id' => $this->pilot->getId(), 'name1' => 'Pilot Rechnungsempfänger', 'city' => 'Worms', 'net_total' => '100.00', 'gross_total' => '119.00',
            'pdf_path' => $f['path'], 'pdf_sha256' => $f['sha256'], 'pdf_bytes' => $f['bytes'], 'created_at' => '2026-12-16 10:00:00']);
        $this->invoiceId = (int) $conn->lastInsertId();
        $conn->insert('fres_invoice_line', ['invoice_id' => $this->invoiceId, 'position' => 1, 'kind' => 'F1', 'text1' => 'Flugzeit Charter',
            'quantity' => '60', 'unit' => 'Min.', 'unit_price' => '1.66667', 'vat_rate' => '19.00', 'net' => '100.00']);
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => '150007', 'doc_type' => 'G', 'invoice_date' => '2015-01-10',
            'name1' => 'Alter Kunde', 'net_total' => '-50.00', 'gross_total' => '-59.50', 'legacy_customer_number' => '4711', 'created_at' => '2026-12-16 10:00:00']);
    }

    /** Räumt das Test-Archiv weg. */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->archiveDir);
        parent::tearDown();
    }

    /** Admin: Menüpunkt, Liste mit Filtern, Ansicht, PDF; XML fehlt → 404. */
    public function testAdminSeesListDetailAndPdf(): void
    {
        $this->loginAs($this->admin);
        $crawler = $this->client->request('GET', '/web/abrechnung/rechnungen');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a.fr-nav[href="/web/abrechnung/rechnungen"]'), 'Menüpunkt für Admins');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('260001', $html);
        self::assertStringContainsString('150007', $html);
        self::assertStringContainsString('ohne Konto', $html);

        $this->client->request('GET', '/web/abrechnung/rechnungen?jahr=2015');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('150007', $html);
        self::assertStringNotContainsString('>260001<', $html);
        $this->client->request('GET', '/web/abrechnung/rechnungen?q=Worms');
        self::assertStringNotContainsString('150007', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/web/abrechnung/rechnungen/' . $this->invoiceId);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Flugzeit Charter', $html);
        self::assertStringContainsString('PDF öffnen', $html);

        $this->client->request('GET', '/web/abrechnung/rechnungen/' . $this->invoiceId . '/pdf');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('inline', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $this->client->request('GET', '/web/abrechnung/rechnungen/' . $this->invoiceId . '/xml');
        self::assertResponseStatusCodeSame(404);
    }

    /** Sortierung nach Spalten; Filter und Sortierung gehen beim Öffnen eines Belegs mit und kommen über den Reiter „Rechnungen" zurück. */
    public function testSortAndListStateSurviveDetail(): void
    {
        $this->loginAs($this->admin);
        $html = (string) $this->client->request('GET', '/web/abrechnung/rechnungen?sort=brutto&dir=asc')->html();
        self::assertLessThan(strpos($html, '>260001<'), strpos($html, '>150007<'), 'brutto aufsteigend: Gutschrift (negativ) zuerst');
        $html = (string) $this->client->request('GET', '/web/abrechnung/rechnungen?sort=brutto&dir=desc')->html();
        self::assertLessThan(strpos($html, '>150007<'), strpos($html, '>260001<'));
        $this->client->request('GET', '/web/abrechnung/rechnungen?sort=gibtsnicht&dir=x');
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/web/abrechnung/rechnungen?jahr=2026&q=Worms&sort=nummer&dir=desc');
        $link = $crawler->filter('a[href*="/web/abrechnung/rechnungen/' . $this->invoiceId . '?"]');
        self::assertCount(1, $link);
        $crawler = $this->client->request('GET', $link->attr('href'));
        self::assertResponseIsSuccessful();
        $back = $crawler->filter('.fr-tabrow a.fr-tab')->first()->attr('href');
        parse_str((string) parse_url($back, PHP_URL_QUERY), $q);
        self::assertSame(['jahr' => '2026', 'q' => 'Worms', 'sort' => 'nummer', 'dir' => 'desc'], $q);
        self::assertSame('/web/abrechnung/rechnungen', parse_url($back, PHP_URL_PATH));

        // fremde Parameter werden nicht durchgereicht
        $crawler = $this->client->request('GET', '/web/abrechnung/rechnungen/' . $this->invoiceId . '?jahr=2026&boese=1');
        self::assertStringNotContainsString('boese', (string) $crawler->filter('.fr-tabrow a.fr-tab')->first()->attr('href'));
    }

    /** Suche wortweise (Reihenfolge, ue/ü egal); die Liste merkt sich die Auswahl, „Alle anzeigen" setzt sie zurück. */
    public function testSearchWordsAndRememberedSelection(): void
    {
        $this->em->getConnection()->executeStatement('UPDATE FRes_accounts SET firstname = ?, lastname = ? WHERE id = ?', ['Michael', 'Dürre', $this->pilot->getId()]);
        $this->loginAs($this->admin);
        foreach (['Michael Dürre' => true, 'dürre michael' => true, 'Michael Duerre' => true, 'Michael Durre' => true, 'Michael Meier' => false] as $q => $hit) {
            $html = (string) $this->client->request('GET', '/web/abrechnung/rechnungen?q=' . rawurlencode($q))->html();
            self::assertSame($hit, str_contains($html, '>260001<'), $q);
            self::assertStringNotContainsString('>150007<', $html, $q);
        }

        // Ohne Parameter zurück (Menü, über den Kunden): gemerkte Auswahl
        $this->client->request('GET', '/web/abrechnung/rechnungen?jahr=2026&q=' . rawurlencode('Michael Dürre') . '&sort=brutto&dir=desc');
        $this->client->request('GET', '/web/abrechnung/rechnungen');
        self::assertResponseRedirects('/web/abrechnung/rechnungen?jahr=2026&q=Michael%20D%C3%BCrre&sort=brutto&dir=desc');
        $html = (string) $this->client->followRedirect()->html();
        self::assertStringContainsString('Alle anzeigen', $html);
        self::assertStringNotContainsString('>150007<', $html);

        // Alle anzeigen: Auswahl vergessen
        $this->client->request('GET', '/web/abrechnung/rechnungen?alle=1');
        self::assertResponseRedirects('/web/abrechnung/rechnungen');
        $html = (string) $this->client->followRedirect()->html();
        self::assertStringContainsString('>150007<', $html);
        self::assertStringContainsString('>260001<', $html);

        // Positionen eines Belegs: Tabelle sortierbar
        $crawler = $this->client->request('GET', '/web/abrechnung/rechnungen/' . $this->invoiceId);
        self::assertCount(1, $crawler->filter('table.fr-sortable'));
    }

    /** Der Rechnungsempfänger selbst (Pilot) sieht noch nichts: kein Menüpunkt, 403 auf Liste, Beleg und PDF. */
    public function testCustomersCannotSeeInvoicesYet(): void
    {
        $this->loginAs($this->pilot);
        $crawler = $this->client->request('GET', '/web');
        self::assertCount(0, $crawler->filter('a[href="/web/abrechnung/rechnungen"]'), 'kein Menüpunkt für Kunden');
        foreach (['', '/' . $this->invoiceId, '/' . $this->invoiceId . '/pdf'] as $p) {
            $this->client->request('GET', '/web/abrechnung/rechnungen' . $p);
            self::assertResponseStatusCodeSame(403, $p);
        }
    }

    /** Admin eines anderen Mandanten findet den Beleg nicht. */
    public function testOtherTenantGets404(): void
    {
        $other = $this->createTenant('Anderer Verein');
        $this->em->persist((new ClientBilling($other->getId()))->setEnabled(true)->touchBy('test'));
        $this->em->flush();
        $this->loginAs($this->createUser($other, 'fremdadmin', ['ROLE_SYSTEM_ADMIN']));
        $this->client->request('GET', '/web/abrechnung/rechnungen');
        self::assertStringNotContainsString('260001', (string) $this->client->getResponse()->getContent());
        foreach (['/' . $this->invoiceId, '/' . $this->invoiceId . '/pdf'] as $p) {
            $this->client->request('GET', '/web/abrechnung/rechnungen' . $p);
            self::assertResponseStatusCodeSame(404, $p);
        }
    }
}
