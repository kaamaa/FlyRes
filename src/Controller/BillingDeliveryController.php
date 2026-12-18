<?php

namespace App\Controller;

use App\Billing\DeliveryNotes;
use App\Entity\Billing\Invoice;
use App\Security\Voter\BillingVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Rechnungen → Lieferscheine: Liste, Entwurf anlegen/bearbeiten/löschen, Vorschau, Abschließen, Kopieren.
 * Lieferscheine sind Versandpapiere ohne Preise und ohne Buchung (siehe App\Billing\DeliveryNotes). Nur Recht BILLING.
 */
final class BillingDeliveryController extends AbstractController
{
    /** Bekommt den Lieferschein-Dienst. */
    public function __construct(private readonly DeliveryNotes $notes)
    {
    }

    /** Liste aller Lieferscheine (FlyRes und Altsystem) mit Jahr-Filter und Suche. */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid   = $this->clientid();
        $years = $this->notes->years($cid);
        $year  = $request->query->has('jahr') ? (int) $request->query->get('jahr') : ((int) date('Y'));
        $q     = mb_substr(trim((string) $request->query->get('q', '')), 0, 60);

        return $this->render('modern/billing/deliveries.html.twig', [
            'rows' => $this->notes->list($cid, $year ?: null, $q), 'years' => $years, 'year' => $year, 'q' => $q,
        ]);
    }

    /** Legt einen neuen, leeren Lieferschein an und öffnet ihn. */
    public function create(): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $id = $this->notes->create($this->clientid(), $this->user());

        return $this->redirectToRoute('modern_invoice_delivery_show', ['id' => $id]);
    }

    /** Legt eine Kopie eines Lieferscheins als neuen Entwurf an (z. B. dieselbe Sendung an denselben Hersteller). */
    public function copy(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $new = $this->notes->copy($this->clientid(), $id, $this->user());
        if (!$new) {
            throw $this->createNotFoundException('Diesen Lieferschein gibt es nicht.');
        }
        $this->addFlash('billing', 'Kopie angelegt – Datum und Nummer bekommt sie beim Abschließen. Prüf Empfänger und Positionen.');

        return $this->redirectToRoute('modern_invoice_delivery_show', ['id' => $new]);
    }

    /** Zeigt einen Lieferschein: Entwurf zum Bearbeiten, abgeschlossenen zum Ansehen. Altbelege öffnen die Belegansicht. */
    public function show(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $inv = $this->notes->find($this->clientid(), $id) ?? throw $this->createNotFoundException('Diesen Lieferschein gibt es nicht.');
        if ($inv['source'] !== Invoice::SOURCE_FLYRES) {
            return $this->redirectToRoute('modern_invoice_show', ['id' => $id]);
        }

        return $this->render('modern/billing/delivery.html.twig', [
            'inv' => $inv, 'lines' => $this->notes->lines($id), 'draft' => $inv['status'] === Invoice::STATUS_DRAFT,
            'recipients' => $inv['status'] === Invoice::STATUS_DRAFT ? $this->notes->recipients($this->clientid()) : [],
        ]);
    }

    /** Speichert den Entwurf; mit „vorschau=1" folgt die PDF-Vorschau, mit „abschliessen=1" der Abschluss (Nummer + PDF). */
    public function save(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid  = $this->clientid();
        $rows = $request->request->all('rows');
        $r    = $this->notes->save($cid, $id, $request->request->all('kopf'), $rows, $this->user());
        if (!$r['ok']) {
            foreach ($r['errors'] as $e) {
                $this->addFlash('billing_error', $e);
            }

            return $this->redirectToRoute('modern_invoice_delivery_show', ['id' => $id]);
        }
        if ($request->request->getBoolean('vorschau')) {
            return $this->redirectToRoute('modern_invoice_delivery_preview', ['id' => $id]);   // Vorschau-Knopf: gespeichert, PDF im neuen Fenster
        }
        if ($request->request->getBoolean('abschliessen')) {
            $c = $this->notes->close($cid, $id, $this->user());
            $this->addFlash($c['ok'] ? 'billing' : 'billing_error', $c['message']);
        } else {
            $this->addFlash('billing', 'Lieferschein gespeichert.');
        }

        return $this->redirectToRoute('modern_invoice_delivery_show', ['id' => $id]);
    }

    /** PDF-Vorschau eines Entwurfs bzw. erneut erzeugtes PDF (nichts wird gespeichert). */
    public function preview(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $pdf = $this->notes->preview($this->clientid(), $id) ?? throw $this->createNotFoundException('Diesen Lieferschein gibt es nicht.');
        $resp = new Response($pdf);
        $resp->headers->set('Content-Type', 'application/pdf');
        $resp->headers->set('Content-Disposition', HeaderUtils::makeDisposition('inline', 'Lieferschein-Vorschau.pdf'));
        $resp->headers->set('X-Content-Type-Options', 'nosniff');

        return $resp;
    }

    /** Löscht einen Lieferschein-Entwurf. */
    public function delete(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $ok = $this->notes->delete($this->clientid(), $id, $this->user());
        $this->addFlash($ok ? 'billing' : 'billing_error', $ok ? 'Entwurf gelöscht.' : 'Diesen Entwurf gibt es nicht (mehr).');

        return $this->redirectToRoute('modern_invoice_deliveries');
    }

    /** Liefert die Mandanten-ID des angemeldeten Nutzers. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }

    /** Liefert die Kennung des angemeldeten Nutzers (für „geändert von"). */
    private function user(): string
    {
        return $this->getUser()->getUserIdentifier();
    }
}
