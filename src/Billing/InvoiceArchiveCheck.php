<?php

namespace App\Billing;

use Doctrine\DBAL\Connection;

/**
 * Tägliche Archivprüfung (läuft nach dem Datenbank-Backup): Gibt es zu jedem Beleg in der Datenbank seine
 * Dateien, und stimmen Größe und Prüfsumme? Dazu Dateien im Archiv, die keinem Beleg gehören. Nur echte Belege –
 * Probe-Belege (Probebetrieb, Ordner probe/) zählen nicht.
 */
final class InvoiceArchiveCheck
{
    /** Bekommt Datenbank und Archiv. */
    public function __construct(
        private readonly Connection $conn,
        private readonly InvoiceArchive $archive,
    ) {
    }

    /**
     * Prüft alle Belegdateien aller Mandanten.
     * @return array{files:int, bytes:int, problems:list<string>, unknown:list<string>}
     */
    public function run(): array
    {
        $rows = $this->conn->fetchAllAssociative(
            'SELECT clientid, number, pdf_path, pdf_sha256, pdf_bytes, xml_path, xml_sha256, xml_bytes FROM fres_invoice
              WHERE mode = \'echt\' AND (pdf_path IS NOT NULL OR xml_path IS NOT NULL) ORDER BY clientid, number');
        $files = 0;
        $bytes = 0;
        $problems = [];
        $known = [];
        foreach ($rows as $r) {
            foreach (['pdf' => 'PDF', 'xml' => 'XML'] as $k => $label) {
                if ($r[$k . '_path'] === null) {
                    continue;
                }
                $files++;
                $bytes += (int) $r[$k . '_bytes'];
                $known[$r[$k . '_path']] = true;
                $err = $this->archive->verify($r[$k . '_path'], (string) $r[$k . '_sha256'], $r[$k . '_bytes'] !== null ? (int) $r[$k . '_bytes'] : null);
                if ($err !== null) {
                    $problems[] = sprintf('Mandant %d, Beleg %s, %s: %s', $r['clientid'], $r['number'], $label, $err);
                }
            }
        }
        // Probe-Dateien (Ordner probe/) gehören nicht zum Archiv: sie werden beim Rückgängigmachen gelöscht
        $unknown = array_values(array_filter(array_diff(array_keys($this->archive->listFiles()), array_keys($known)),
            static fn (string $p) => !str_starts_with($p, 'probe/')));

        return ['files' => $files, 'bytes' => $bytes, 'problems' => $problems, 'unknown' => $unknown];
    }
}
