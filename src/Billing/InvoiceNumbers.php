<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use Doctrine\DBAL\Connection;

/**
 * Vergibt Belegnummern lückenlos und ohne Doppelte: Zähler je Mandant, Modus und Jahr (fres_invoice_counter),
 * hochgezählt unter Zeilensperre in der laufenden Transaktion des Abschlusses. Probe-Nummern bekommen „P-" vorn
 * und einen eigenen Zähler. Ein neuer Echt-Zähler beginnt nach der höchsten schon vorhandenen Nummer des Jahres
 * (z. B. aus dem Altsystem), damit nie eine Nummer doppelt vergeben wird.
 */
final class InvoiceNumbers
{
    public const PROBE_PREFIX = 'P-';

    /** Bekommt die Datenbank. */
    public function __construct(private readonly Connection $conn)
    {
    }

    /** Zieht die nächste Nummer – nur innerhalb einer Transaktion (sonst wäre die Sperre wirkungslos). */
    public function next(int $cid, string $mode, \DateTimeImmutable $date, string $format): string
    {
        if (!$this->conn->isTransactionActive()) {
            throw new \LogicException('Belegnummern nur innerhalb einer Transaktion vergeben.');
        }
        $year = (int) $date->format('Y');
        $start = $mode === ClientBilling::MODE_REAL ? $this->highestExisting($cid, $year, $format) : 0;
        $this->conn->executeStatement('INSERT INTO fres_invoice_counter (clientid, mode, year, last_no) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE last_no = last_no', [$cid, $mode, $year, $start]);
        $last = (int) $this->conn->fetchOne('SELECT last_no FROM fres_invoice_counter WHERE clientid = ? AND mode = ? AND year = ? FOR UPDATE', [$cid, $mode, $year]);
        $this->conn->executeStatement('UPDATE fres_invoice_counter SET last_no = ? WHERE clientid = ? AND mode = ? AND year = ?', [$last + 1, $cid, $mode, $year]);

        return ($mode === ClientBilling::MODE_REAL ? '' : self::PROBE_PREFIX) . self::format($format, $year, $last + 1);
    }

    /** Setzt das Format ein: {yyyy}/{yy} = Jahr, {n…} = laufende Nummer mit so vielen Stellen wie n. */
    public static function format(string $format, int $year, int $no): string
    {
        $out = str_replace(['{yyyy}', '{yy}'], [(string) $year, substr((string) $year, -2)], $format);

        return (string) preg_replace_callback('/\{(n+)\}/', static fn ($m) => str_pad((string) $no, strlen($m[1]), '0', STR_PAD_LEFT), $out);
    }

    /** Liefert die laufende Nummer aus einer Belegnummer im Format (null, wenn sie nicht passt). */
    public static function parse(string $format, int $year, string $number): ?int
    {
        $re = preg_quote(str_replace(['{yyyy}', '{yy}'], [(string) $year, substr((string) $year, -2)], $format), '/');
        $re = (string) preg_replace_callback('/\\\\\{(n+)\\\\\}/', static fn ($m) => '(\d{' . strlen($m[1]) . ',})', $re);

        return preg_match('/^' . $re . '$/', $number, $m) ? (int) $m[1] : null;
    }

    /** Höchste vorhandene laufende Nummer des Jahres im Format (echte Belege, auch aus dem Altsystem). */
    private function highestExisting(int $cid, int $year, string $format): int
    {
        $max = 0;
        foreach ($this->conn->fetchFirstColumn("SELECT number FROM fres_invoice WHERE clientid = ? AND mode = 'echt' AND number IS NOT NULL", [$cid]) as $nr) {
            $max = max($max, self::parse($format, $year, (string) $nr) ?? 0);
        }

        return $max;
    }
}
