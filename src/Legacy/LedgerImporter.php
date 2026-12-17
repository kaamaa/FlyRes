<?php

namespace App\Legacy;

use Doctrine\DBAL\Connection;

/**
 * Übernahme des Hauptbuchs (hptbuch) als Kundenkonto (fres_ledger_entry, Herkunft „altsystem", Modus „echt"):
 *  - RA1 Rechnungsausgang → Buchung „rechnung" mit −Brutto, verknüpft mit dem übernommenen Beleg (Art + Nummer);
 *  - ZEU Überweisung / ZEB bar → „zahlung" mit +Brutto; VDE Vortrag → „vortrag" mit dem Betrag wie gebucht.
 * Kontostand = Summe – genau wie im Altsystem (geprüft 2026-12-17: Vortrag wird addiert).
 * Konto über die Kundennummer (wie bei der Belegübernahme, inkl. zweiter Nummern derselben Person); Altkunden ohne
 * FlyRes-Konto behalten nur die Kundennummer. Wiederholbar: Schlüssel je Buchung (BUCHNR/ART/BELEGNR), vorhandene
 * werden aktualisiert – so kann bis zur Umstellung immer wieder nachgezogen werden.
 */
final class LedgerImporter
{
    /** Buchungen je Schreib-Paket. */
    private const CHUNK = 500;

    /** Bekommt die Datenbank. */
    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Führt Probelauf oder Übernahme aus.
     * @param array<string, int> $customers Altsystem-Kundennummer => Konto-ID
     * @return array<string, mixed> Zahlen für den Bericht
     */
    public function run(int $cid, string $dir, bool $write, string $user, array $customers): array
    {
        $valid = array_flip(array_map('intval', $this->conn->fetchFirstColumn('SELECT id FROM FRes_accounts WHERE clientid = ?', [$cid])));
        $customers = array_filter($customers, static fn ($a) => isset($valid[(int) $a]));
        $invoices = [];
        foreach ($this->conn->fetchAllAssociative("SELECT id, doc_type, number FROM fres_invoice WHERE clientid = ? AND source = 'altsystem'", [$cid]) as $r) {
            $invoices[$r['doc_type'] . $r['number']] = (int) $r['id'];
        }

        $st = ['Buchungen' => 0, 'Rechnungen' => 0, 'Zahlungen Überweisung' => 0, 'Zahlungen bar' => 0, 'Vorträge' => 0,
            'übersprungen (ohne Art/Datum)' => 0, 'Rechnung ohne übernommenen Beleg' => 0, 'mit Konto' => 0, 'ohne Konto (nur Kundennummer)' => 0];
        $sums = ['rechnung' => 0.0, 'zahlung' => 0.0, 'vortrag' => 0.0];
        $balance = [];
        $rows = [];
        $keys = [];
        $now = date('Y-m-d H:i:s');
        foreach ((new DbfReader($dir . '/daten/hptbuch.DBF'))->rows(['ART', 'BRUTTO', 'BELEGDATUM', 'BUTEXT', 'KNR', 'BELEGNR', 'BUCHNR', 'RECHART']) as $x) {
            $art = trim((string) $x['ART']);
            $date = FlightSource::date((string) $x['BELEGDATUM']);
            $kind = match ($art) { 'RA1' => 'rechnung', 'ZEU', 'ZEB' => 'zahlung', 'VDE' => 'vortrag', default => null };
            if ($kind === null || $date === '') {
                $st['übersprungen (ohne Art/Datum)']++;
                continue;
            }
            $brutto = round((float) $x['BRUTTO'], 2);
            $amount = $kind === 'rechnung' ? -$brutto : $brutto;
            $knr = trim((string) $x['KNR']);
            $beleg = trim((string) $x['BELEGNR']);
            $key = trim((string) $x['BUCHNR']) . '/' . $art . '/' . $beleg;
            // doppelte Schlüssel (2 Fälle mit gleicher Buchungsnummer) eindeutig machen – Reihenfolge der Datei ist fest
            $n = $keys[$key] = ($keys[$key] ?? 0) + 1;
            if ($n > 1) {
                $key .= '#' . $n;
            }
            $invoiceId = null;
            if ($kind === 'rechnung') {
                $invoiceId = $invoices[trim((string) $x['RECHART']) . preg_replace('/^[A-Z]+/', '', $beleg)] ?? null;
                if ($invoiceId === null) {
                    $st['Rechnung ohne übernommenen Beleg']++;
                }
            }
            $acc = $knr !== '' ? ($customers[$knr] ?? null) : null;
            $st[$acc ? 'mit Konto' : 'ohne Konto (nur Kundennummer)']++;
            $st['Buchungen']++;
            $st[match ($art) { 'RA1' => 'Rechnungen', 'ZEU' => 'Zahlungen Überweisung', 'ZEB' => 'Zahlungen bar', default => 'Vorträge' }]++;
            $sums[$kind] += $amount;
            $who = $acc ? 'A' . $acc : 'K' . $knr;
            $balance[$who] = ($balance[$who] ?? 0) + $amount;
            $text = trim((string) $x['BUTEXT']);
            $rows[] = [$cid, $acc, $knr !== '' ? mb_substr($knr, 0, 20) : null, $date, $kind,
                match ($art) { 'ZEU' => 'ueberweisung', 'ZEB' => 'bar', default => null },
                number_format($amount, 2, '.', ''), $text !== '' ? mb_substr($text, 0, 255) : null, $beleg !== '' ? mb_substr($beleg, 0, 30) : null,
                $invoiceId, 'echt', 'altsystem', mb_substr($key, 0, 40), $now, $user];
        }
        try {
            $existing = (int) $this->conn->fetchOne("SELECT COUNT(*) FROM fres_ledger_entry WHERE clientid = ? AND source = 'altsystem'", [$cid]);
        } catch (\Doctrine\DBAL\Exception\TableNotFoundException $e) {
            if ($write) {
                throw $e;
            }
            $existing = 0; // Probelauf vor dem SQL-Skript
        }
        if ($write) {
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                $this->writeChunk($chunk);
            }
        }
        $g = array_filter($balance, static fn ($b) => $b > 0.005);
        $o = array_filter($balance, static fn ($b) => $b < -0.005);
        $noAcc = array_filter($balance, static fn ($b, $k) => $k[0] === 'K' && abs($b) > 0.005, ARRAY_FILTER_USE_BOTH);

        return ['write' => $write, 'stats' => $st + ['schon vorhanden (vorher)' => $existing], 'sums' => $sums,
            'credit' => [count($g), array_sum($g)], 'open' => [count($o), array_sum($o)],
            'noAccount' => array_map(static fn ($b) => round($b, 2), $noAcc)];
    }

    /** Schreibt ein Paket (neu oder aktualisiert, Schlüssel legacy_key) in einer Transaktion. */
    private function writeChunk(array $rows): void
    {
        $cols = ['clientid', 'account_id', 'customer_number', 'entry_date', 'kind', 'method', 'amount', 'text', 'reference',
            'invoice_id', 'mode', 'source', 'legacy_key', 'created_at', 'created_by'];
        $update = ['account_id', 'customer_number', 'entry_date', 'kind', 'method', 'amount', 'text', 'reference', 'invoice_id'];
        $sql = 'INSERT INTO fres_ledger_entry (' . implode(', ', $cols) . ') VALUES '
            . implode(', ', array_fill(0, count($rows), '(' . implode(', ', array_fill(0, count($cols), '?')) . ')'))
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn ($c) => "{$c} = VALUES({$c})", $update));
        $this->conn->transactional(fn () => $this->conn->executeStatement($sql, array_merge(...$rows)));
    }
}
