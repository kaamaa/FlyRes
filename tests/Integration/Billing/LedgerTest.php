<?php

namespace App\Tests\Integration\Billing;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\ClientBilling;
use App\Entity\FresAccounts;
use App\Entity\FresClient;
use App\Legacy\LedgerImporter;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\DbfWriter;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Kundenkonto (Phase C): Übernahme des Hauptbuchs (wiederholbar, Kontostand wie im Altsystem), Kontenübersicht,
 * Kontoauszug, Zahlung erfassen (Probe zählt nicht) und stornieren, Rechte und Mandantentrennung.
 */
final class LedgerTest extends DatabaseTestCase
{
    private FresClient $tenant;
    private FresAccounts $admin;
    private FresAccounts $pilot;
    private string $dir;
    private int $invoiceId;

    /** Mandant mit Abrechnung (Probebetrieb), Pilot mit Kundennummer 1234, ein Altbeleg und ein Hauptbuch. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $cid = $this->tenant->getId();
        $this->admin = $this->createUser($this->tenant, 'sysadmin', ['ROLE_SYSTEM_ADMIN']);
        $this->pilot = $this->createUser($this->tenant, 'pilot');
        $this->pilot->setLastname('Flieger');
        $this->pilot->setFirstname('Paula');
        $this->em->persist((new ClientBilling($cid))->setEnabled(true)->touchBy('test'));
        $this->em->persist((new AccountBilling($this->pilot->getId(), $cid))->setLegacyCustomerNumber('1234')->setCustomerNumber('1234'));
        $this->em->flush();
        $conn = $this->em->getConnection();
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => '260001', 'doc_type' => 'R', 'invoice_date' => '2026-03-10', 'account_id' => $this->pilot->getId(),
            'legacy_customer_number' => '1234', 'name1' => 'Paula Flieger', 'net_total' => '100.00', 'gross_total' => '119.00', 'source' => 'altsystem', 'created_at' => '2026-12-16 10:00:00']);
        $this->invoiceId = (int) $conn->lastInsertId();
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => '150007', 'doc_type' => 'R', 'invoice_date' => '2015-01-10',
            'legacy_customer_number' => '999', 'name1' => 'Alter Kunde', 'net_total' => '50.00', 'gross_total' => '59.50', 'source' => 'altsystem', 'created_at' => '2026-12-16 10:00:00']);

        $this->dir = sys_get_temp_dir() . '/flyres-hpt-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/daten', 0777, true);
        $f = ['ART', 'BRUTTO', 'BELEGDATUM', 'BUTEXT', 'KNR', 'BELEGNR', 'BUCHNR', 'RECHART'];
        $r = static fn (array $o) => $o + ['BUTEXT' => '', 'RECHART' => ''];
        DbfWriter::write($this->dir . '/daten/hptbuch.DBF', $f, [
            $r(['ART' => 'VDE', 'BRUTTO' => '-20.00', 'BELEGDATUM' => '20150101', 'KNR' => '1234', 'BELEGNR' => '150001', 'BUCHNR' => '1']),
            $r(['ART' => 'RA1', 'BRUTTO' => '119.00', 'BELEGDATUM' => '20260310', 'KNR' => '1234', 'BELEGNR' => 'R260001', 'BUCHNR' => '2', 'RECHART' => 'R']),
            $r(['ART' => 'ZEU', 'BRUTTO' => '300.00', 'BELEGDATUM' => '20260320', 'KNR' => '1234', 'BELEGNR' => 'K26001', 'BUCHNR' => '3', 'BUTEXT' => 'Vorauszahlung']),
            $r(['ART' => 'ZEB', 'BRUTTO' => '10.00', 'BELEGDATUM' => '20260321', 'KNR' => '1234', 'BELEGNR' => 'K26002', 'BUCHNR' => '3']),
            $r(['ART' => 'RA1', 'BRUTTO' => '59.50', 'BELEGDATUM' => '20150110', 'KNR' => '999', 'BELEGNR' => 'R150007', 'BUCHNR' => '4', 'RECHART' => 'R']),
            $r(['ART' => '', 'BRUTTO' => '0.00', 'BELEGDATUM' => '20150110', 'KNR' => '999', 'BELEGNR' => '', 'BUCHNR' => '5']),
        ]);
        $this->loginAs($this->admin);
    }

    /** Räumt die Altsystem-Testdateien weg. */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    /** Führt die Übernahme aus. */
    private function import(bool $write): array
    {
        return static::getContainer()->get(LedgerImporter::class)->run($this->tenant->getId(), $this->dir, $write, 'test', ['1234' => $this->pilot->getId()]);
    }

    /** Probelauf schreibt nichts; Übernahme bucht alles mit Vorzeichen; Wiederholung legt nichts doppelt an. */
    public function testImport(): void
    {
        $conn = $this->em->getConnection();
        $dry = $this->import(false);
        self::assertSame([5, 1, 0], [$dry['stats']['Buchungen'], $dry['stats']['übersprungen (ohne Art/Datum)'], $dry['stats']['Rechnung ohne übernommenen Beleg']]);
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_ledger_entry'));

        $this->import(true);
        $this->import(true);
        $rows = $conn->fetchAllAssociative('SELECT * FROM fres_ledger_entry WHERE clientid = ? ORDER BY legacy_key', [$this->tenant->getId()]);
        self::assertCount(5, $rows, 'gleiche Buchungsnummer (3) bleibt zweimal da, Wiederholung doppelt nichts');
        $byRef = array_column($rows, null, 'reference');
        self::assertSame(['-119.00', 'rechnung', (string) $this->invoiceId], [$byRef['R260001']['amount'], $byRef['R260001']['kind'], (string) $byRef['R260001']['invoice_id']]);
        self::assertSame(['300.00', 'ueberweisung', 'Vorauszahlung'], [$byRef['K26001']['amount'], $byRef['K26001']['method'], $byRef['K26001']['text']]);
        self::assertSame(['-20.00', 'vortrag'], [$byRef['150001']['amount'], $byRef['150001']['kind']]);
        self::assertNull($byRef['R150007']['account_id']);
        self::assertSame('999', $byRef['R150007']['customer_number']);
        // Kontostand Pilot: −20 − 119 + 300 + 10 = 171; Altkunde 999: −59,50
        $this->get('/web/abrechnung/konten');
        self::assertStringContainsString('Flieger, Paula', $this->content());
        self::assertStringContainsString('171,00 €', $this->content());
        self::assertStringContainsString('Alter Kunde', $this->content());
        self::assertStringContainsString('-59,50 €', $this->content());
        $this->get('/web/abrechnung/konten?filter=guthaben');
        self::assertStringNotContainsString('Alter Kunde', $this->content());
        $this->get('/web/abrechnung/konten?filter=offen&q=alter');
        self::assertStringContainsString('Alter Kunde', $this->content());
        self::assertStringNotContainsString('Flieger', $this->content());
        self::assertSame(200, $this->get('/web/abrechnung/konten/k999'));
        self::assertStringContainsString('Altkunde ohne FlyRes-Konto', $this->content());

        // Ausgeglichene Konten stehen standardmäßig mit drin (Kunde finden, egal wie sein Kontostand ist)
        foreach (['10.00', '-10.00'] as $i => $amt) {
            $conn->insert('fres_ledger_entry', ['clientid' => $this->tenant->getId(), 'account_id' => $this->admin->getId(), 'entry_date' => '2024-04-0' . ($i + 1),
                'kind' => $i ? 'rechnung' : 'zahlung', 'amount' => $amt, 'mode' => 'echt', 'source' => 'altsystem', 'legacy_key' => 'null-' . $i, 'created_at' => '2026-12-17 10:00:00']);
        }
        $adminRow = '#/web/abrechnung/konten/' . $this->admin->getId() . '["?]#';
        $this->get('/web/abrechnung/konten?filter=');
        self::assertMatchesRegularExpression($adminRow, $this->content());
        $this->get('/web/abrechnung/konten?filter=ausgeglichen');
        self::assertMatchesRegularExpression($adminRow, $this->content());
        self::assertStringNotContainsString('Flieger, Paula', $this->content());
        $this->get('/web/abrechnung/konten?filter=offen');
        self::assertDoesNotMatchRegularExpression($adminRow, $this->content());

        // Suche wortweise, Reihenfolge und Umlaute egal
        $this->get('/web/abrechnung/konten?q=' . rawurlencode('Paula Flieger'));
        self::assertStringContainsString('Flieger, Paula', $this->content());
        $this->get('/web/abrechnung/konten?q=' . rawurlencode('flïeger päula'));
        self::assertStringContainsString('Flieger, Paula', $this->content());
        $this->get('/web/abrechnung/konten?q=' . rawurlencode('Paula Müller'));
        self::assertStringNotContainsString('Flieger, Paula', $this->content());

        // Sortieren per Spaltenkopf: Kontostand aufsteigend = offen zuerst, absteigend = Guthaben zuerst
        $this->get('/web/abrechnung/konten?sort=betrag&dir=asc');
        $c = $this->content();
        self::assertLessThan(strpos($c, 'Flieger, Paula'), strpos($c, 'Alter Kunde'));
        $this->get('/web/abrechnung/konten?sort=betrag&dir=desc');
        $c = $this->content();
        self::assertLessThan(strpos($c, 'Alter Kunde'), strpos($c, 'Flieger, Paula'));

        // Filter und Sortierung gehen mit zum Kontoauszug und wieder zurück
        $this->get('/web/abrechnung/konten?filter=offen&q=alter&sort=betrag&dir=desc');
        self::assertStringContainsString('/web/abrechnung/konten/k999?filter=offen&amp;q=alter&amp;sort=betrag&amp;dir=desc', $this->content());
        $this->get('/web/abrechnung/konten/k999?filter=offen&q=alter&sort=betrag&dir=desc');
        self::assertStringContainsString('href="/web/abrechnung/konten?filter=offen&amp;q=alter&amp;sort=betrag&amp;dir=desc"', $this->content());

        // Ohne Parameter (Menü): gemerkte Auswahl; „Suche löschen" behält den Filter; „Alle anzeigen" vergisst alles
        self::assertSame(302, $this->get('/web/abrechnung/konten'));
        self::assertSame('/web/abrechnung/konten?filter=offen&q=alter&sort=betrag&dir=desc', $this->client->getResponse()->headers->get('Location'));
        $this->get('/web/abrechnung/konten?filter=offen&q=&sort=betrag&dir=desc');
        self::assertSame(302, $this->get('/web/abrechnung/konten'));
        self::assertSame('/web/abrechnung/konten?filter=offen&sort=betrag&dir=desc', $this->client->getResponse()->headers->get('Location'));
        $this->get('/web/abrechnung/konten?alle=1');
        self::assertSame(200, $this->get('/web/abrechnung/konten'));
        self::assertStringContainsString('Flieger, Paula', $this->content());
        self::assertStringContainsString('Alter Kunde', $this->content());
    }

    /** Kontoauszug, Zahlung im Probebetrieb (zählt nicht) und im Echtbetrieb (zählt), Storno mit Grund, Fehler. */
    public function testPayments(): void
    {
        $conn = $this->em->getConnection();
        $this->import(true);
        $acc = (string) $this->pilot->getId();
        self::assertSame(200, $this->get('/web/abrechnung/konten/' . $acc));
        self::assertStringContainsString('171,00 €', $this->content());
        self::assertStringContainsString('Guthaben', $this->content());

        // Fehler: Betrag, Zukunft, unbekannte Rechnung
        $this->post('/web/abrechnung/konten/' . $acc . '/zahlung', ['datum' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d'), 'betrag' => 'x', 'art' => 'bar', 'rechnung' => '999999']);
        $this->client->followRedirect();
        self::assertStringContainsString('keine gültige Zahl', $this->content());
        self::assertStringContainsString('in der Zukunft', $this->content());
        self::assertStringContainsString('Eine Rechnung 999999 gibt es bei diesem Kunden nicht', $this->content());
        self::assertSame(5, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_ledger_entry'));

        // Probebetrieb: wird gezeigt, zählt nicht
        $this->post('/web/abrechnung/konten/' . $acc . '/zahlung', ['datum' => '2026-12-01', 'betrag' => '50,00', 'art' => 'bar', 'rechnung' => '260001']);
        $this->client->followRedirect();
        self::assertStringContainsString('Probebetrieb: Sie wird angezeigt', $this->content());
        self::assertStringContainsString('Probe – zählt nicht', $this->content());
        self::assertStringContainsString('171,00 €', $this->content());
        $p = $conn->fetchAssociative("SELECT * FROM fres_ledger_entry WHERE source = 'flyres'");
        self::assertSame(['probe', '50.00', (string) $this->invoiceId, 'R260001'], [$p['mode'], $p['amount'], (string) $p['invoice_id'], $p['reference']]);

        // Probebetrieb zurücksetzen nimmt die Probe-Zahlung weg, Altbuchungen bleiben
        $this->post('/web/abrechnung/probe/zuruecksetzen');
        self::assertSame(5, (int) $conn->fetchOne('SELECT COUNT(*) FROM fres_ledger_entry'));

        // Echtbetrieb: zählt; Storno ohne Grund geht nicht, mit Grund schon
        $conn->executeStatement("UPDATE fres_client_billing SET invoice_mode = 'echt' WHERE clientid = ?", [$this->tenant->getId()]);
        $this->post('/web/abrechnung/konten/' . $acc . '/zahlung?filter=guthaben&q=paula', ['datum' => '2026-12-01', 'betrag' => '29', 'art' => 'ueberweisung']);
        self::assertSame('/web/abrechnung/konten/' . $acc . '?filter=guthaben&q=paula', $this->client->getResponse()->headers->get('Location'), 'Auswahl bleibt nach der Zahlung erhalten');
        $this->get('/web/abrechnung/konten/' . $acc);
        self::assertStringContainsString('200,00 €', $this->content());
        $id = (int) $conn->fetchOne("SELECT id FROM fres_ledger_entry WHERE source = 'flyres'");
        $this->post('/web/abrechnung/konten/' . $acc . '/zahlung/' . $id . '/storno', ['grund' => '']);
        self::assertNull($conn->fetchOne('SELECT cancelled_at FROM fres_ledger_entry WHERE id = ?', [$id]));
        $this->post('/web/abrechnung/konten/' . $acc . '/zahlung/' . $id . '/storno', ['grund' => 'doppelt erfasst']);
        $this->client->followRedirect();
        self::assertStringContainsString('storniert', $this->content());
        self::assertStringContainsString('doppelt erfasst', $this->content());
        self::assertStringContainsString('171,00 €', $this->content());
        // Altbuchungen lassen sich nicht stornieren
        $old = (int) $conn->fetchOne("SELECT id FROM fres_ledger_entry WHERE reference = 'K26001'");
        $this->post('/web/abrechnung/konten/' . $acc . '/zahlung/' . $old . '/storno', ['grund' => 'test']);
        self::assertNull($conn->fetchOne('SELECT cancelled_at FROM fres_ledger_entry WHERE id = ?', [$old]));
    }

    /** Fremder Mandant sieht das Konto nicht; ohne Admin-Recht kein Zugang. */
    public function testAccess(): void
    {
        $this->import(true);
        $other = $this->createTenant();
        $this->em->persist((new ClientBilling($other->getId()))->setEnabled(true)->touchBy('test'));
        $this->em->flush();
        $this->loginAs($this->createUser($other, 'fremd', ['ROLE_SYSTEM_ADMIN']));
        self::assertSame(404, $this->get('/web/abrechnung/konten/' . $this->pilot->getId()));
        self::assertSame(404, $this->get('/web/abrechnung/konten/k999'));
        $this->get('/web/abrechnung/konten');
        self::assertStringNotContainsString('Flieger', $this->content());
        $this->post('/web/abrechnung/konten/' . $this->pilot->getId() . '/zahlung', ['datum' => '2026-12-01', 'betrag' => '5', 'art' => 'bar']);
        self::assertSame(5, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fres_ledger_entry'));

        $this->loginAs($this->pilot);
        self::assertSame(403, $this->get('/web/abrechnung/konten'));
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
