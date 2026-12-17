<?php

namespace App\Controller;

use App\Billing\Ledger;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\LedgerEntry;
use App\Security\Voter\BillingVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Konten (Phase C): Kontostände aller Kunden, Kontoauszug je Kunde, Zahlung erfassen und stornieren.
 * Recht BILLING; POSTs sind über den CsrfOriginSubscriber geschützt. Nur Konten des eigenen Mandanten.
 */
final class BillingLedgerController extends AbstractController
{
    /** Bekommt Kundenkonto-Dienst und Datenbank. */
    public function __construct(
        private readonly Ledger $ledger,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Kontenübersicht mit Filter (Guthaben/offen/alle) und Suche, Summen oben. */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $filter = (string) $request->query->get('filter', '');
        $filter = array_key_exists($filter, Ledger::FILTERS) ? $filter : '';
        $q = mb_substr(trim((string) $request->query->get('q', '')), 0, 60);
        $sort = $request->query->get('sort') === 'betrag' ? 'betrag' : 'name';
        $rows = $this->ledger->balances($this->clientid(), $filter, $q);
        if ($sort === 'betrag') {
            usort($rows, static fn ($a, $b) => $a['balance'] <=> $b['balance']);
        }
        $credit = array_filter($rows, static fn ($r) => $r['balance'] > 0.005);
        $open = array_filter($rows, static fn ($r) => $r['balance'] < -0.005);

        return $this->render('modern/billing/ledger.html.twig', [
            'rows' => $rows, 'filter' => $filter, 'filters' => Ledger::FILTERS, 'q' => $q, 'sort' => $sort,
            'credit' => [count($credit), array_sum(array_column($credit, 'balance'))],
            'open' => [count($open), array_sum(array_column($open, 'balance'))],
            'probe' => $this->settings()?->isProbe() ?? true,
        ]);
    }

    /** Kontoauszug eines Kunden mit Formular „Zahlung erfassen". */
    public function show(string $konto): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $st = $this->ledger->statement($this->clientid(), $konto);
        if (!$st) {
            throw $this->createNotFoundException('Konto nicht gefunden.');
        }

        return $this->render('modern/billing/ledger_account.html.twig', [
            'st' => $st, 'methods' => LedgerEntry::METHODS, 'probe' => $this->settings()?->isProbe() ?? true,
            'today' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
        ]);
    }

    /** Erfasst eine Zahlung auf dem Konto. */
    public function pay(string $konto, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $r = $this->ledger->recordPayment($this->clientid(), $konto, $request->request->all(), $this->getUser()->getUserIdentifier());
        foreach ($r['errors'] as $e) {
            $this->addFlash('billing_error', $e);
        }
        if ($r['ok']) {
            $this->addFlash('billing', $this->settings()?->isProbe() ?? true
                ? 'Zahlung erfasst – Probebetrieb: Sie wird angezeigt, zählt aber nicht zum Kontostand.' : 'Zahlung erfasst.');
        }

        return $this->redirectToRoute('modern_ledger_show', ['konto' => $konto]);
    }

    /** Storniert eine in FlyRes erfasste Zahlung (Grund Pflicht). */
    public function cancel(string $konto, int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $ok = $this->ledger->cancelPayment($this->clientid(), $id, mb_substr((string) $request->request->get('grund', ''), 0, 255), $this->getUser()->getUserIdentifier());
        $this->addFlash($ok ? 'billing' : 'billing_error', $ok ? 'Zahlung storniert.' : 'Stornieren ging nicht – bitte einen Grund angeben (nur in FlyRes erfasste Zahlungen).');

        return $this->redirectToRoute('modern_ledger_show', ['konto' => $konto]);
    }

    /** Liefert die Abrechnungs-Einstellungen des Mandanten. */
    private function settings(): ?ClientBilling
    {
        return $this->em->find(ClientBilling::class, $this->clientid());
    }

    /** Liefert die Mandanten-ID des angemeldeten Nutzers. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }
}
