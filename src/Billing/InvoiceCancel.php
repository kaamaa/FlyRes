<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Invoice;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Storno einer abgeschlossenen Rechnung (wie im Altsystem): Stornobeleg „T" im selben Nummernkreis mit den Positionen
 * der Rechnung (positiv) und negativer Summe, Bezug auf die Rechnungsnummer, sofort abgeschlossen (PDF, E-Rechnung als
 * Gutschrift 381, Buchung +Brutto aufs Kundenkonto). Die Flüge der Rechnung werden wieder frei; auf Wunsch entsteht gleich
 * ein neuer Entwurf mit denselben Positionen und Flügen zum Korrigieren. Gelöscht wird nie etwas.
 */
final class InvoiceCancel
{
    /** Spalten einer Position, die ins Storno bzw. in den Korrektur-Entwurf übernommen werden (ohne Flug beim Storno). */
    private const LINE_COLUMNS = 'position, kind, text1, text2, quantity, unit, unit_price, rule_price, discount_pct, vat_rate, net, gross, service_date, aircraft, legacy_flight_no, article_id, special_rate_id';

    /** Bekommt Datenbank, Entwürfe (Anschrift), Abschluss und Protokoll. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceDrafts $drafts,
        private readonly InvoiceCloser $closer,
        private readonly AuditLogger $audit,
        private readonly ShopItems $shop,
    ) {
    }

    /**
     * Prüft, ob die Rechnung storniert werden kann; liefert den Grund, warum nicht, oder null.
     * @param array<string, mixed> $inv Zeile aus fres_invoice
     */
    public function blocker(array $inv, ?ClientBilling $s): ?string
    {
        if ($inv['status'] !== Invoice::STATUS_CLOSED || !in_array($inv['doc_type'], ['R', 'B'], true)) {
            return 'Stornieren lassen sich nur abgeschlossene Rechnungen.';
        }
        if ($inv['cancelled_by_id'] !== null || $this->em->getConnection()->fetchOne(
            "SELECT id FROM fres_invoice WHERE clientid = ? AND doc_type = 'T' AND cancels_number = ?", [$inv['clientid'], $inv['number']])) {
            return 'Diese Rechnung ist schon storniert.';
        }
        if (!$s || !$s->isEnabled()) {
            return 'Die Abrechnung ist nicht eingeschaltet.';
        }
        if ($inv['mode'] === ClientBilling::MODE_PROBE && !$s->isProbe()) {
            return 'Probe-Rechnungen gelten nicht – ein Storno ist nicht nötig.';
        }
        if ($inv['mode'] === ClientBilling::MODE_REAL && $s->isProbe()) {
            return 'Gültige Rechnungen werden erst im Echtbetrieb in FlyRes storniert – bis dahin im Altsystem.';
        }

        return null;
    }

    /**
     * Storniert die Rechnung.
     * @return array{ok: bool, message: string, storno: ?int, draft: ?int}
     */
    public function cancel(int $cid, int $id, string $reason, bool $redraft, string $user): array
    {
        $conn = $this->em->getConnection();
        $orig = $conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ? AND clientid = ?', [$id, $cid]);
        if (!$orig) {
            return self::fail('Diese Rechnung gibt es nicht.');
        }
        $s = $this->em->find(ClientBilling::class, $cid);
        if ($why = $this->blocker($orig, $s)) {
            return self::fail($why);
        }
        $reason = trim($reason);
        if ($reason === '') {
            return self::fail('Bitte gib einen Grund für das Storno an.');
        }
        $reason = mb_substr($reason, 0, 200);

        // 1. Stornobeleg als Entwurf: Anschrift und Positionen der Rechnung, Summe negativ, gleich als kontrolliert markiert
        $stornoId = $conn->transactional(function () use ($cid, $orig, $s, $reason, $user, $conn) {
            $st = Invoice::draft($cid, 'T', $s->getInvoiceMode(), new \DateTimeImmutable('today'))
                ->setAccountId($orig['account_id'] !== null ? (int) $orig['account_id'] : null)
                ->setCancelsNumber($orig['number'])
                ->setTitleSubject('Storno-Grund: ' . $reason,
                    sprintf('Storno zu Rechnung %s vom %s', $orig['number'], (new \DateTimeImmutable($orig['invoice_date']))->format('d.m.Y')));
            if ($orig['account_id'] !== null) {
                $this->drafts->applyAddress($st, (int) $orig['account_id']);
            } else {
                $st->setAddress($orig['salutation'], $orig['name1'], $orig['name2'], $orig['attention'], $orig['street'], $orig['zip'], $orig['city'], $orig['country']);
                $st->setLegacyCustomerNumber($orig['legacy_customer_number']);
            }
            $st->setTotals(number_format(-(float) $orig['net_total'], 2, '.', ''), number_format(-(float) $orig['gross_total'], 2, '.', ''));
            $st->markChecked($user);
            $st->touchBy($user);
            $this->em->persist($st);
            $this->em->flush();
            $conn->executeStatement('INSERT INTO fres_invoice_line (invoice_id, ' . self::LINE_COLUMNS . ')
                SELECT ?, ' . self::LINE_COLUMNS . ' FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position, id', [$st->getId(), $orig['id']]);

            return (int) $st->getId();
        });

        // 2. Abschließen wie jeden Beleg (Nummer, PDF, E-Rechnung, Kontostand, Buchung, Archiv)
        $res = $this->closer->close($cid, $stornoId, $user);
        if (!$res['ok']) {
            $this->drafts->deleteDraft($cid, $stornoId);

            return self::fail('Storno nicht möglich: ' . $res['message']);
        }

        // 3. Rechnung als storniert kennzeichnen, Flüge wieder frei; optional Korrektur-Entwurf mit denselben Positionen und Flügen
        $draftId = $conn->transactional(function () use ($cid, $orig, $stornoId, $redraft, $user, $conn) {
            $conn->executeStatement('UPDATE fres_invoice SET cancelled_by_id = ? WHERE id = ?', [$stornoId, $orig['id']]);
            $flights = array_map('intval', $conn->fetchFirstColumn('SELECT id FROM fres_flight WHERE invoice_id = ? AND is_deleted = 0', [$orig['id']]));
            $conn->executeStatement("UPDATE fres_flight SET status = 'geprueft', invoice_id = NULL WHERE invoice_id = ? AND status = 'abgerechnet'", [$orig['id']]);
            if (!$redraft || $orig['account_id'] === null) {
                $this->shop->release([(int) $orig['id']]);   // Shop-Verkäufe wieder offen
                return null;
            }
            $id = $this->drafts->createSingle($cid, (int) $orig['account_id'], $user);
            if (!$id) {
                $this->shop->release([(int) $orig['id']]);
                return null;
            }
            $conn->executeStatement('INSERT INTO fres_invoice_line (invoice_id, ' . self::LINE_COLUMNS . ', flight_id, account_item_id)
                SELECT ?, ' . self::LINE_COLUMNS . ', flight_id, account_item_id FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position, id', [$id, $orig['id']]);
            $this->shop->move((int) $orig['id'], $id);   // Shop-Verkäufe hängen jetzt am Korrektur-Entwurf
            $conn->executeStatement('UPDATE fres_invoice SET net_total = ?, gross_total = ?, subject = ? WHERE id = ?',
                [$orig['net_total'], $orig['gross_total'], 'Korrektur zu Rechnung ' . $orig['number'], $id]);
            if ($flights) {
                $conn->executeStatement("UPDATE fres_flight SET invoice_id = ? WHERE id IN (?) AND status = 'geprueft'",
                    [$id, $flights], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER]);
            }

            return $id;
        });
        $this->em->clear();
        $this->audit->log('invoice.cancel', ['invoice' => $orig['number'], 'storno' => $res['number'], 'reason' => $reason, 'redraft' => $draftId]);

        return ['ok' => true, 'storno' => $stornoId, 'draft' => $draftId,
            'message' => "Rechnung {$orig['number']} storniert (Storno {$res['number']}). Der Betrag ist dem Kundenkonto gutgeschrieben."
                . ($draftId ? ' Ein neuer Entwurf mit denselben Positionen liegt zum Korrigieren bereit.' : '')];
    }

    /** Fehlerergebnis. */
    private static function fail(string $msg): array
    {
        return ['ok' => false, 'message' => $msg, 'storno' => null, 'draft' => null];
    }
}
