<?php

namespace App\Legacy;

use App\Billing\InvoiceArchive;
use Doctrine\DBAL\Connection;

/**
 * Übernahme der Altsystem-Belege (rechkopf/rechposi) mit ihren Dateien:
 *  - Kopf und Positionen in fres_invoice / fres_invoice_line (Herkunft „altsystem", nur lesend gedacht);
 *  - PDF (letzte Fassung aus dem Rechnungsarchiv, sonst die Mail-Kopie) und E-Rechnungs-XML ins Rechnungsarchiv
 *    (InvoiceArchive, nie überschreiben), Pfad + SHA-256 am Beleg.
 * Nicht übernommen: gelöschte Sätze und vorläufige Entwürfe (Nummer mit „@").
 * Kundenkonto: zuerst über die schon übernommenen Flüge des Belegs (Rechnungskonto), sonst über die Kundennummer.
 * Wiederholbar: Kopf wird aktualisiert, Positionen neu geschrieben; schon hinterlegte Dateien bleiben unverändert.
 */
final class InvoiceImporter
{
    /** Belege je Schreib-Paket. */
    private const CHUNK = 400;

    /** Bekommt Datenbank und Rechnungsarchiv. */
    public function __construct(
        private readonly Connection $conn,
        private readonly InvoiceArchive $archive,
    ) {
    }

    /**
     * Führt Probelauf oder Übernahme aus.
     * @param string             $dir       Altsystem-Verzeichnis (daten/, RECHNUNGSARCHIV/, MAIL2SEND/, OUTBOUND/)
     * @param array<string, int> $customers Altsystem-Kundennummer => Konto-ID
     * @return array<string, mixed> Zahlen für den Bericht
     */
    public function run(int $cid, string $dir, bool $write, string $user, array $customers, ?callable $progress = null): array
    {
        $heads = $this->heads($dir);
        $lines = $this->lines($dir, $heads);
        $files = self::files($dir);
        $existing = $this->existing($cid);
        $flights = $this->flights($cid);
        $byInvoice = $this->flightAccounts($cid);
        // nur Konten, die es beim Mandanten gibt (Zuordnungsvorschläge können aus einer anderen Datenbank stammen)
        $valid = array_flip(array_map('intval', $this->conn->fetchFirstColumn('SELECT id FROM FRes_accounts WHERE clientid = ?', [$cid])));
        $customers = array_filter($customers, static fn ($a) => isset($valid[(int) $a]));

        $st = ['belege' => 0, 'positionen' => 0, 'neu' => 0, 'aktualisiert' => 0, 'mit Konto (über Flüge)' => 0,
            'mit Konto (über Kundennummer)' => 0, 'ohne Konto' => 0, 'mit PDF (Archiv)' => 0, 'mit PDF (Mail-Kopie)' => 0,
            'ohne PDF' => 0, 'mit XML' => 0, 'Positionen mit Flug verknüpft' => 0,
            'übersprungen (in FlyRes angelegt)' => 0, 'Datei-Konflikte (andere Datei schon hinterlegt)' => 0];
        $years = [];
        $noAccount = [];
        $conflicts = [];
        $unexplained = [];
        $bytes = 0;
        $now = date('Y-m-d H:i:s');

        foreach (array_chunk($heads, self::CHUNK, true) as $chunk) {
            $rows = [];
            $lineRows = [];
            foreach ($chunk as $nr => $h) {
                $nr  = (string) $nr;   // reine Ziffern werden in PHP-Arrays zu int-Schlüsseln
                $old = $existing[$nr] ?? null;
                if ($old !== null && $old['source'] !== 'altsystem') {
                    $st['übersprungen (in FlyRes angelegt)']++;
                    continue;
                }
                $st['belege']++;
                $st[$old ? 'aktualisiert' : 'neu']++;
                $year = substr($h['date'], 0, 4);
                $years[$year][$h['type']] = ($years[$year][$h['type']] ?? 0) + 1;
                $years[$year]['brutto'] = ($years[$year]['brutto'] ?? 0) + $h['gross'];

                $acc = $byInvoice[$nr] ?? null;
                if ($acc !== null) {
                    $st['mit Konto (über Flüge)']++;
                } elseif (($acc = $customers[$h['customer']] ?? null) !== null) {
                    $st['mit Konto (über Kundennummer)']++;
                } else {
                    $st['ohne Konto']++;
                    $noAccount[$h['customer'] !== '' ? $h['customer'] : '(ohne Kundennummer)'][] = $nr;
                }

                // Dateien
                $file = ['pdf' => null, 'xml' => null];
                $pdfSrc = $files['archiv'][$nr] ?? $files['mail'][$nr] ?? null;
                $st[isset($files['archiv'][$nr]) ? 'mit PDF (Archiv)' : (isset($files['mail'][$nr]) ? 'mit PDF (Mail-Kopie)' : 'ohne PDF')]++;
                $xmlSrc = $files['xml'][$nr] ?? null;
                if ($xmlSrc !== null) {
                    $st['mit XML']++;
                }
                $base = (ctype_digit($nr[0]) ? $h['type'] : '') . $nr;
                foreach (['pdf' => $pdfSrc, 'xml' => $xmlSrc] as $k => $src) {
                    if ($src === null) {
                        continue;
                    }
                    $path = InvoiceArchive::pathFor($cid, new \DateTimeImmutable($h['date']), $base . '.' . $k);
                    $sha = hash_file('sha256', $src);
                    if ($old !== null && $old[$k . '_sha256'] !== null && $old[$k . '_sha256'] !== $sha) {
                        $st['Datei-Konflikte (andere Datei schon hinterlegt)']++;
                        $conflicts[] = "{$nr} ({$k})";
                        continue;
                    }
                    if ($write) {
                        try {
                            $file[$k] = $this->archive->store($path, $src);
                        } catch (\LogicException $e) {
                            $st['Datei-Konflikte (andere Datei schon hinterlegt)']++;
                            $conflicts[] = "{$nr} ({$k}): " . $e->getMessage();
                            continue;
                        }
                    } else {
                        $file[$k] = ['path' => $path, 'sha256' => $sha, 'bytes' => (int) filesize($src)];
                    }
                    $bytes += $file[$k]['bytes'];
                }

                $rows[$nr] = [$cid, $nr, $h['type'], $h['date'], $acc, $h['customer'] !== '' ? $h['customer'] : null,
                    $h['title'], $h['subject'], $h['salutation'], $h['name1'], $h['name2'], $h['attention'], $h['street'],
                    $h['zip'], $h['city'], $h['country'], self::money($h['net']), self::money($h['gross']), $h['cancels'],
                    $file['pdf']['path'] ?? null, $file['pdf']['sha256'] ?? null, $file['pdf']['bytes'] ?? null,
                    $file['xml']['path'] ?? null, $file['xml']['sha256'] ?? null, $file['xml']['bytes'] ?? null, $now, $user];

                $sum = 0.0;
                foreach ($lines[$nr] ?? [] as $i => $l) {
                    $flightId = $l['flight'] !== null ? ($flights[$l['flight']] ?? null) : null;
                    if ($flightId !== null) {
                        $st['Positionen mit Flug verknüpft']++;
                    }
                    $sum += $l['net'];
                    $lineRows[$nr][] = [$i + 1, $l['kind'], $l['text1'], $l['text2'], $l['qty'], $l['unit'], $l['price'], $l['discount'],
                        $l['vat'], self::money($l['net']), $l['gross'] !== null ? self::money($l['gross']) : null, $l['date'],
                        $l['aircraft'], $l['flight'], $flightId];
                    $st['positionen']++;
                }
                if (isset($lines[$nr])) {
                    $why = self::sumCheck($h['type'], $sum, $h['net']);
                    if ($why !== null) {
                        $st[$why] = ($st[$why] ?? 0) + 1;
                        if ($why === 'Summe Positionen ≠ Kopf: ungeklärt') {
                            $unexplained[] = $nr;
                        }
                    }
                }
            }
            if ($write && $rows) {
                $this->writeChunk($cid, $rows, $lineRows, $user, $now);
            }
            if ($progress) {
                $progress($st['belege']);
            }
        }
        ksort($years);
        $known = [];
        foreach (['archiv', 'mail', 'xml'] as $k) {
            foreach (array_keys($files[$k]) as $nr) {
                if (!isset($heads[$nr])) {
                    $known[$k][] = (string) $nr;
                }
            }
        }

        return ['stats' => $st, 'years' => $years, 'noAccount' => $noAccount, 'conflicts' => $conflicts, 'bytes' => $bytes,
            'orphanFiles' => $known, 'unexplained' => $unexplained, 'write' => $write];
    }

    /**
     * Liest die Belegköpfe (ohne gelöschte und ohne Entwürfe „@"), Nummer ohne Leerzeichen.
     * @return array<string, array<string, mixed>>
     */
    private function heads(string $dir): array
    {
        $out = [];
        foreach ((new DbfReader($dir . '/daten/rechkopf.DBF'))->rows(['ART', 'NR', 'DATUM', 'KUNDE', 'BEZEICHNUNG', 'SUBJECT', 'ANREDE',
            'BEZ1', 'BEZ2', 'ZHD', 'STRASSE', 'PLZ', 'ORT', 'LAND', 'NETTOSUMME', 'BRUTTOSUMME', 'STORNOFUER']) as $r) {
            $nr = preg_replace('/\s+/', '', (string) $r['NR']);
            $type = strtoupper(trim((string) $r['ART']));
            $date = FlightSource::date((string) $r['DATUM']);
            if ($nr === '' || $nr[0] === '@' || $date === '' || !isset(\App\Entity\Billing\Invoice::TYPES[$type])) {
                continue;
            }
            $t = static fn (string $k, int $max) => ($v = trim((string) $r[$k])) === '' ? null : mb_substr($v, 0, $max);
            $cancels = preg_replace('/\s+/', '', (string) $r['STORNOFUER']);
            $out[$nr] = ['type' => $type, 'date' => $date, 'customer' => trim((string) $r['KUNDE']),
                'title' => $t('BEZEICHNUNG', 60), 'subject' => $t('SUBJECT', 255), 'salutation' => $t('ANREDE', 30),
                'name1' => $t('BEZ1', 120), 'name2' => $t('BEZ2', 120), 'attention' => $t('ZHD', 60), 'street' => $t('STRASSE', 120),
                'zip' => $t('PLZ', 20), 'city' => $t('ORT', 80), 'country' => $t('LAND', 5),
                'net' => (float) $r['NETTOSUMME'], 'gross' => (float) $r['BRUTTOSUMME'], 'cancels' => $cancels !== '' ? $cancels : null];
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * Liest die Positionen der übernommenen Belege, je Beleg nach Positionsnummer sortiert.
     * @return array<string, list<array<string, mixed>>>
     */
    private function lines(string $dir, array $heads): array
    {
        $out = [];
        foreach ((new DbfReader($dir . '/daten/rechposi.DBF'))->rows(['NR', 'POSNR', 'PA', 'ARTIKEL1', 'ARTIKEL2', 'MENGE', 'EINHEIT', 'EP',
            'RABATT', 'MWST', 'GP', 'GPB', 'DATUM', 'KENNUNG', 'FLUGNR']) as $r) {
            $nr = preg_replace('/\s+/', '', (string) $r['NR']);
            if (!isset($heads[$nr])) {
                continue;
            }
            $t = static fn (string $k, int $max) => ($v = trim((string) $r[$k])) === '' ? null : mb_substr($v, 0, $max);
            // leer oder unsinnig groß (im Altsystem kommt z. B. 3.4E+38 als Einzelpreis vor) => ohne Wert
            $n = static fn (string $k) => ($v = trim((string) $r[$k])) === '' || !is_numeric($v) || abs((float) $v) >= 1e7 ? null : $v;
            $date = FlightSource::date((string) $r['DATUM']);
            $flight = (int) trim((string) $r['FLUGNR']);
            $out[$nr][] = ['pos' => (int) $r['POSNR'], 'kind' => $t('PA', 4), 'text1' => $t('ARTIKEL1', 120), 'text2' => $t('ARTIKEL2', 120),
                'qty' => $n('MENGE'), 'unit' => $t('EINHEIT', 10), 'price' => $n('EP'), 'discount' => $n('RABATT'), 'vat' => $n('MWST'),
                'net' => (float) $r['GP'], 'gross' => $n('GPB') !== null ? (float) $r['GPB'] : null, 'date' => $date !== '' ? $date : null,
                'aircraft' => $t('KENNUNG', 10), 'flight' => $flight > 0 ? $flight : null];
        }
        foreach ($out as &$list) {
            usort($list, static fn ($a, $b) => $a['pos'] <=> $b['pos']);
        }

        return $out;
    }

    /**
     * Findet die Dateien je Belegnummer: PDF im Rechnungsarchiv (höchste Fassung), Mail-Kopie, E-Rechnungs-XML.
     * @return array{archiv: array<string,string>, mail: array<string,string>, xml: array<string,string>}
     */
    public static function files(string $dir): array
    {
        $out = ['archiv' => [], 'mail' => [], 'xml' => []];
        $ver = [];
        foreach (is_dir($dir . '/RECHNUNGSARCHIV') ? scandir($dir . '/RECHNUNGSARCHIV') : [] as $f) {
            if (preg_match('/^(?:Rechnung|Stornorechnung|Gutschrift|Lieferschein)(L?\d+)-Version(\d+)\.pdf$/i', $f, $m)
                && (int) $m[2] >= ($ver[$m[1]] ?? -1)) {
                $ver[$m[1]] = (int) $m[2];
                $out['archiv'][$m[1]] = $dir . '/RECHNUNGSARCHIV/' . $f;
            }
        }
        foreach (is_dir($dir . '/MAIL2SEND') ? scandir($dir . '/MAIL2SEND') : [] as $f) {
            if (preg_match('/^[A-Z](L?\d+)\.pdf$/', $f, $m)) {
                $out['mail'][$m[1]] = $dir . '/MAIL2SEND/' . $f;
            }
        }
        foreach (is_dir($dir . '/OUTBOUND') ? scandir($dir . '/OUTBOUND') : [] as $f) {
            if (preg_match('/^X[A-Z](L?\d+)\s*\.xml$/', $f, $m)) {
                $out['xml'][$m[1]] = $dir . '/OUTBOUND/' . $f;
            }
        }

        return $out;
    }

    /** Schreibt ein Paket Belege (Kopf einfügen/aktualisieren, Positionen ersetzen) in einer Transaktion. */
    private function writeChunk(int $cid, array $rows, array $lineRows, string $user, string $now): void
    {
        $cols = ['clientid', 'number', 'doc_type', 'invoice_date', 'account_id', 'legacy_customer_number', 'title', 'subject', 'salutation',
            'name1', 'name2', 'attention', 'street', 'zip', 'city', 'country', 'net_total', 'gross_total', 'cancels_number',
            'pdf_path', 'pdf_sha256', 'pdf_bytes', 'xml_path', 'xml_sha256', 'xml_bytes', 'created_at', 'created_by'];
        $update = [];
        foreach (array_slice($cols, 2, 17) as $c) {
            $update[] = "{$c} = new.{$c}";
        }
        foreach (['pdf_path', 'pdf_sha256', 'pdf_bytes', 'xml_path', 'xml_sha256', 'xml_bytes'] as $c) {
            $update[] = "{$c} = COALESCE(fres_invoice.{$c}, new.{$c})";   // einmal hinterlegt = bleibt
        }
        $update[] = 'updated_at = ' . $this->conn->quote($now);
        $update[] = 'updated_by = ' . $this->conn->quote($user);

        $this->conn->transactional(function () use ($cid, $rows, $lineRows, $cols, $update) {
            $ph = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
            $this->conn->executeStatement('INSERT INTO fres_invoice (' . implode(',', $cols) . ') VALUES '
                . implode(',', array_fill(0, count($rows), $ph)) . ' AS new ON DUPLICATE KEY UPDATE ' . implode(', ', $update),
                array_merge(...array_values($rows)));
            $ids = [];
            foreach ($this->conn->fetchAllAssociative('SELECT id, number FROM fres_invoice WHERE clientid = ? AND number IN (?)',
                [$cid, array_keys($rows)], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::STRING]) as $r) {
                $ids[$r['number']] = (int) $r['id'];
            }
            $this->conn->executeStatement('DELETE FROM fres_invoice_line WHERE invoice_id IN (?)', [array_values($ids)], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
            $flat = [];
            foreach ($lineRows as $nr => $list) {
                foreach ($list as $l) {
                    $flat[] = array_merge([$ids[$nr]], $l);
                }
            }
            $lc = ['invoice_id', 'position', 'kind', 'text1', 'text2', 'quantity', 'unit', 'unit_price', 'discount_pct', 'vat_rate', 'net', 'gross',
                'service_date', 'aircraft', 'legacy_flight_no', 'flight_id'];
            $lph = '(' . implode(',', array_fill(0, count($lc), '?')) . ')';
            foreach (array_chunk($flat, 1000) as $part) {
                $this->conn->executeStatement('INSERT INTO fres_invoice_line (' . implode(',', $lc) . ') VALUES '
                    . implode(',', array_fill(0, count($part), $lph)), array_merge(...$part));
            }
        });
    }

    /** Schon vorhandene Belege des Mandanten: Nummer => Herkunft und Prüfsummen. */
    private function existing(int $cid): array
    {
        $out = [];
        foreach ($this->conn->fetchAllAssociative('SELECT number, source, pdf_sha256, xml_sha256 FROM fres_invoice WHERE clientid = ?', [$cid]) as $r) {
            $out[(string) $r['number']] = $r;
        }

        return $out;
    }

    /** Altsystem-Flugnummer => Flug-ID in FlyRes. */
    private function flights(int $cid): array
    {
        $out = [];
        foreach ($this->conn->fetchAllAssociative('SELECT legacy_flight_no, id FROM fres_flight WHERE clientid = ? AND legacy_flight_no IS NOT NULL', [$cid]) as $r) {
            $out[(int) $r['legacy_flight_no']] = (int) $r['id'];
        }

        return $out;
    }

    /** Belegnummer => Rechnungskonto der übernommenen Flüge (sonst Pilot; das häufigste, falls mehrere). */
    private function flightAccounts(int $cid): array
    {
        $count = [];
        foreach ($this->conn->fetchAllAssociative(
            'SELECT legacy_invoice_no AS nr, COALESCE(invoice_account_id, pilot_account_id) AS acc, COUNT(*) AS n FROM fres_flight
              WHERE clientid = ? AND legacy_invoice_no IS NOT NULL AND COALESCE(invoice_account_id, pilot_account_id) IS NOT NULL
              GROUP BY nr, acc', [$cid]) as $r) {
            $count[preg_replace('/\s+/', '', (string) $r['nr'])][(int) $r['acc']] = (int) $r['n'];
        }
        $out = [];
        foreach ($count as $nr => $accs) {
            arsort($accs);
            $out[$nr] = (int) array_key_first($accs);
        }

        return $out;
    }

    /**
     * Vergleicht die Summe der Positionen (netto) mit dem Kopf. Liefert null bei Gleichheit, sonst die Erklärung:
     * Storno/Gutschrift mit kopierten (positiven) Positionen, Lieferschein ohne Betrag im Kopf, Rundung, sonst ungeklärt.
     */
    public static function sumCheck(string $type, float $lines, float $head): ?string
    {
        $diff = round($lines, 2) - round($head, 2);
        if (abs($diff) <= 0.011) {
            return null;
        }
        if (abs(round($lines, 2) + round($head, 2)) <= 0.011) {
            return 'Summe Positionen ≠ Kopf: Gegenbeleg (Positionen mit umgekehrtem Vorzeichen)';
        }
        if ($type === 'L') {
            return 'Summe Positionen ≠ Kopf: Lieferschein';
        }

        return abs($diff) < 1 ? 'Summe Positionen ≠ Kopf: Rundung (unter 1 €)' : 'Summe Positionen ≠ Kopf: ungeklärt';
    }

    /** Formatiert einen Betrag mit zwei Nachkommastellen für DECIMAL-Spalten. */
    private static function money(float $v): string
    {
        return number_format(round($v, 2), 2, '.', '');
    }
}
