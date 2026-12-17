<?php

namespace App\Controller;

use App\Billing\CustomerAccount;
use App\Billing\InvoiceArchive;
use App\Entity\Billing\Invoice;
use App\Entity\FresAccounts;
use App\Security\Voter\BillingVoter;
use App\Service\AuditLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * „Mein Konto" für Kunden (Phase D): eigener Kontostand, Kontoauszug, eigene Rechnungen (PDF) und was noch nicht
 * abgerechnet ist. Sichtbar, wenn die Abrechnung an und die Kundensicht freigegeben ist; System-Admins sehen vorher
 * eine Vorschau ihres eigenen Kontos. Immer nur das Konto des angemeldeten Nutzers.
 */
final class MyAccountController extends AbstractController
{
    /** Bekommt Kundensicht, Rechnungsarchiv und Protokoll. */
    public function __construct(
        private readonly CustomerAccount $account,
        private readonly InvoiceArchive $archive,
        private readonly AuditLogger $audit,
    ) {
    }

    /** Seite „Mein Konto". */
    public function index(): Response
    {
        [$cid, $aid] = $this->owner();

        return $this->render('modern/myaccount.html.twig', [
            'a' => $this->account->overview($cid, $aid),
            'released' => $this->account->isReleased($cid),
            'types' => Invoice::TYPES,
        ]);
    }

    /** Eigene Rechnung als PDF aus dem Archiv. */
    public function invoicePdf(int $id): Response
    {
        [$cid, $aid] = $this->owner();
        $inv = $this->account->invoice($cid, $aid, $id);
        if (!$inv || $inv['pdf_path'] === null) {
            throw $this->createNotFoundException('Diese Rechnung gibt es nicht oder sie hat kein PDF.');
        }
        try {
            $stream = $this->archive->readStream($inv['pdf_path']);
        } catch (\Throwable) {
            throw $this->createNotFoundException('Das PDF fehlt gerade – bitte melde dich im Büro.');
        }
        $this->audit->log('myaccount.invoice', ['invoice' => $inv['number']]);
        $resp = new StreamedResponse(static function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        });
        $resp->headers->set('Content-Type', 'application/pdf');
        $resp->headers->set('Content-Disposition', HeaderUtils::makeDisposition('inline',
            (Invoice::TYPES[$inv['doc_type']] ?? 'Beleg') . '-' . $inv['number'] . '.pdf'));
        $resp->headers->set('X-Content-Type-Options', 'nosniff');

        return $resp;
    }

    /**
     * Mandant und Konto des angemeldeten Nutzers; 404, wenn „Mein Konto" für ihn nicht sichtbar ist.
     * @return array{0: int, 1: int}
     */
    private function owner(): array
    {
        $this->denyAccessUnlessGranted('ROLE_PILOT');
        $u = $this->getUser();
        if (!$u instanceof FresAccounts || $u->getClientid() === null) {
            throw $this->createAccessDeniedException();
        }
        $cid = (int) $u->getClientid();
        if (!$this->account->visibleFor($cid, $this->isGranted(BillingVoter::BILLING))) {
            throw $this->createNotFoundException('„Mein Konto" ist noch nicht freigeschaltet.');
        }

        return [$cid, (int) $u->getId()];
    }
}
