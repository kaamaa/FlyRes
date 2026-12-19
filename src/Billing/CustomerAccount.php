<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Flight;
use App\Entity\Billing\Invoice;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Kundensicht „Mein Konto" (Phase D): Kontostand und Kontoauszug des angemeldeten Kunden, seine Rechnungen und was
 * noch nicht abgerechnet ist (erfasste Flüge mit Kosten nach aktuellen Preisen; vergangene Reservierungen ohne Flug nur als
 * Liste – geflogen wird im Schnitt nur die Hälfte der reservierten Zeit, ein Betrag daraus wäre irreführend).
 * Zeigt nur Gültiges: echte, nicht stornierte Buchungen und abgeschlossene echte Rechnungen – nie Probe-Daten.
 */
final class CustomerAccount
{
    /** Reservierungen ohne Flug zählen nur ab dem Vormonat (ältere sind meist ausgefallene Termine ohne Vermerk). */
    private const BOOKING_MONTHS_BACK = 1;

    /** Bekommt Datenbank, Kundenkonto, Kostenrechnung und Flugbuch. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Ledger $ledger,
        private readonly FlightCost $cost,
        private readonly FlightLog $log,
    ) {
    }

    /** Liefert, ob der Kunde „Mein Konto" sehen darf: Abrechnung an und Kundensicht freigegeben (Admins: Vorschau). */
    public function visibleFor(int $cid, bool $isBillingAdmin): bool
    {
        $s = $this->em->find(ClientBilling::class, $cid);
        if (!$s || !$s->isEnabled()) {
            return false;
        }

        return $s->isCustomerPortal() || $isBillingAdmin;
    }

    /** Liefert, ob die Kundensicht für Kunden freigegeben ist (sonst nur Vorschau für Admins). */
    public function isReleased(int $cid): bool
    {
        return (bool) $this->em->find(ClientBilling::class, $cid)?->isCustomerPortal();
    }

    /**
     * Alles für die Seite „Mein Konto" eines Kunden.
     * @return array{balance: float, entries: list<array>, invoices: list<array>, flights: list<array>, flightsSum: float,
     *               bookings: list<array>, expected: float}
     */
    public function overview(int $cid, int $accountId): array
    {
        $conn = $this->em->getConnection();
        $entries = $conn->fetchAllAssociative(
            "SELECT e.entry_date, e.kind, e.method, e.amount, e.text, e.reference, e.invoice_id
               FROM fres_ledger_entry e
              WHERE e.clientid = ? AND e.account_id = ? AND e.mode = 'echt' AND e.cancelled_at IS NULL
              ORDER BY e.entry_date, e.id", [$cid, $accountId]);
        $run = 0.0;
        foreach ($entries as &$e) {
            $run += (float) $e['amount'];
            $e['saldo'] = round($run, 2);
        }
        unset($e);

        $invoices = $conn->fetchAllAssociative(
            "SELECT id, doc_type, number, invoice_date, gross_total, pdf_path FROM fres_invoice
              WHERE clientid = ? AND account_id = ? AND status = ? AND mode = 'echt'
              ORDER BY invoice_date DESC, id DESC", [$cid, $accountId, Invoice::STATUS_CLOSED]);

        $balance = round($run, 2);
        [$flights, $flightsSum] = $this->unbilledFlights($cid, $accountId, max(0.0, $balance));
        $bookings = $this->openBookings($cid, $accountId);
        // offene Shop-Verkäufe (kommen mit der nächsten Rechnung)
        $items = $conn->fetchAllAssociative(
            'SELECT item_date, text1, quantity, unit, ROUND(net * (1 + vat_rate / 100), 2) AS gross FROM fres_account_item
              WHERE clientid = ? AND account_id = ? AND invoice_id IS NULL AND is_deleted = 0 ORDER BY item_date, id', [$cid, $accountId]);
        $itemsSum = round(array_sum(array_map(static fn ($i) => (float) $i['gross'], $items)), 2);

        return ['balance' => $balance, 'entries' => array_reverse($entries), 'invoices' => $invoices,
            'flights' => $flights, 'flightsSum' => $flightsSum, 'bookings' => $bookings, 'items' => $items, 'itemsSum' => $itemsSum,
            'unbilledSum' => round($flightsSum + $itemsSum, 2), 'expected' => round($balance - $flightsSum - $itemsSum, 2)];
    }

    /**
     * Rechnung des Kunden für den Download: nur eigene, abgeschlossene, echte Belege.
     * @return array<string, mixed>|null
     */
    public function invoice(int $cid, int $accountId, int $id): ?array
    {
        return $this->em->getConnection()->fetchAssociative(
            "SELECT * FROM fres_invoice WHERE id = ? AND clientid = ? AND account_id = ? AND status = ? AND mode = 'echt'",
            [$id, $cid, $accountId, Invoice::STATUS_CLOSED]) ?: null;
    }

    /**
     * Erfasste, noch nicht abgerechnete Flüge des Kunden (erfasst/geprüft) mit Kosten nach den aktuellen Preisen –
     * Rabatt wie im Abrechnungslauf nur, solange das Guthaben ($credit) für ganze Positionen reicht.
     * @return array{0: list<array>, 1: float}
     */
    private function unbilledFlights(int $cid, int $accountId, float $credit): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn(
            'SELECT id FROM fres_flight WHERE clientid = ? AND is_deleted = 0 AND status IN (?, ?)
                AND COALESCE(invoice_account_id, pilot_account_id) = ?',
            [$cid, Flight::STATUS_CAPTURED, Flight::STATUS_CHECKED, $accountId]);
        if (!$ids) {
            return [[], 0.0];
        }
        $flights = $this->em->getRepository(Flight::class)->findBy(['id' => $ids], ['flightDate' => 'ASC', 'takeoffUtc' => 'ASC']);
        $costs = $this->cost->forFlights($cid, $flights, FlightLog::typeKinds($this->log->typesById($cid)));
        $noDiscount = self::limitDiscountToCredit($costs, array_map(static fn (Flight $f) => (int) $f->getId(), $flights), $credit);
        $planes = $this->planes($cid);
        $out = [];
        $sum = 0.0;
        foreach ($flights as $f) {
            $c = $costs[(int) $f->getId()] ?? ['gross' => 0.0, 'missing' => []];
            $sum += $c['gross'];
            $out[] = ['date' => $f->getFlightDate(), 'aircraft' => $planes[$f->getAircraftId()] ?? '', 'route' => $f->getDepIcao() . ' – ' . $f->getArrIcao(),
                'minutes' => $f->getBlockMinutes(), 'gross' => $c['gross'], 'incomplete' => (bool) $c['missing'],
                'noDiscount' => isset($noDiscount[(int) $f->getId()])];
        }

        return [$out, round($sum, 2)];
    }

    /**
     * Rabattgrenze wie im Abrechnungslauf (InvoiceDrafts::limitDiscountToCredit): Flüge der Reihe nach, je Flug Flugzeug-
     * dann Lehrerposition; passt die Position mit Rabatt (brutto) noch ins restliche Guthaben, bleibt der Rabatt, sonst
     * entfällt er für diese Position (Betrag steigt). Ändert $costs; liefert die Flug-IDs, bei denen Rabatt entfiel.
     * @param array<int, array<string, mixed>> $costs Kosten je Flug-ID aus FlightCost::forFlights
     * @param list<int> $order Flug-IDs in Rechnungsreihenfolge
     * @return array<int, true>
     */
    public static function limitDiscountToCredit(array &$costs, array $order, float $credit): array
    {
        $dropped = [];
        foreach ($order as $id) {
            $d = $costs[$id]['discount'] ?? null;
            if (!$d) {
                continue;
            }
            foreach (['aircraft', 'instructor'] as $part) {
                $pos = $costs[$id][$part] ?? null;
                $off = (float) ($d[$part] ?? 0);
                if (!$pos || $off == 0.0) {
                    continue;
                }
                $factor = 1 + $pos['vat'] / 100;
                $gross  = round(round($pos['net'] + $off, 2) * $factor, 2);
                if ($gross <= $credit + 0.005) {
                    $credit = round($credit - $gross, 2);
                } else {
                    $costs[$id]['gross'] = round($costs[$id]['gross'] - round($off * $factor, 2), 2);
                    $dropped[$id] = true;
                }
            }
        }

        return $dropped;
    }

    /**
     * Vergangene Reservierungen des Kunden ohne erfassten Flug und ohne „kein Flug"-Vermerk (ab Vormonat, höchstens 12 Stunden).
     * @return list<array{start: \DateTimeImmutable, aircraft: string}>
     */
    private function openBookings(int $cid, int $accountId): array
    {
        $from = (new \DateTimeImmutable('first day of this month midnight'))->modify('-' . self::BOOKING_MONTHS_BACK . ' month');
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT b.aircraftID, b.itemstart FROM FRes_booking b
              WHERE b.clientid = ? AND b.owner_user_id = ? AND b.status = '0' AND b.itemstart >= ? AND b.itemstop <= ?
                AND TIMESTAMPDIFF(MINUTE, b.itemstart, b.itemstop) <= 720
                AND (b.capture_state IS NULL OR b.capture_state = '')
                AND NOT EXISTS (SELECT 1 FROM fres_flight f WHERE f.booking_id = b.id AND f.is_deleted = 0)
              ORDER BY b.itemstart",
            [$cid, $accountId, $from->format('Y-m-d H:i:s'), (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        $planes = $this->planes($cid);

        return array_map(static fn (array $r) => ['start' => new \DateTimeImmutable($r['itemstart']), 'aircraft' => $planes[(int) $r['aircraftID']] ?? ''], $rows);
    }

    /** Kennzeichen der Flugzeuge je ID. */
    private function planes(int $cid): array
    {
        return array_map('strval', $this->em->getConnection()->fetchAllKeyValue(
            'SELECT id, kennung FROM FRes_aircraft WHERE clientid = ?', [$cid]));
    }
}
