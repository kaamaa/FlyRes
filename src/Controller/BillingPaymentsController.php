<?php

namespace App\Controller;

use App\Billing\Ledger;
use App\Billing\OpenItems;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\LedgerEntry;
use App\Security\Voter\BillingVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Geld → Zahlungseingang: den Kontoauszug Zeile für Zeile abarbeiten. Suche nach Rechnungsnummer, Name oder
 * Kundennummer, Betrag (vorbelegt mit dem offenen Rest), Datum, Zahlungsart; danach wieder ins Suchfeld. Darunter die heute
 * erfassten Zahlungen mit Summe zum Abgleich mit dem Kontoauszug. Gebucht wird wie auf dem Kundenkonto (Ledger::recordPayment).
 */
final class BillingPaymentsController extends AbstractController
{
    /** Bekommt Kundenkonten, offene Posten und Datenbank. */
    public function __construct(
        private readonly Ledger $ledger,
        private readonly OpenItems $open,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Zeigt Suche, gewähltes Konto mit offenen Posten und Zahlungsformular sowie die heute erfassten Zahlungen. */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid     = $this->clientid();
        $q       = mb_substr(trim((string) $request->query->get('q', '')), 0, 60);
        $konto   = (string) $request->query->get('konto', '');
        $prefill = ['betrag' => (string) $request->query->get('betrag', ''), 'rechnung' => (string) $request->query->get('rechnung', ''),
                    'datum' => (string) $request->query->get('datum', ''), 'art' => (string) $request->query->get('art', '')];
        $hits    = [];

        // Suche: zuerst eine Rechnungsnummer (genau), sonst Name/Kundennummer
        if ($q !== '' && $konto === '') {
            $inv = $this->em->getConnection()->fetchAssociative(
                "SELECT id, number, account_id, legacy_customer_number FROM fres_invoice
                  WHERE clientid = ? AND number = ? AND status = 'abgeschlossen' AND doc_type IN ('R', 'B') ORDER BY id DESC LIMIT 1", [$cid, $q]);
            if ($inv) {
                $konto = $inv['account_id'] !== null ? (string) $inv['account_id'] : 'k' . $inv['legacy_customer_number'];
                $prefill['rechnung'] = $inv['number'];
            } else {
                $hits = $this->ledger->balances($cid, '', $q);
                if (count($hits) === 1) {
                    $konto = $hits[0]['key'];
                }
            }
        }

        $account = null;
        $items   = [];
        if ($konto !== '') {
            foreach ($this->ledger->balances($cid) as $b) {
                $account = $b['key'] === $konto ? $b : $account;
            }
            $items = array_values(array_filter($this->open->forAccount($cid, $konto), static fn ($i) => $i['rest'] >= 0.005));
            if ($prefill['betrag'] === '') {
                $rest = null;
                foreach ($items as $i) {
                    $rest = $prefill['rechnung'] !== '' && (string) ($i['invNumber'] ?? '') === $prefill['rechnung'] ? $i['rest'] : $rest;
                }
                $rest ??= array_sum(array_column($items, 'rest'));
                $prefill['betrag'] = $rest > 0.004 ? number_format($rest, 2, ',', '') : '';
            }
        }

        return $this->render('modern/billing/payments.html.twig', [
            'q' => $q, 'hits' => $hits, 'konto' => $konto, 'account' => $account, 'items' => $items, 'prefill' => $prefill,
            'methods' => LedgerEntry::METHODS, 'today' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'todayList' => $this->today($cid), 'probe' => $this->em->find(ClientBilling::class, $cid)?->isProbe() ?? true,
        ]);
    }

    /** Bucht die Zahlung auf das gewählte Konto und geht zurück zur leeren Suche (bei Fehler: zurück mit den Eingaben). */
    public function save(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $in    = $request->request->all();
        $konto = (string) ($in['konto'] ?? '');
        $r     = $this->ledger->recordPayment($this->clientid(), $konto, $in, $this->getUser()->getUserIdentifier());
        if (!$r['ok']) {
            foreach ($r['errors'] as $e) {
                $this->addFlash('billing_error', $e);
            }

            return $this->redirectToRoute('modern_payments', ['konto' => $konto, 'betrag' => (string) ($in['betrag'] ?? ''),
                'rechnung' => (string) ($in['rechnung'] ?? ''), 'datum' => (string) ($in['datum'] ?? ''), 'art' => (string) ($in['art'] ?? '')]);
        }
        $this->addFlash('billing', sprintf('Zahlung über %s € für %s erfasst – weiter mit der nächsten Zeile des Kontoauszugs.',
            (string) ($in['betrag'] ?? ''), (string) ($in['name'] ?? 'den Kunden')));

        return $this->redirectToRoute('modern_payments', ['datum' => (string) ($in['datum'] ?? ''), 'art' => (string) ($in['art'] ?? '')]);
    }

    /**
     * Heute in FlyRes erfasste Zahlungen (nicht storniert), neueste zuerst – zum Abgleich mit dem Kontoauszug.
     * @return list<array<string, mixed>>
     */
    private function today(int $cid): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT id, account_id, customer_number, entry_date, method, amount, reference, mode, created_at, created_by
               FROM fres_ledger_entry
              WHERE clientid = ? AND kind = 'zahlung' AND source = 'flyres' AND cancelled_at IS NULL AND created_at >= ?
              ORDER BY created_at DESC, id DESC",
            [$cid, (new \DateTimeImmutable('today'))->format('Y-m-d H:i:s')]);
        $names = $this->ledger->names($cid, array_map(static fn ($r) => ['account_id' => $r['account_id'], 'knr' => $r['account_id'] === null ? $r['customer_number'] : null], $rows));
        foreach ($rows as &$r) {
            $key = $r['account_id'] !== null ? (string) $r['account_id'] : 'k' . $r['customer_number'];
            $r['key']  = $key;
            $r['name'] = $names[$key][0] ?? ('Kunde ' . $r['customer_number']);
        }
        unset($r);

        return $rows;
    }

    /** Liefert die Mandanten-ID des angemeldeten Nutzers. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }
}
