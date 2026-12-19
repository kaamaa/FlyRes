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
        self::assertStringContainsString('Kunde aus dem Altsystem (ohne FlyRes-Zugang)', $this->content());
        self::assertStringContainsString('schuldet noch', $this->content());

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
        $c = strstr($this->content(), '<tbody>');   // nur die Tabelle (oben stehen geöffnete Konten als Reiter)
        self::assertLessThan(strpos($c, 'Flieger, Paula'), strpos($c, 'Alter Kunde'));
        $this->get('/web/abrechnung/konten?sort=betrag&dir=desc');
        $c = strstr($this->content(), '<tbody>');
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

    /**
     * Zahlungseingang: Suche per Rechnungsnummer oder Name wählt das Konto, Zahlung wird gebucht wie auf dem Konto,
     * danach zurück zur leeren Suche (Datum/Art bleiben); „Heute erfasst" mit Summe; Fehler kommen mit den Eingaben zurück.
     */
    public function testPaymentsPage(): void
    {
        $conn = $this->em->getConnection();
        $this->import(true);
        $conn->executeStatement("UPDATE fres_client_billing SET invoice_mode = 'echt' WHERE clientid = ?", [$this->tenant->getId()]);
        $acc = (string) $this->pilot->getId();

        self::assertSame(200, $this->get('/web/abrechnung/zahlungseingang'));
        self::assertStringContainsString('Heute wurde noch keine Zahlung erfasst', $this->content());
        self::assertSelectorTextContains('a.fr-nav.on', 'Zahlungseingang');

        $this->get('/web/abrechnung/zahlungseingang?q=260001');
        self::assertStringContainsString('name="konto" value="' . $acc . '"', $this->content(), 'Rechnungsnummer findet den Kunden');
        self::assertStringContainsString('name="rechnung" value="260001"', $this->content());
        $this->get('/web/abrechnung/zahlungseingang?q=flieger');
        self::assertStringContainsString('name="konto" value="' . $acc . '"', $this->content(), 'ein Treffer: Kunde gleich gewählt');
        $this->get('/web/abrechnung/zahlungseingang?q=gibtsnicht');
        self::assertStringContainsString('gibt es keine abgeschlossene Rechnung und keinen Kunden', $this->content());

        // Fehler: zurück mit Konto und Eingaben
        $this->post('/web/abrechnung/zahlungseingang', ['konto' => $acc, 'name' => 'Flieger, Paula', 'betrag' => 'x', 'datum' => '2026-12-01', 'art' => 'bar']);
        self::assertStringContainsString('konto=' . $acc, (string) $this->client->getResponse()->headers->get('Location'));

        $this->post('/web/abrechnung/zahlungseingang', ['konto' => $acc, 'name' => 'Flieger, Paula', 'betrag' => '25,50', 'datum' => '2026-12-01', 'art' => 'lastschrift', 'rechnung' => '260001']);
        $loc = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringNotContainsString('konto=', $loc, 'nach dem Speichern zurück zur leeren Suche');
        self::assertStringContainsString('art=lastschrift', $loc);
        $this->client->followRedirect();
        self::assertStringContainsString('Zahlung über 25,50 € für Flieger, Paula erfasst', $this->content());
        self::assertStringContainsString('Heute erfasst (1)', $this->content());
        self::assertStringContainsString('25,50 €', $this->content());
        self::assertSame(['25.50', 'echt', 'R260001'], array_values($conn->fetchAssociative("SELECT amount, mode, reference FROM fres_ledger_entry WHERE source = 'flyres'")));
    }

    /**
     * Offene Posten: älteste Rechnung zuerst ausgeglichen, Zahlung mit Rechnungsnummer zuerst dorthin; Rest bis 5 €
     * ausbuchen (mit Grund), darüber nicht; Guthaben auszahlen höchstens bis zum Guthaben; Liste, CSV, Status am Beleg.
     */
    public function testOpenItemsWriteOffAndRefund(): void
    {
        $conn = $this->em->getConnection();
        $cid = $this->tenant->getId();
        $this->import(true);                     // Kontostand 171,00
        $conn->executeStatement("UPDATE fres_client_billing SET invoice_mode = 'echt' WHERE clientid = ?", [$cid]);
        $acc = (string) $this->pilot->getId();
        $inv = function (string $nr, string $date, string $gross) use ($conn, $cid): int {
            $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => $nr, 'doc_type' => 'R', 'invoice_date' => $date, 'due_date' => $date,
                'account_id' => $this->pilot->getId(), 'name1' => 'Paula Flieger', 'net_total' => $gross, 'gross_total' => $gross, 'source' => 'flyres', 'created_at' => $date . ' 10:00:00']);
            $id = (int) $conn->lastInsertId();
            $conn->insert('fres_ledger_entry', ['clientid' => $cid, 'account_id' => $this->pilot->getId(), 'entry_date' => $date, 'kind' => 'rechnung',
                'amount' => '-' . $gross, 'reference' => 'R' . $nr, 'invoice_id' => $id, 'mode' => 'echt', 'created_at' => $date . ' 10:00:00']);

            return $id;
        };
        $r2 = $inv('260002', '2026-11-01', '200.00');   // 171 Guthaben reichen nicht ganz → 29,00 offen

        self::assertSame(200, $this->get('/web/abrechnung/konten/' . $acc));
        $c = $this->content();
        self::assertStringContainsString('Was ist noch offen?', $c);
        self::assertStringContainsString('Offen ist 1 Rechnung vom 01.11.2026', $c);
        self::assertStringContainsString('überfällig', $c);
        self::assertStringContainsString('<b>29,00</b>', $c);

        // Teilzahlung auf diese Rechnung → 3,00 Rest; über 5 € Rest ausbuchen geht nicht
        $this->post('/web/abrechnung/konten/' . $acc . '/zahlung', ['datum' => '2026-12-01', 'betrag' => '26', 'art' => 'ueberweisung', 'rechnung' => '260002']);
        $r3 = $inv('260003', '2026-12-02', '100.00');
        $p = static fn (int $invoiceId) => (int) static::getContainer()->get('doctrine')->getConnection()->fetchOne("SELECT id FROM fres_ledger_entry WHERE invoice_id = ? AND kind = 'rechnung'", [$invoiceId]);
        $this->post('/web/abrechnung/konten/' . $acc . '/ausbuchen/' . $p($r3), ['grund' => 'zu viel', 'art' => 'rest']);
        $this->client->followRedirect();
        self::assertStringContainsString('Erlassen geht nur bis 5,00 € Rest', $this->content());
        self::assertStringContainsString('<b>3,00</b>', $this->content());

        // ohne Grund nicht, mit Grund schon → Rechnung bezahlt
        $this->post('/web/abrechnung/konten/' . $acc . '/ausbuchen/' . $p($r2), ['grund' => '', 'art' => 'rest']);
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM fres_ledger_entry WHERE kind = 'korrektur'"));
        $this->post('/web/abrechnung/konten/' . $acc . '/ausbuchen/' . $p($r2), ['grund' => 'Rundungsdifferenz', 'art' => 'rest']);
        $wo = $conn->fetchAssociative("SELECT amount, invoice_id FROM fres_ledger_entry WHERE kind = 'korrektur'");
        self::assertSame(['3.00', $r2], [$wo['amount'], (int) $wo['invoice_id']]);
        self::assertSame(200, $this->get('/web/abrechnung/rechnungen/' . $r2));
        self::assertStringContainsString('<b>Zahlung:</b> bezahlt', $this->content());
        self::assertSame(200, $this->get('/web/abrechnung/rechnungen/' . $r3));
        self::assertStringContainsString('offen 100,00 €', $this->content());

        // Offene Posten: nur noch R260003, auch als CSV
        self::assertSame(200, $this->get('/web/abrechnung/offene-posten'));
        self::assertStringContainsString('R260003', $this->content());
        self::assertStringNotContainsString('R260002', $this->content());
        self::assertStringContainsString('2 offene Rechnungen, zusammen 159,50 €', $this->content(), 'dazu der Altkunde mit R150007');
        $this->get('/web/abrechnung/offene-posten?format=csv');
        self::assertStringContainsString('Flieger, Paula;1234;R260003;2026-12-02;2026-12-02;100,00;0,00;100,00;', $this->client->getResponse()->getContent());

        // Forderung ausbuchen: nur mit Bestätigung; danach ausgeglichen, in der Liste „Ausgebucht" (auch CSV), stornierbar
        $this->post('/web/abrechnung/konten/' . $acc . '/ausbuchen/' . $p($r3), ['grund' => 'Firma aufgelöst', 'art' => 'forderung']);
        $this->client->followRedirect();
        self::assertStringContainsString('Bitte bestätige, dass der Betrag uneinbringlich ist', $this->content());
        $this->post('/web/abrechnung/konten/' . $acc . '/ausbuchen/' . $p($r3), ['grund' => 'Firma aufgelöst', 'art' => 'forderung', 'bestaetigt' => '1']);
        $this->client->followRedirect();
        self::assertStringContainsString('Forderung ausgebucht', $this->content());
        self::assertSame(200, $this->get('/web/abrechnung/ausgebucht'));
        $c = $this->content();
        self::assertStringContainsString('Firma aufgelöst', $c);
        self::assertStringContainsString('Rundungsdifferenz', $c);
        self::assertStringContainsString('2 Buchungen, zusammen 103,00 €', $c);
        $this->get('/web/abrechnung/ausgebucht?format=csv');
        self::assertStringContainsString(';Flieger, Paula;1234;R260003;Forderung ausgebucht;100,00;Firma aufgelöst;', $this->client->getResponse()->getContent());
        $bd = (int) $conn->fetchOne("SELECT id FROM fres_ledger_entry WHERE text LIKE 'Forderung%'");
        $this->post('/web/abrechnung/konten/' . $acc . '/zahlung/' . $bd . '/storno', ['grund' => 'doch bezahlt']);
        self::assertSame(200, $this->get('/web/abrechnung/rechnungen/' . $r3));
        self::assertStringContainsString('offen 100,00 €', $this->content(), 'nach Storno wieder offen');

        // Auszahlung: ohne Guthaben nicht; nach Überzahlung höchstens das Guthaben
        $this->post('/web/abrechnung/konten/' . $acc . '/auszahlung', ['datum' => '2026-12-03', 'betrag' => '10', 'art' => 'ueberweisung']);
        $this->client->followRedirect();
        self::assertStringContainsString('Es können höchstens 0,00 € ausgezahlt werden', $this->content());
        $this->post('/web/abrechnung/konten/' . $acc . '/zahlung', ['datum' => '2026-12-03', 'betrag' => '150', 'art' => 'bar']);
        $this->post('/web/abrechnung/konten/' . $acc . '/auszahlung', ['datum' => '2026-12-03', 'betrag' => '60', 'art' => 'ueberweisung']);
        self::assertSame(50.0, (float) $conn->fetchOne("SELECT SUM(amount) FROM fres_ledger_entry WHERE clientid = ? AND account_id = ? AND cancelled_at IS NULL", [$cid, $acc]));
        $this->post('/web/abrechnung/konten/' . $acc . '/auszahlung', ['datum' => '2026-12-03', 'betrag' => '50', 'art' => 'ueberweisung']);
        $this->client->followRedirect();
        self::assertStringContainsString('Auszahlung erfasst', $this->content());
        self::assertStringContainsString('Guthaben ausgezahlt', $this->content());
        self::assertStringContainsString('ausgeglichen', $this->content());
    }

    /** Altbuchungen ohne Kundennummer: Zeile „ohne Kundennummer" in der Übersicht führt zum Sammelposten (kein 404). */
    public function testEntriesWithoutCustomerNumber(): void
    {
        $conn = $this->em->getConnection();
        $conn->insert('fres_ledger_entry', ['clientid' => $this->tenant->getId(), 'entry_date' => '2017-04-05', 'kind' => 'rechnung',
            'amount' => '-2250.00', 'reference' => 'R170196', 'mode' => 'echt', 'source' => 'altsystem', 'legacy_key' => 'x1', 'created_at' => '2026-12-17 10:00:00']);
        self::assertSame(200, $this->get('/web/abrechnung/konten'));
        self::assertStringContainsString('href="/web/abrechnung/konten/k"', $this->content());
        self::assertSame(200, $this->get('/web/abrechnung/konten/k'));
        self::assertStringContainsString('Sammelposten ohne Kundennummer', $this->content());
        self::assertStringContainsString('-2.250,00 €', $this->content());
        self::assertSame(200, $this->get('/web/abrechnung/offene-posten'));
        self::assertStringContainsString('ohne Kundennummer', $this->content());
    }

    /**
     * Geöffnete Reiter: jedes angesehene Konto bekommt einen, höchstens 6 (der am längsten nicht angesehene fällt weg),
     * Reihenfolge bleibt; × schließt, beim gerade offenen geht es zur Liste.
     */
    public function testOpenTabs(): void
    {
        $this->import(true);
        $conn = $this->em->getConnection();
        $cid = $this->tenant->getId();
        $ids = [];
        foreach (range(1, 7) as $n) {
            $u = $this->createUser($this->tenant, 'kunde' . $n);
            $conn->executeStatement('UPDATE FRes_accounts SET lastname = ?, firstname = ? WHERE id = ?', ['Kunde' . $n, 'Karl', $u->getId()]);
            $conn->insert('fres_ledger_entry', ['clientid' => $cid, 'account_id' => $u->getId(), 'entry_date' => '2026-01-01', 'kind' => 'zahlung',
                'amount' => '5.00', 'mode' => 'echt', 'source' => 'altsystem', 'legacy_key' => 'tab-' . $n, 'created_at' => '2026-12-17 10:00:00']);
            $ids[$n] = $u->getId();
        }
        $tabs = function (): array {
            preg_match_all('#<a class="fr-tablink" href="/web/abrechnung/konten/(\w+)"#', $this->content(), $m);

            return $m[1];
        };

        foreach ([1, 2, 3, 4, 5, 6] as $n) {
            $this->get('/web/abrechnung/konten/' . $ids[$n]);
        }
        $this->get('/web/abrechnung/konten/' . $ids[1]);   // Kunde 1 nochmal ansehen → nicht mehr der älteste
        $this->get('/web/abrechnung/konten/' . $ids[7]);   // siebter: Kunde 2 (am längsten nicht angesehen) fällt weg
        self::assertSame(array_map('strval', [$ids[1], $ids[3], $ids[4], $ids[5], $ids[6], $ids[7]]), $tabs());
        self::assertStringContainsString('Kunde7, Karl', $this->content());

        // Liste zeigt dieselben Reiter
        $this->get('/web/abrechnung/konten?filter=');
        self::assertCount(6, $tabs());

        // × an einem anderen Reiter: zurück zur Seite; am gerade offenen: zur Liste
        $this->post('/web/reiter/schliessen', ['bereich' => 'konten', 'key' => (string) $ids[3], 'zurueck' => '/web/abrechnung/konten/' . $ids[7], 'aktiv' => '0']);
        self::assertSame('/web/abrechnung/konten/' . $ids[7], $this->client->getResponse()->headers->get('Location'));
        $this->post('/web/reiter/schliessen', ['bereich' => 'konten', 'key' => (string) $ids[7], 'zurueck' => '/web/abrechnung/konten/' . $ids[7], 'aktiv' => '1']);
        self::assertSame('/web/abrechnung/konten', $this->client->getResponse()->headers->get('Location'));
        $this->get('/web/abrechnung/konten?filter=');
        self::assertSame(array_map('strval', [$ids[1], $ids[4], $ids[5], $ids[6]]), $tabs());

        // Fremde Rücksprung-Adressen werden nicht befolgt, unbekannter Bereich → 404
        $this->post('/web/reiter/schliessen', ['bereich' => 'konten', 'key' => (string) $ids[1], 'zurueck' => 'https://boese.example/x']);
        self::assertSame('/web/abrechnung/konten', $this->client->getResponse()->headers->get('Location'));
        self::assertSame(404, $this->post('/web/reiter/schliessen', ['bereich' => 'gibtsnicht', 'key' => '1']));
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
