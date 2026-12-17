<?php

namespace App\Tests\Integration\Billing;

use App\Billing\InvoiceNumbers;
use App\Tests\DatabaseTestCase;

/** Nummernvergabe: lückenlos je Modus und Jahr, Probe mit „P-", Echt nach der höchsten vorhandenen Nummer, nur in Transaktion. */
final class InvoiceNumbersTest extends DatabaseTestCase
{
    /** Probe- und Echt-Zähler getrennt, Jahreswechsel, Fortsetzung nach Altsystem-Nummern. */
    public function testNumbers(): void
    {
        $cid = $this->createTenant()->getId();
        $conn = $this->em->getConnection();
        $conn->insert('fres_invoice', ['clientid' => $cid, 'number' => '260906', 'doc_type' => 'R', 'invoice_date' => '2026-11-29',
            'net_total' => '1.00', 'gross_total' => '1.19', 'created_at' => '2026-12-01 00:00:00']);
        $n = static::getContainer()->get(InvoiceNumbers::class);
        $d26 = new \DateTimeImmutable('2026-12-17');
        $d27 = new \DateTimeImmutable('2027-01-02');

        $got = $conn->transactional(fn () => [
            $n->next($cid, 'probe', $d26, '{yy}{nnnn}'), $n->next($cid, 'probe', $d26, '{yy}{nnnn}'),
            $n->next($cid, 'echt', $d26, '{yy}{nnnn}'), $n->next($cid, 'echt', $d26, '{yy}{nnnn}'),
            $n->next($cid, 'probe', $d27, '{yy}{nnnn}'), $n->next($cid, 'echt', $d27, '{yy}{nnnn}'),
        ]);
        self::assertSame(['P-260001', 'P-260002', '260907', '260908', 'P-270001', '270001'], $got);

        $this->expectException(\LogicException::class);
        $n->next($cid, 'probe', $d26, '{yy}{nnnn}');
    }

    /** Format und Rücklesen. */
    public function testFormatAndParse(): void
    {
        self::assertSame('R-2026-00012', InvoiceNumbers::format('R-{yyyy}-{nnnnn}', 2026, 12));
        self::assertSame(12, InvoiceNumbers::parse('R-{yyyy}-{nnnnn}', 2026, 'R-2026-00012'));
        self::assertNull(InvoiceNumbers::parse('{yy}{nnnn}', 2026, '250001'));
        self::assertNull(InvoiceNumbers::parse('{yy}{nnnn}', 2026, 'L260001'));
    }
}
