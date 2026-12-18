<?php

namespace App\Controller;

use App\Billing\Ledger;
use App\Billing\OpenItems;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\LedgerEntry;
use App\Security\Voter\BillingVoter;
use App\Service\OpenTabs;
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
        private readonly OpenTabs $tabs,
        private readonly OpenItems $open,
    ) {
    }

    use RemembersListQuery;

    /**
     * Geöffnete Konto-Reiter für die Kopfzeile.
     * @return list<array>
     */
    private function openTabs(?string $active): array
    {
        return array_map(static fn (array $t) => $t + ['icon' => 'user', 'close' => ['area' => 'konten', 'key' => $t['key']]],
            $this->tabs->items('konten', $active));
    }

    /** Parameter der Kontenübersicht, die beim Kontoauszug mitgeführt werden (zurück zur gleichen Auswahl). */
    private const LIST_KEYS = ['filter', 'q', 'sort', 'dir'];

    /** Kontenübersicht mit Filter (Guthaben/offen/alle), Suche und Sortierung per Spaltenkopf, Summen oben. */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        if ($back = $this->rememberListQuery($request, 'ledger', self::LIST_KEYS, 'modern_ledger')) {
            return $back;
        }
        $filter = (string) $request->query->get('filter', '');
        $filter = array_key_exists($filter, Ledger::FILTERS) ? $filter : '';
        $q = mb_substr(trim((string) $request->query->get('q', '')), 0, 60);
        $sort = (string) $request->query->get('sort', 'name');
        $sort = isset(Ledger::SORTS[$sort]) ? $sort : 'name';
        $dir = $request->query->get('dir') === 'desc' ? 'desc' : 'asc';
        $rows = Ledger::sorted($this->ledger->balances($this->clientid(), $filter, $q), $sort, $dir);
        $credit = array_filter($rows, static fn ($r) => $r['balance'] > 0.005);
        $open = array_filter($rows, static fn ($r) => $r['balance'] < -0.005);

        return $this->render('modern/billing/ledger.html.twig', [
            'rows' => $rows, 'filter' => $filter, 'filters' => Ledger::FILTERS, 'q' => $q, 'sort' => $sort, 'dir' => $dir,
            'listQuery' => self::listQuery($request), 'openTabs' => $this->openTabs(null),
            'credit' => [count($credit), array_sum(array_column($credit, 'balance'))],
            'open' => [count($open), array_sum(array_column($open, 'balance'))],
            'probe' => $this->settings()?->isProbe() ?? true,
        ]);
    }

    /**
     * Nur die erlaubten Listen-Parameter als einfache Werte – sie hängen an den Links zum Kontoauszug und zurück.
     * @return array<string, string>
     */
    private static function listQuery(Request $request): array
    {
        $out = [];
        foreach (self::LIST_KEYS as $k) {
            $v = $request->query->all()[$k] ?? null;
            if (is_scalar($v) && (string) $v !== '') {
                $out[$k] = mb_substr((string) $v, 0, 60);
            }
        }

        return $out;
    }

    /** Kontoauszug eines Kunden mit Formular „Zahlung erfassen". */
    public function show(string $konto, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $st = $this->ledger->statement($this->clientid(), $konto);
        if (!$st) {
            throw $this->createNotFoundException('Konto nicht gefunden.');
        }

        $this->tabs->touch('konten', $st['key'], mb_strimwidth($st['name'], 0, 24, '…'), $this->generateUrl('modern_ledger_show', ['konto' => $st['key']]));

        $items = $this->open->forAccount($this->clientid(), $st['key']);
        $byInvoice = [];
        foreach ($items as $i) {
            if ($i['invoice'] !== null) {
                $byInvoice[$i['invoice']] = $i;
            }
        }
        $openList = array_values(array_filter($items, static fn ($i) => $i['rest'] >= 0.005));

        return $this->render('modern/billing/ledger_account.html.twig', [
            'openTabs' => $this->openTabs($st['key']),
            'st' => $st, 'methods' => LedgerEntry::METHODS, 'probe' => $this->settings()?->isProbe() ?? true,
            'today' => (new \DateTimeImmutable('today'))->format('Y-m-d'), 'listQuery' => self::listQuery($request),
            'openItems' => array_reverse($openList), 'byInvoice' => $byInvoice, 'statusNames' => OpenItems::STATUS,
            'writeOffMax' => OpenItems::WRITE_OFF_MAX,
            'prefill' => ['betrag' => mb_substr((string) $request->query->get('betrag', ''), 0, 12), 'rechnung' => mb_substr((string) $request->query->get('rechnung', ''), 0, 20)],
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

        return $this->redirectToRoute('modern_ledger_show', ['konto' => $konto] + self::listQuery($request));
    }

    /** Zahlt Guthaben aus (höchstens bis zum Guthaben). */
    public function refund(string $konto, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $r = $this->ledger->refund($this->clientid(), $konto, $request->request->all(), $this->getUser()->getUserIdentifier());
        foreach ($r['errors'] as $e) {
            $this->addFlash('billing_error', $e);
        }
        if ($r['ok']) {
            $this->addFlash('billing', 'Auszahlung erfasst.');
        }

        return $this->redirectToRoute('modern_ledger_show', ['konto' => $konto] + self::listQuery($request));
    }

    /** Bucht einen offenen Posten aus: kleinen Rest erlassen (bis 5 €) oder Forderung als uneinbringlich (art=forderung). */
    public function writeOff(string $konto, int $posten, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $item = null;
        foreach ($this->open->forAccount($this->clientid(), $konto) as $i) {
            if ($i['id'] === $posten) {
                $item = $i;
            }
        }
        $bad = $request->request->get('art') === 'forderung';
        $r = $item
            ? $this->ledger->writeOff($this->clientid(), $konto, $item, mb_substr((string) $request->request->get('grund', ''), 0, 200),
                $this->getUser()->getUserIdentifier(), $bad, $request->request->get('bestaetigt') === '1')
            : ['ok' => false, 'errors' => ['Diesen Posten gibt es auf dem Konto nicht.']];
        foreach ($r['errors'] as $e) {
            $this->addFlash('billing_error', $e);
        }
        if ($r['ok']) {
            $this->addFlash('billing', $bad
                ? 'Forderung ausgebucht – sie steht jetzt in der Liste „Ausgebucht“ (für den Steuerberater).'
                : 'Rest erlassen – der Posten ist damit ausgeglichen.');
        }

        return $this->redirectToRoute('modern_ledger_show', ['konto' => $konto] + self::listQuery($request));
    }

    /** Erlassene Reste und ausgebuchte Forderungen (für den Steuerberater); ?format=csv als Datei. */
    public function writtenOff(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $rows = $this->open->writtenOff($this->clientid());
        if ($request->query->get('format') === 'csv') {
            $csv = "\u{FEFF}Datum;Kunde;Kundennummer;Beleg;Art;Betrag €;Grund;erfasst von\r\n";
            foreach ($rows as $r) {
                $csv .= implode(';', array_map(static fn ($v) => str_replace(';', ',', (string) $v), [$r['date'], $r['name'], $r['number'] ?? '',
                    $r['reference'] ?? '', $r['kind'], number_format($r['amount'], 2, ',', ''), $r['reason'], $r['by'] ?? ''])) . "\r\n";
            }

            return new Response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
                'Content-Disposition' => 'attachment; filename="ausgebucht-' . date('Y-m-d') . '.csv"']);
        }

        return $this->render('modern/billing/written_off.html.twig', [
            'rows' => $rows, 'total' => array_sum(array_column($rows, 'amount')), 'openTabs' => $this->openTabs(null),
        ]);
    }

    /** Offene Posten: alle Rechnungen mit Rest, älteste zuerst, mit Filter; ?format=csv als Datei. */
    public function openItems(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $filter = (string) $request->query->get('filter', '');
        $filter = array_key_exists($filter, OpenItems::FILTERS) ? $filter : '';
        $rows = $this->open->all($this->clientid(), $filter);
        if ($request->query->get('format') === 'csv') {
            $num = static fn (float $v) => number_format($v, 2, ',', '');
            $csv = "\u{FEFF}Kunde;Kundennummer;Beleg;Datum;fällig;Betrag €;bezahlt €;offen €;Status\r\n";
            foreach ($rows as $r) {
                $csv .= implode(';', [str_replace(';', ',', $r['name']), $r['number'] ?? '', $r['reference'] ?? '', $r['date'], $r['due'] ?? '',
                    $num($r['amount']), $num($r['paid']), $num($r['rest']), OpenItems::STATUS[$r['status']]]) . "\r\n";
            }

            return new Response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
                'Content-Disposition' => 'attachment; filename="offene-posten-' . date('Y-m-d') . '.csv"']);
        }

        return $this->render('modern/billing/open_items.html.twig', [
            'rows' => $rows, 'filter' => $filter, 'filters' => OpenItems::FILTERS, 'statusNames' => OpenItems::STATUS,
            'total' => array_sum(array_column($rows, 'rest')), 'probe' => $this->open->withProbe($this->clientid()),
            'openTabs' => $this->openTabs(null),
        ]);
    }

    /** Storniert eine in FlyRes erfasste Zahlung (Grund Pflicht). */
    public function cancel(string $konto, int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $ok = $this->ledger->cancelPayment($this->clientid(), $id, mb_substr((string) $request->request->get('grund', ''), 0, 255), $this->getUser()->getUserIdentifier());
        $this->addFlash($ok ? 'billing' : 'billing_error', $ok ? 'Zahlung storniert.' : 'Stornieren ging nicht – bitte einen Grund angeben (nur in FlyRes erfasste Zahlungen).');

        return $this->redirectToRoute('modern_ledger_show', ['konto' => $konto] + self::listQuery($request));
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
