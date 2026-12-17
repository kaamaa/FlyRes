<?php

namespace App\Controller;

use App\Billing\Customers;
use App\Billing\DraftEditor;
use App\Billing\Ledger;
use App\Billing\ShopItems;
use App\Security\Voter\BillingVoter;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Shop: Verkäufe (Artikel aus der Liste oder Freitext) als offene Positionen am Kundenkonto erfassen,
 * ändern und löschen. Der nächste Abrechnungslauf nimmt sie auf die Monatsrechnung. Nur mit Recht BILLING.
 */
final class BillingShopController extends AbstractController
{
    /** Bekommt Shop, Entwurfslogik (Artikelauswahl) und Datenbank. */
    public function __construct(
        private readonly ShopItems $shop,
        private readonly DraftEditor $editor,
        private readonly Connection $conn,
    ) {
    }

    /** Übersicht: Kunde suchen und alle offenen Verkäufe. */
    public function index(Request $request, Customers $customers): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        $q = mb_substr(trim((string) $request->query->get('q', '')), 0, 60);
        $found = [];
        if ($q !== '') {
            foreach ($customers->list($cid) as $c) {
                $name = trim(($c['lastname'] ?? '') . ($c['firstname'] ? ', ' . $c['firstname'] : ''));
                if (Ledger::matches($name . ' ' . $c['customerNumber'] . ' ' . $c['company'] . ' ' . $c['city'], $q)) {
                    $found[] = ['id' => $c['id'], 'name' => $name, 'number' => $c['customerNumber'], 'company' => $c['company'], 'city' => $c['city']];
                }
            }
        }
        $open = $this->shop->open($cid);

        return $this->render('modern/billing/shop.html.twig', [
            'q' => $q, 'found' => array_slice($found, 0, 40), 'more' => max(0, count($found) - 40), 'open' => $open,
            'openNet' => array_sum(array_map(static fn ($r) => (float) $r['net'], $open)),
            'openGross' => array_sum(array_map(static fn ($r) => (float) $r['gross'], $open)),
        ]);
    }

    /** Verkäufe eines Kunden: erfassen, offene ändern/löschen, zuletzt abgerechnete ansehen. */
    public function account(int $konto, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        $acc = $this->customer($konto);
        $edit = null;
        if ($e = (int) $request->query->get('bearbeiten', 0)) {
            $item = $this->shop->find($cid, $e);
            if ($item && $item->getAccountId() === $konto && $item->getInvoiceId() === null && !$item->isDeleted()) {
                $edit = $item;
            }
        }

        return $this->render('modern/billing/shop_account.html.twig', [
            'acc' => $acc, 'open' => $this->shop->open($cid, $konto), 'billed' => $this->shop->billed($cid, $konto),
            'articles' => $this->editor->articleChoicesFor($cid, $konto), 'edit' => $edit,
            'defaultVat' => self::num((string) ($this->conn->fetchOne('SELECT default_vat_rate FROM fres_client_billing WHERE clientid = ?', [$cid]) ?: '19')),
        ]);
    }

    /** Speichert einen neuen oder geänderten offenen Verkauf. */
    public function save(int $konto, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $this->customer($konto);
        $id = (int) $request->request->get('id', 0);
        $r = $this->shop->save($this->clientid(), $konto, (array) ($request->request->all()['v'] ?? []), $this->getUser()->getUserIdentifier(), $id ?: null);
        foreach ($r['errors'] as $e) {
            $this->addFlash('billing_error', $e);
        }
        if ($r['ok']) {
            $this->addFlash('billing', $id ? 'Verkauf geändert.' : 'Verkauf erfasst – er kommt mit der nächsten Abrechnung auf die Rechnung.');
        }

        return $this->redirectToRoute('modern_shop_account', ['konto' => $konto] + (!$r['ok'] && $id ? ['bearbeiten' => $id] : []));
    }

    /** Löscht einen offenen Verkauf. */
    public function delete(int $konto, int $item): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $this->customer($konto);
        $ok = ($i = $this->shop->find($this->clientid(), $item)) && $i->getAccountId() === $konto && $this->shop->delete($this->clientid(), $item, $this->getUser()->getUserIdentifier());
        $this->addFlash($ok ? 'billing' : 'billing_error', $ok ? 'Verkauf gelöscht.' : 'Dieser Verkauf ist nicht mehr offen.');

        return $this->redirectToRoute('modern_shop_account', ['konto' => $konto]);
    }

    /** Lädt den Kunden des Mandanten (Name, Kundennummer) oder 404. */
    private function customer(int $konto): array
    {
        $acc = $this->conn->fetchAssociative('SELECT a.id, a.firstname, a.lastname, b.customer_number FROM FRes_accounts a
            LEFT JOIN fres_account_billing b ON b.account_id = a.id WHERE a.id = ? AND a.clientid = ? AND (a.is_deleted = 0 OR a.is_deleted IS NULL)',
            [$konto, $this->clientid()]);
        if (!$acc) {
            throw $this->createNotFoundException('Kunde nicht gefunden.');
        }

        return $acc;
    }

    /** Zahl fürs Eingabefeld: Komma, ohne überflüssige Nullen. */
    private static function num(string $v): string
    {
        return str_replace('.', ',', rtrim(rtrim($v, '0'), '.'));
    }

    /** Liefert den Mandanten des angemeldeten Kontos. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }
}
