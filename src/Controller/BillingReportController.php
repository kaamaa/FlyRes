<?php

namespace App\Controller;

use App\Billing\Reports;
use App\Security\Voter\BillingVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Abrechnung → Auswertungen: Listen zum Ansehen und als CSV (z. B. „Rabatt ohne Guthaben"). Nur Recht BILLING. */
final class BillingReportController extends AbstractController
{
    /** Bekommt die Auswertungen. */
    public function __construct(private readonly Reports $reports)
    {
    }

    /** Zeigt eine Auswertung; ?format=csv lädt sie als CSV-Datei. */
    public function index(Request $request, string $bericht): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        if (!isset(Reports::REPORTS[$bericht])) {
            throw $this->createNotFoundException('Diese Auswertung gibt es nicht.');
        }
        $rows = $this->reports->rows((int) $this->getUser()->getClientid(), $bericht);
        if ($request->query->get('format') === 'csv') {
            return new Response(Reports::csv($rows), 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $bericht . '-' . date('Y-m-d') . '.csv"',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        $response = $this->render('modern/billing/reports.html.twig', ['report' => $bericht, 'reports' => Reports::REPORTS, 'rows' => $rows]);
        $response->setExpires(new \DateTime());

        return $response;
    }
}
