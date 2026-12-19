<?php

namespace App\Controller;

use App\Billing\InvoicePrintBundle;
use App\Billing\InvoiceSender;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Invoice;
use App\Security\Voter\BillingVoter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Versand: offene Belege per Mail verschicken, Papier-Belege als per Post versendet abhaken, zuletzt
 * Versendetes ansehen; dazu Senden/erneut Senden eines einzelnen Belegs. Nur mit Recht BILLING.
 */
final class BillingSendController extends AbstractController
{
    /** Bekommt Versand, Datenbank und Entity-Manager. */
    public function __construct(
        private readonly InvoiceSender $sender,
        private readonly Connection $conn,
        private readonly EntityManagerInterface $em,
        private readonly InvoicePrintBundle $bundle,
    ) {
    }

    /** Zeigt offene Belege (per Mail / per Post) und die zuletzt versendeten. */
    public function index(): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid  = $this->clientid();
        $s    = $this->em->find(ClientBilling::class, $cid);
        $open = $this->sender->pending($cid);
        $sent = $this->conn->fetchAllAssociative(
            "SELECT id, number, doc_type, name1, name2, gross_total, mode, sent_at, sent_by, sent_to, sent_channel FROM fres_invoice
              WHERE clientid = ? AND source = 'flyres' AND sent_at >= ? ORDER BY sent_at DESC, number DESC LIMIT 200",
            [$cid, (new \DateTimeImmutable('-30 days'))->format('Y-m-d')]);

        return $this->render('modern/billing/send.html.twig', [
            'settings' => $s,
            'mail'     => array_values(array_filter($open, static fn ($r) => $r['send']['channel'] === 'mail')),
            'post'     => array_values(array_filter($open, static fn ($r) => $r['send']['channel'] === 'post')),
            'sent'     => $sent,
            'types'    => Invoice::TYPES,
            'batch'    => InvoiceSender::BATCH,
        ]);
    }

    /**
     * Alle offenen Papier-Belege (oder die gewählten, ?ids[]=) als ein PDF zum Drucken – die archivierten PDFs unverändert
     * hintereinander. Hakt nichts ab: Das macht ihr nach dem Eintüten mit „als per Post versendet abhaken“.
     */
    public function printPost(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $post = array_values(array_filter($this->sender->pending($this->clientid()), static fn ($r) => $r['send']['channel'] === 'post'));
        $ids  = array_map('intval', (array) $request->query->all('ids'));
        if ($ids) {
            $post = array_values(array_filter($post, static fn ($r) => in_array((int) $r['id'], $ids, true)));
        }
        $paths = $post ? $this->conn->fetchAllKeyValue('SELECT id, pdf_path FROM fres_invoice WHERE id IN (?)', [array_column($post, 'id')], [\Doctrine\DBAL\ArrayParameterType::INTEGER]) : [];
        $res   = $this->bundle->build(array_map(static fn ($r) => ['number' => $r['number'], 'pdf_path' => $paths[$r['id']] ?? null], $post));
        if ($res['pdf'] === null) {
            $this->addFlash('billing_error', 'Es gibt keinen Papier-Beleg mit PDF zum Drucken.');

            return $this->redirectToRoute('modern_dispatch');
        }
        $resp = new Response($res['pdf']);
        $resp->headers->set('Content-Type', 'application/pdf');
        $resp->headers->set('Content-Disposition', HeaderUtils::makeDisposition('inline', 'Papier-Belege-' . date('Y-m-d') . '.pdf'));
        $resp->headers->set('X-Content-Type-Options', 'nosniff');
        $resp->headers->set('X-FlyRes-Skipped', (string) count($res['skipped']));

        return $resp;
    }

    /** Schickt die offenen Mail-Belege (je Klick höchstens InvoiceSender::BATCH). */
    public function sendAll(): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $r = $this->sender->sendPending($this->clientid(), $this->getUser()->getUserIdentifier());
        if ($r['sent']) {
            $this->addFlash('billing', sprintf('%d %s per Mail verschickt.', $r['sent'], $r['sent'] === 1 ? 'Beleg' : 'Belege')
                . ($r['left'] ? sprintf(' Noch %d offen – bitte noch einmal auf „Per Mail versenden" klicken.', $r['left']) : ''));
        }
        if ($r['failed']) {
            $this->addFlash('billing_error', sprintf('%d %s nicht verschickt – der Fehler steht in der Liste.', $r['failed'], $r['failed'] === 1 ? 'Beleg wurde' : 'Belege wurden'));
        }
        if (!$r['sent'] && !$r['failed']) {
            $this->addFlash('billing', 'Es gibt keine offenen Mail-Belege.');
        }

        return $this->redirectToRoute('modern_dispatch');
    }

    /** Hakt die gewählten Belege als per Post versendet ab. */
    public function markPosted(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $ids = array_map('intval', (array) ($request->request->all()['ids'] ?? []));
        $n = $this->sender->markPosted($this->clientid(), $ids, $this->getUser()->getUserIdentifier());
        $this->addFlash($n ? 'billing' : 'billing_error', $n ? sprintf('%d %s als per Post versendet abgehakt.', $n, $n === 1 ? 'Beleg' : 'Belege')
            : 'Bitte hake die Belege an, die du verschickt hast.');

        return $this->redirect($this->back($request));
    }

    /** Schickt einen Beleg per Mail (an die hinterlegte oder eine eingegebene Adresse). */
    public function sendOne(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $to = trim((string) $request->request->get('an', ''));
        $r = $this->sender->send($this->clientid(), $id, $this->getUser()->getUserIdentifier(), $to !== '' ? $to : null);
        $this->addFlash($r['ok'] ? 'billing' : 'billing_error', $r['message']);

        return $this->redirect($this->back($request, $id));
    }

    /** Zieladresse nach einer Aktion: Versandseite oder der Beleg. */
    private function back(Request $request, ?int $id = null): string
    {
        $ids = (array) ($request->request->all()['ids'] ?? []);
        $id ??= count($ids) === 1 ? (int) reset($ids) : null;

        return $request->request->get('zurueck') === 'beleg' && $id
            ? $this->generateUrl('modern_invoice_show', ['id' => $id])
            : $this->generateUrl('modern_dispatch');
    }

    /** Liefert den Mandanten des angemeldeten Kontos. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }
}
