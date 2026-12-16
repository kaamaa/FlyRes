<?php

namespace App\Tests\Integration\Legacy;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\FlightType;
use App\Entity\FresAccounts;
use App\Entity\FresClient;
use App\Legacy\InvoiceImporter;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\DbfWriter;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Übernahme der Altsystem-Belege: Köpfe, Positionen, Kundenkonto (über Flug bzw. Kundennummer), Dateien ins
 * Rechnungsarchiv (letzte PDF-Fassung, Mail-Kopie, XML), Entwürfe/gelöschte nicht, Wiederholung ohne Überschreiben.
 */
final class LegacyInvoiceImportTest extends DatabaseTestCase
{
    private FresClient $tenant;
    private FresAccounts $pilot;
    private FresAccounts $other;
    private string $dir;
    private string $archiveDir;

    /** Altsystem mit vier Belegen (Rechnung, Storno, Entwurf, gelöschte) und Dateien. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $cid = $this->tenant->getId();
        $this->pilot = $this->createUser($this->tenant, 'pilot');
        $this->other = $this->createUser($this->tenant, 'anderer');
        $type = (new FlightType($cid, 'C', 'Charter'))->setRateKind('charter')->touchBy('test');
        $this->em->persist($type);
        $this->em->persist((new AccountBilling($this->other->getId(), $cid))->setLegacyCustomerNumber('1234'));
        $this->em->flush();
        $plane = $this->createAircraft($this->tenant, 'D-EASH');
        // übernommener Flug 500 gehört zu Rechnung 260001 und ist auf den Piloten abgerechnet
        $this->em->getConnection()->insert('fres_flight', ['clientid' => $cid, 'aircraft_id' => $plane->getId(), 'flight_type_id' => $type->getId(), 'pilot_account_id' => $this->pilot->getId(),
            'flight_date' => '2026-03-01', 'takeoff_utc' => '2026-03-01 09:00:00', 'landing_utc' => '2026-03-01 10:00:00',
            'offblock_utc' => '2026-03-01 08:57:00', 'onblock_utc' => '2026-03-01 10:02:00', 'flight_minutes' => 60, 'block_minutes' => 65,
            'dep_icao' => 'EDFV', 'arr_icao' => 'EDFV', 'landings' => 1, 'status' => 'abgerechnet', 'source' => 'altsystem', 'legacy_flight_no' => 500, 'legacy_invoice_no' => '260001',
            'created_at' => '2026-12-01 00:00:00', 'created_by' => 'test']);

        $this->dir = sys_get_temp_dir() . '/flyres-rech-' . bin2hex(random_bytes(4));
        foreach (['daten', 'RECHNUNGSARCHIV', 'MAIL2SEND', 'OUTBOUND'] as $d) {
            mkdir($this->dir . '/' . $d, 0777, true);
        }
        $h = ['ART', 'NR', 'DATUM', 'KUNDE', 'BEZEICHNUNG', 'SUBJECT', 'ANREDE', 'BEZ1', 'BEZ2', 'ZHD', 'STRASSE', 'PLZ', 'ORT', 'LAND', 'NETTOSUMME', 'BRUTTOSUMME', 'STORNOFUER'];
        $row = static fn (array $o) => $o + ['DATUM' => '20260310', 'KUNDE' => '1234', 'BEZEICHNUNG' => 'Flugrechnung', 'SUBJECT' => '', 'ANREDE' => 'Herrn',
            'BEZ1' => 'Pilot Test', 'BEZ2' => '', 'ZHD' => '', 'STRASSE' => 'Weg 1', 'PLZ' => '67547', 'ORT' => 'Worms', 'LAND' => 'D', 'STORNOFUER' => ''];
        DbfWriter::write($this->dir . '/daten/rechkopf.DBF', $h, [
            $row(['ART' => 'R', 'NR' => '260001', 'NETTOSUMME' => '100.00', 'BRUTTOSUMME' => '119.00']),
            $row(['ART' => 'T', 'NR' => '260002', 'DATUM' => '20260315', 'NETTOSUMME' => '-100.00', 'BRUTTOSUMME' => '-119.00', 'STORNOFUER' => '260001']),
            $row(['ART' => 'R', 'NR' => '150007', 'DATUM' => '20150110', 'NETTOSUMME' => '50.00', 'BRUTTOSUMME' => '59.50']),
            $row(['ART' => 'R', 'NR' => '@28415', 'NETTOSUMME' => '1.00', 'BRUTTOSUMME' => '1.19']),
            $row(['ART' => 'R', 'NR' => '260099', 'NETTOSUMME' => '1.00', 'BRUTTOSUMME' => '1.19', '_deleted' => '1']),
        ]);
        $p = ['NR', 'POSNR', 'PA', 'ARTIKEL1', 'ARTIKEL2', 'MENGE', 'EINHEIT', 'EP', 'RABATT', 'MWST', 'GP', 'GPB', 'DATUM', 'KENNUNG', 'FLUGNR'];
        $pos = static fn (array $o) => $o + ['ARTIKEL1' => 'Flugzeit', 'ARTIKEL2' => '', 'EINHEIT' => 'Min.', 'RABATT' => '0.00', 'MWST' => '19.00', 'DATUM' => '20260301', 'KENNUNG' => 'EASH', 'FLUGNR' => ''];
        DbfWriter::write($this->dir . '/daten/rechposi.DBF', $p, [
            $pos(['NR' => '260001', 'POSNR' => '2', 'PA' => 'LD', 'ARTIKEL1' => 'Landung EDFV', 'MENGE' => '1', 'EINHEIT' => 'Ldg.', 'EP' => '10.00000', 'GP' => '10.00', 'GPB' => '11.90', 'FLUGNR' => '500']),
            $pos(['NR' => '260001', 'POSNR' => '1', 'PA' => 'F1', 'MENGE' => '60', 'EP' => '1.50000', 'GP' => '90.00', 'GPB' => '107.10', 'FLUGNR' => '500']),
            $pos(['NR' => '260002', 'POSNR' => '1', 'PA' => 'F1', 'MENGE' => '60', 'EP' => '1.66667', 'GP' => '100.00', 'GPB' => '119.00', 'FLUGNR' => '500']),
            $pos(['NR' => '150007', 'POSNR' => '1', 'PA' => 'MA', 'ARTIKEL1' => 'Kartenmaterial', 'MENGE' => '1', 'EINHEIT' => 'Stück', 'EP' => '50.00000', 'GP' => '50.00', 'GPB' => '59.50', 'KENNUNG' => '']),
            $pos(['NR' => '@28415', 'POSNR' => '1', 'PA' => 'MA', 'MENGE' => '1', 'EP' => '1.00000', 'GP' => '1.00', 'GPB' => '1.19']),
        ]);
        file_put_contents($this->dir . '/RECHNUNGSARCHIV/Rechnung260001-Version000000.pdf', '%PDF alt');
        file_put_contents($this->dir . '/RECHNUNGSARCHIV/Rechnung260001-Version000001.pdf', '%PDF neu');
        file_put_contents($this->dir . '/MAIL2SEND/T260002.pdf', '%PDF storno');
        file_put_contents($this->dir . '/OUTBOUND/XR260001 .xml', '<xml/>');
        file_put_contents($this->dir . '/RECHNUNGSARCHIV/LieferscheinL26000-Version000000.pdf', '%PDF ohne Beleg');

        $this->archiveDir = static::getContainer()->getParameter('kernel.cache_dir') . '/invoices';
        (new Filesystem())->remove($this->archiveDir);
    }

    /** Räumt Altsystem-Testdateien und Test-Archiv weg. */
    protected function tearDown(): void
    {
        (new Filesystem())->remove([$this->dir, $this->archiveDir]);
        parent::tearDown();
    }

    /** Führt die Übernahme aus. */
    private function run_(bool $write): array
    {
        return static::getContainer()->get(InvoiceImporter::class)->run($this->tenant->getId(), $this->dir, $write, 'test', ['1234' => $this->other->getId()]);
    }

    /** Liefert die Belege des Mandanten nach Nummer. */
    private function invoices(): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT * FROM fres_invoice WHERE clientid = ?', [$this->tenant->getId()]) as $r) {
            $out[$r['number']] = $r;
        }

        return $out;
    }

    /** Probelauf schreibt nichts, Übernahme alles; Wiederholung ändert nichts an den Dateien. */
    public function testImport(): void
    {
        $dry = $this->run_(false);
        self::assertSame(3, $dry['stats']['belege'], 'ohne Entwurf und gelöschten');
        self::assertSame([], $this->invoices());
        self::assertDirectoryDoesNotExist($this->archiveDir . '/' . $this->tenant->getId());

        $res = $this->run_(true);
        self::assertSame(['belege' => 3, 'positionen' => 4, 'neu' => 3, 'mit Konto (über Flüge)' => 1, 'mit Konto (über Kundennummer)' => 2,
            'mit PDF (Archiv)' => 1, 'mit PDF (Mail-Kopie)' => 1, 'ohne PDF' => 1, 'mit XML' => 1, 'Positionen mit Flug verknüpft' => 3],
            array_intersect_key($res['stats'], array_flip(['belege', 'positionen', 'neu', 'mit Konto (über Flüge)', 'mit Konto (über Kundennummer)',
                'mit PDF (Archiv)', 'mit PDF (Mail-Kopie)', 'ohne PDF', 'mit XML', 'Positionen mit Flug verknüpft'])));
        self::assertSame(1, $res['stats']['Summe Positionen ≠ Kopf: Gegenbeleg (Positionen mit umgekehrtem Vorzeichen)']);
        self::assertSame(['L26000'], $res['orphanFiles']['archiv']);

        $inv = $this->invoices();
        self::assertEqualsCanonicalizing(['150007', '260001', '260002'], array_map('strval', array_keys($inv)));
        $r = $inv['260001'];
        self::assertSame([$this->pilot->getId(), 'R', '2026-03-10', '100.00', '119.00', 'Pilot Test', 'Worms', 'altsystem'],
            [(int) $r['account_id'], $r['doc_type'], $r['invoice_date'], $r['net_total'], $r['gross_total'], $r['name1'], $r['city'], $r['source']]);
        $cid = $this->tenant->getId();
        self::assertSame("{$cid}/2026/R260001.pdf", $r['pdf_path']);
        self::assertSame(hash('sha256', '%PDF neu'), $r['pdf_sha256'], 'letzte Fassung');
        self::assertSame('%PDF neu', file_get_contents($this->archiveDir . '/' . $r['pdf_path']));
        self::assertSame("{$cid}/2026/R260001.xml", $r['xml_path']);
        self::assertSame((int) $this->other->getId(), (int) $inv['150007']['account_id'], 'über Kundennummer');
        self::assertNull($inv['150007']['pdf_path']);
        self::assertSame(['T', '260001', "{$cid}/2026/T260002.pdf"], [$inv['260002']['doc_type'], $inv['260002']['cancels_number'], $inv['260002']['pdf_path']]);

        $lines = $this->em->getConnection()->fetchAllAssociative('SELECT position, kind, quantity, unit_price, net, legacy_flight_no, flight_id FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position', [$r['id']]);
        self::assertSame([1, 'F1', '60.000', '1.50000', '90.00', 500], [(int) $lines[0]['position'], $lines[0]['kind'], $lines[0]['quantity'], $lines[0]['unit_price'], $lines[0]['net'], (int) $lines[0]['legacy_flight_no']]);
        self::assertNotNull($lines[0]['flight_id']);
        self::assertSame('LD', $lines[1]['kind'], 'nach Positionsnummer sortiert');

        // Wiederholung: gleiche Zahlen, keine Doppelten; eine veränderte Altsystem-Datei überschreibt nichts
        file_put_contents($this->dir . '/RECHNUNGSARCHIV/Rechnung260001-Version000001.pdf', '%PDF manipuliert');
        $again = $this->run_(true);
        self::assertSame(3, $again['stats']['aktualisiert']);
        self::assertSame(1, $again['stats']['Datei-Konflikte (andere Datei schon hinterlegt)']);
        self::assertSame('%PDF neu', file_get_contents($this->archiveDir . '/' . $r['pdf_path']));
        self::assertSame(hash('sha256', '%PDF neu'), $this->invoices()['260001']['pdf_sha256']);
        self::assertSame(4, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id WHERE i.clientid = ?', [$cid]));
    }

    /** Erklärung von Summen-Abweichungen. */
    public function testSumCheck(): void
    {
        self::assertNull(InvoiceImporter::sumCheck('R', 100.004, 100.0));
        self::assertStringContainsString('Gegenbeleg', InvoiceImporter::sumCheck('T', 100.0, -100.0));
        self::assertStringContainsString('Lieferschein', InvoiceImporter::sumCheck('L', 50.0, 0.0));
        self::assertStringContainsString('Rundung', InvoiceImporter::sumCheck('R', 100.3, 100.0));
        self::assertStringContainsString('ungeklärt', InvoiceImporter::sumCheck('R', 150.0, 100.0));
    }
}
