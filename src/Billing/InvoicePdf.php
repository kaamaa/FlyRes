<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use Dompdf\Dompdf;
use Dompdf\Options;
use horstoeko\zugferd\ZugferdDocumentPdfMerger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * Rechnungs-PDF im Aufbau der Altsystem-Rechnung (Vorlage „Rechnung.lst", Maße in mm übernommen): Briefpapier als
 * ganzseitiges Bild, Anschrift, Infokasten (Art, Datum, Nummer, Kunde), Positionstabelle, Summen, Bank/Steuer, Fußtext.
 * Schrift Liberation Sans (maßgleich zu Arial, eingebettet). Optional mit Wasserzeichen (PROBE / ENTWURF) und mit
 * eingebetteter E-Rechnung (ZUGFeRD, PDF/A-3).
 */
final class InvoicePdf
{
    /** Bekommt Twig, Briefpapier und Verzeichnisse für Schriften und Schrift-Cache. */
    public function __construct(
        private readonly Environment $twig,
        private readonly Letterhead $letterhead,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%kernel.cache_dir%')] private readonly string $cacheDir,
    ) {
    }

    /**
     * Erzeugt das PDF (ohne E-Rechnung).
     * @param array<string, mixed>       $inv
     * @param list<array<string, mixed>> $lines
     */
    public function render(array $inv, array $lines, ClientBilling $s, string $typeLabel, ?string $watermark = null): string
    {
        $vat = [];
        foreach ($lines as $l) {
            $k = number_format((float) $l['vat_rate'], 2, '.', '');
            $vat[$k] = ($vat[$k] ?? 0) + (float) $l['net'];
        }
        ksort($vat);
        $groups = [];
        $net = $tax = 0.0;
        foreach ($vat as $rate => $n) {
            $n = round($n, 2);
            $t = round($n * (float) $rate / 100, 2);
            $groups[] = ['rate' => (float) $rate, 'tax' => $t];
            $net += $n;
            $tax += $t;
        }

        $html = $this->twig->render('billing/pdf/invoice.html.twig', [
            'inv' => $inv, 'lines' => $lines, 's' => $s, 'typeLabel' => $typeLabel, 'watermark' => $watermark,
            'letterhead' => $this->letterhead->path((int) $inv['clientid']), 'fontDir' => $this->projectDir . '/resources/fonts',
            'net' => round($net, 2), 'vatGroups' => $groups, 'gross' => round($net + $tax, 2),
            'hasDiscount' => (bool) array_filter($lines, static fn ($l) => (float) $l['discount_pct'] > 0),
        ]);

        return $this->output($html, $inv, $typeLabel);
    }

    /** Erzeugt das Lieferschein-PDF: gleicher Briefbogen, Positionen nur mit Menge und Bezeichnung, ohne Preise und Bankdaten. */
    public function renderDelivery(array $inv, array $lines, ClientBilling $s, ?string $watermark = null): string
    {
        $html = $this->twig->render('billing/pdf/delivery.html.twig', [
            'inv' => $inv, 'lines' => $lines, 's' => $s, 'watermark' => $watermark,
            'letterhead' => $this->letterhead->path((int) $inv['clientid']), 'fontDir' => $this->projectDir . '/resources/fonts',
        ]);

        return $this->output($html, $inv, 'Lieferschein');
    }

    /** Wandelt das HTML in ein PDF um (dompdf) und setzt Kopfzeile der Folgeseiten und Titel. */
    private function output(string $html, array $inv, string $typeLabel): string
    {

        $fontCache = $this->cacheDir . '/dompdf';
        if (!is_dir($fontCache)) {
            @mkdir($fontCache, 0775, true);
        }
        $o = new Options();
        $o->setChroot([$this->projectDir, dirname($this->letterhead->path((int) $inv['clientid']) ?? $this->projectDir)]);
        $o->setFontDir($fontCache);
        $o->setFontCache($fontCache);
        $o->setIsRemoteEnabled(false);
        $o->setDefaultFont('Liberation Sans');
        $o->setDpi(96);
        $pdf = new Dompdf($o);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        // Folgeseiten: Kopfzeile „Rechnung 260737 vom 06.11.2026, Seite 2" (Vorlage: links 14,7 mm, oben 12 mm, 10 pt)
        $head = sprintf('%s %s vom %s, Seite ', $typeLabel, (string) ($inv['number'] ?? 'Entwurf'), (new \DateTimeImmutable($inv['invoice_date']))->format('d.m.Y'));
        $pdf->getCanvas()->page_script(static function (int $page, int $count, $canvas, $metrics) use ($head): void {
            if ($page > 1) {
                $canvas->text(14.7 / 25.4 * 72, 12 / 25.4 * 72, $head . $page, $metrics->getFont('Liberation Sans'), 10);
            }
        });
        $pdf->getCanvas()->get_cpdf()->addInfo('Title', $head . '1');
        $pdf->getCanvas()->get_cpdf()->addInfo('Creator', 'FlyRes');

        return (string) $pdf->output();
    }

    /** Bettet die E-Rechnung (XML) ins PDF ein (ZUGFeRD / Factur-X, PDF/A-3). */
    public function embedXml(string $pdf, string $xml): string
    {
        return (new ZugferdDocumentPdfMerger($xml, $pdf))->generateDocument()->downloadString();
    }
}
