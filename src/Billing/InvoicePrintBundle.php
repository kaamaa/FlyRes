<?php

namespace App\Billing;

use setasign\Fpdi\Fpdi;

/**
 * Fügt die archivierten PDFs mehrerer Belege unverändert zu einem einzigen Druck-PDF zusammen (Versand → „Alle
 * Papier-Belege drucken“). Belege, deren PDF fehlt oder sich nicht lesen lässt, werden übersprungen und gemeldet.
 */
final class InvoicePrintBundle
{
    /** Bekommt das Rechnungsarchiv. */
    public function __construct(private readonly InvoiceArchive $archive)
    {
    }

    /**
     * Baut das Sammel-PDF.
     * @param list<array{number: string, pdf_path: ?string}> $invoices Belege in Druckreihenfolge
     * @return array{pdf: ?string, printed: list<string>, skipped: array<string, string>} PDF (null = nichts druckbar), gedruckte Nummern, übersprungene Nummer => Grund
     */
    public function build(array $invoices): array
    {
        $pdf     = new Fpdi();
        $printed = [];
        $skipped = [];
        foreach ($invoices as $inv) {
            $no = (string) $inv['number'];
            if (empty($inv['pdf_path'])) {
                $skipped[$no] = 'kein PDF vorhanden';
                continue;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'frprint');
            try {
                $in = $this->archive->readStream($inv['pdf_path']);
                $out = fopen($tmp, 'wb');
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                $pages = $pdf->setSourceFile($tmp);
                for ($p = 1; $p <= $pages; $p++) {
                    $tpl  = $pdf->importPage($p);
                    $size = $pdf->getTemplateSize($tpl);
                    $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $pdf->useTemplate($tpl);
                }
                $printed[] = $no;
            } catch (\Throwable $e) {
                $skipped[$no] = 'PDF ließ sich nicht lesen';
            } finally {
                @unlink($tmp);
            }
        }

        return ['pdf' => $printed ? $pdf->Output('S') : null, 'printed' => $printed, 'skipped' => $skipped];
    }
}
