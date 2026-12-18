<?php

namespace App\Billing;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Invoice;
use App\Entity\Billing\LedgerEntry;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Kundenkonto (Phase C, docs/abrechnung-phasen-konzept.md): Kontostände aller Kunden, Kontoauszug, Zahlung erfassen
 * und stornieren, Rechnungsbuchung beim Abschließen. Kontostand = Summe der gültigen Buchungen im Echtbetrieb;
 * Probe-Buchungen werden angezeigt, zählen aber nicht. Ein Konto ist entweder ein FlyRes-Konto (Schlüssel „123")
 * oder ein Altkunde ohne FlyRes-Konto (Schlüssel „k<Kundennummer>").
 */
final class Ledger
{
    /** Filter der Kontenübersicht => Bezeichnung. */
    public const FILTERS = ['' => 'alle Konten', 'guthaben' => 'nur Guthaben', 'offen' => 'nur offene', 'ausgeglichen' => 'nur ausgeglichene'];

    /** Bekommt Datenbank und Audit-Log. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Kontostände je Konto (nur echte, gültige Buchungen) mit Name, Kundennummer, letzter Zahlung/Rechnung.
     * @return list<array{key: string, name: string, number: ?string, balance: float, lastPayment: ?string, lastInvoice: ?string, probe: int}>
     */
    public function balances(int $cid, string $filter = '', string $search = ''): array
    {
        $conn = $this->em->getConnection();
        $rows = $conn->fetchAllAssociative(
            "SELECT e.account_id, IF(e.account_id IS NULL, e.customer_number, NULL) AS knr,
                    SUM(IF(e.mode = 'echt' AND e.cancelled_at IS NULL, e.amount, 0)) AS balance,
                    MAX(IF(e.kind = 'zahlung' AND e.mode = 'echt' AND e.cancelled_at IS NULL, e.entry_date, NULL)) AS last_payment,
                    MAX(IF(e.kind = 'rechnung' AND e.mode = 'echt', e.entry_date, NULL)) AS last_invoice,
                    SUM(e.mode = 'probe') AS probe
               FROM fres_ledger_entry e
              WHERE e.clientid = ?
              GROUP BY e.account_id, IF(e.account_id IS NULL, e.customer_number, NULL)", [$cid]);
        $names = $this->names($cid, $rows);
        $out = [];
        foreach ($rows as $r) {
            $key = $r['account_id'] !== null ? (string) $r['account_id'] : 'k' . ($r['knr'] ?? '');
            $b = round((float) $r['balance'], 2);
            if (($filter === 'ausgeglichen' && abs($b) >= 0.005) || ($filter === 'guthaben' && $b < 0.005) || ($filter === 'offen' && $b > -0.005)) {
                continue;
            }
            [$name, $number] = $names[$key] ?? [$r['knr'] === null || $r['knr'] === '' ? 'ohne Kundennummer' : 'Altkunde ' . $r['knr'], $r['knr']];
            if (!self::matches($name . ' ' . $number, $search)) {
                continue;
            }
            $out[] = ['key' => $key, 'name' => $name, 'number' => $number, 'balance' => $b, 'lastPayment' => $r['last_payment'],
                'lastInvoice' => $r['last_invoice'], 'probe' => (int) $r['probe']];
        }
        return self::sorted($out, 'name', 'asc');
    }

    /** Sortierungen der Kontenübersicht (Spaltenkopf => Feld). */
    public const SORTS = ['name' => 'name', 'nummer' => 'number', 'betrag' => 'balance', 'zahlung' => 'lastPayment', 'rechnung' => 'lastInvoice'];

    /**
     * Sortiert die Kontenliste: Namen nach deutschem Alphabet (Umlaute richtig einsortiert), Kundennummern natürlich
     * (2 vor 10), Beträge und Daten der Größe nach; leere Werte immer ans Ende, bei Gleichstand nach Name.
     * @param list<array> $rows
     */
    public static function sorted(array $rows, string $sort, string $dir): array
    {
        $field = self::SORTS[$sort] ?? 'name';
        $coll = class_exists(\Collator::class) ? new \Collator('de_DE') : null;
        $byName = static fn ($a, $b) => $coll ? $coll->compare($a['name'], $b['name']) : strcmp(self::fold($a['name']), self::fold($b['name']));
        usort($rows, static function ($a, $b) use ($field, $dir, $byName) {
            $x = $a[$field];
            $y = $b[$field];
            if (($x === null || $x === '') !== ($y === null || $y === '')) {
                return ($x === null || $x === '') ? 1 : -1;   // leere immer unten
            }
            $c = match ($field) {
                'name'    => $byName($a, $b),
                'number'  => strnatcmp((string) $x, (string) $y),
                'balance' => $x <=> $y,
                default   => strcmp((string) $x, (string) $y),
            };
            $c = $dir === 'desc' ? -$c : $c;

            return $c !== 0 ? $c : $byName($a, $b);
        });

        return $rows;
    }

    /**
     * Suche: jedes Wort muss vorkommen, Reihenfolge egal („Martin Bäuerle" findet „Bäuerle, Martin"),
     * Groß-/Kleinschreibung und Umlaute egal (ä = ae = a, ß = ss).
     */
    public static function matches(string $haystack, string $search): bool
    {
        $hay = self::fold($haystack);
        foreach (preg_split('/\s+/', self::fold($search), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (!str_contains($hay, $word)) {
                return false;
            }
        }

        return true;
    }

    /** Vergleichsform: klein, Umlaute und Akzente aufgelöst (ä/ae → a, ß → ss), Satzzeichen als Leerzeichen. */
    public static function fold(string $s): string
    {
        $s = strtr(mb_strtolower($s), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']);
        if (class_exists(\Normalizer::class)) {
            $s = preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($s, \Normalizer::FORM_D));
        }
        $s = str_replace(['ae', 'oe', 'ue'], ['a', 'o', 'u'], $s);

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    /**
     * Kontoauszug eines Kontos: Buchungen nach Datum mit laufendem Saldo (nur echte, gültige zählen).
     * @return array{key: string, name: string, number: ?string, accountId: ?int, knr: ?string, entries: list<array>, balance: float, probeBalance: float, hasProbe: bool}|null
     */
    public function statement(int $cid, string $key): ?array
    {
        [$acc, $knr] = self::parseKey($key);
        if ($acc === null && $knr === null) {
            return null;
        }
        $conn = $this->em->getConnection();
        [$where, $params] = self::accountWhere('e', $acc, $knr);
        $rows = $conn->fetchAllAssociative(
            "SELECT e.*, i.doc_type, i.number AS invoice_number FROM fres_ledger_entry e LEFT JOIN fres_invoice i ON i.id = e.invoice_id
              WHERE e.clientid = ? AND {$where} ORDER BY e.entry_date, e.id", array_merge([$cid], $params));
        if (!$rows && ($acc === null || !$conn->fetchOne('SELECT id FROM FRes_accounts WHERE id = ? AND clientid = ?', [$acc, $cid]))) {
            return null;
        }
        $run = 0.0;
        $probe = 0.0;
        foreach ($rows as &$r) {
            $counts = $r['mode'] === 'echt' && $r['cancelled_at'] === null;
            if ($counts) {
                $run += (float) $r['amount'];
            }
            if ($r['cancelled_at'] === null) {
                $probe += (float) $r['amount'];
            }
            $r['counts'] = $counts;
            $r['saldo'] = round($run, 2);
        }
        unset($r);
        [$name, $number] = $this->names($cid, [['account_id' => $acc, 'knr' => $knr]])[$acc !== null ? (string) $acc : 'k' . $knr]
            ?? ($knr === '' ? ['ohne Kundennummer', null] : ['Altkunde ' . $knr, $knr]);

        return ['key' => $key, 'name' => $name, 'number' => $number, 'accountId' => $acc, 'knr' => $knr, 'entries' => $rows,
            'balance' => round($run, 2), 'probeBalance' => round($probe, 2), 'hasProbe' => (bool) array_filter($rows, static fn ($r) => $r['mode'] === 'probe')];
    }

    /**
     * Erfasst eine Zahlung (Modus aus den Einstellungen: im Probebetrieb zählt sie nicht). Optional mit Rechnungsnummer.
     * @return array{ok: bool, errors: list<string>}
     */
    public function recordPayment(int $cid, string $key, array $in, string $user): array
    {
        [$acc, $knr] = self::parseKey($key);
        $st = $this->statement($cid, $key);
        if (!$st) {
            return ['ok' => false, 'errors' => ['Dieses Konto gibt es nicht.']];
        }
        $f = new FormInput($in);
        $date = $f->date('datum', 'das Datum');
        $amount = $f->decimal('betrag', 'den Betrag', 2, '0.01', '9999999');
        $method = $f->choice('art', 'die Zahlungsart', array_keys(LedgerEntry::METHODS));
        $text = $f->text('text', 'den Text', 255);
        $ref = $f->text('rechnung', 'die Rechnungsnummer', 20);
        $errors = $f->errors;
        if ($date && $date > new \DateTimeImmutable('today')) {
            $errors[] = 'Das Datum liegt in der Zukunft.';
        }
        $invoiceId = null;
        if ($ref !== null) {
            $invoiceId = $this->em->getConnection()->fetchOne(
                "SELECT id FROM fres_invoice WHERE clientid = ? AND number = ? AND status = 'abgeschlossen' AND doc_type IN ('R','B')
                   AND (account_id <=> ? OR legacy_customer_number <=> ?) ORDER BY id DESC LIMIT 1", [$cid, $ref, $acc, $st['number'] ?? $knr]) ?: null;
            if (!$invoiceId) {
                $errors[] = "Eine Rechnung {$ref} gibt es bei diesem Kunden nicht.";
            }
        }
        if ($errors) {
            return ['ok' => false, 'errors' => $errors];
        }
        $mode = $this->em->find(ClientBilling::class, $cid)?->getInvoiceMode() ?? ClientBilling::MODE_PROBE;
        $e = (new LedgerEntry($cid, LedgerEntry::KIND_PAYMENT, $date, $amount, $mode))
            ->setCustomer($acc, $st['number'] ?? $knr)
            ->describe($method, $text ?? ('Zahlung ' . LedgerEntry::METHODS[$method]), $ref !== null ? 'R' . $ref : null, $invoiceId ? (int) $invoiceId : null)
            ->touchBy($user);
        $this->em->persist($e);
        $this->em->flush();
        $this->audit->log('ledger.payment.create', ['entry' => $e->getId(), 'konto' => $key, 'amount' => $amount, 'method' => $method, 'mode' => $mode]);

        return ['ok' => true, 'errors' => []];
    }

    /**
     * Bucht einen offenen Posten aus (Korrektur über den Rest, Grund Pflicht, stornierbar wie eine Zahlung):
     *  - klein: Rest bis OpenItems::WRITE_OFF_MAX erlassen (z. B. ein paar Cent zu wenig überwiesen);
     *  - Forderung: ganzer Rest uneinbringlich (beliebige Höhe, nur mit Bestätigung) – für den Steuerberater
     *    (Umsatzsteuer-Korrektur) in der Liste „Ausgebucht".
     * Rechnungen über die Rechnungs-ID, Posten ohne Rechnung (Saldenvortrag) über ihre Belegnummer.
     * @param array<string, mixed> $item offener Posten aus OpenItems::forAccount()
     * @return array{ok: bool, errors: list<string>}
     */
    public function writeOff(int $cid, string $key, array $item, string $reason, string $user, bool $badDebt = false, bool $confirmed = false): array
    {
        [$acc, $knr] = self::parseKey($key);
        $st = $this->statement($cid, $key);
        $reason = trim($reason);
        $errors = [];
        if (!$st) {
            $errors[] = 'Diesen Posten gibt es auf dem Konto nicht.';
        } elseif ($item['rest'] < 0.005) {
            $errors[] = 'Dieser Posten ist schon ausgeglichen.';
        } elseif (!$badDebt && $item['rest'] > OpenItems::WRITE_OFF_MAX + 0.004) {
            $errors[] = sprintf('Erlassen geht nur bis %s € Rest – hier sind noch %s € offen. Ist der Betrag uneinbringlich, nimm „Forderung ausbuchen“.',
                number_format(OpenItems::WRITE_OFF_MAX, 2, ',', '.'), number_format($item['rest'], 2, ',', '.'));
        } elseif ($item['invoice'] === null && (string) $item['reference'] === '') {
            $errors[] = 'Dieser Posten hat keine Belegnummer und lässt sich nicht ausbuchen.';
        }
        if ($reason === '') {
            $errors[] = 'Bitte gib einen Grund an.';
        }
        if ($badDebt && !$confirmed) {
            $errors[] = 'Bitte bestätige, dass der Betrag uneinbringlich ist.';
        }
        if ($errors) {
            return ['ok' => false, 'errors' => $errors];
        }
        $mode = $this->em->find(ClientBilling::class, $cid)?->getInvoiceMode() ?? ClientBilling::MODE_PROBE;
        $text = ($badDebt ? OpenItems::TEXT_BAD_DEBT : OpenItems::TEXT_SMALL) . $reason;
        $e = (new LedgerEntry($cid, LedgerEntry::KIND_CORRECTION, new \DateTimeImmutable('today'), number_format($item['rest'], 2, '.', ''), $mode))
            ->setCustomer($acc, $st['number'] ?? $knr)
            ->describe(null, mb_substr($text, 0, 255), $item['reference'], $item['invoice'])
            ->touchBy($user);
        $this->em->persist($e);
        $this->em->flush();
        $this->audit->log($badDebt ? 'ledger.baddebt.create' : 'ledger.writeoff.create',
            ['entry' => $e->getId(), 'konto' => $key, 'posten' => $item['id'], 'invoice' => $item['invoice'], 'amount' => $item['rest'], 'mode' => $mode]);

        return ['ok' => true, 'errors' => []];
    }

    /**
     * Zahlt Guthaben aus (z. B. wenn jemand aufhört): Zahlung mit negativem Betrag, höchstens bis zum Guthaben.
     * @return array{ok: bool, errors: list<string>}
     */
    public function refund(int $cid, string $key, array $in, string $user): array
    {
        [$acc, $knr] = self::parseKey($key);
        $st = $this->statement($cid, $key);
        if (!$st) {
            return ['ok' => false, 'errors' => ['Dieses Konto gibt es nicht.']];
        }
        $f = new FormInput($in);
        $date = $f->date('datum', 'das Datum');
        $amount = $f->decimal('betrag', 'den Betrag', 2, '0.01', '9999999');
        $method = $f->choice('art', 'die Zahlungsart', array_keys(LedgerEntry::METHODS));
        $text = $f->text('text', 'den Text', 255);
        $errors = $f->errors;
        if ($date && $date > new \DateTimeImmutable('today')) {
            $errors[] = 'Das Datum liegt in der Zukunft.';
        }
        $mode = $this->em->find(ClientBilling::class, $cid)?->getInvoiceMode() ?? ClientBilling::MODE_PROBE;
        $credit = $mode === ClientBilling::MODE_PROBE ? $st['probeBalance'] : $st['balance'];
        if ($amount !== null && (float) $amount > $credit + 0.004) {
            $errors[] = sprintf('Es können höchstens %s € ausgezahlt werden (Guthaben).', number_format(max(0, $credit), 2, ',', '.'));
        }
        if ($errors) {
            return ['ok' => false, 'errors' => $errors];
        }
        $e = (new LedgerEntry($cid, LedgerEntry::KIND_PAYMENT, $date, '-' . $amount, $mode))
            ->setCustomer($acc, $st['number'] ?? $knr)
            ->describe($method, $text ?? 'Guthaben ausgezahlt', null, null)
            ->touchBy($user);
        $this->em->persist($e);
        $this->em->flush();
        $this->audit->log('ledger.refund.create', ['entry' => $e->getId(), 'konto' => $key, 'amount' => $amount, 'method' => $method, 'mode' => $mode]);

        return ['ok' => true, 'errors' => []];
    }

    /** Storniert eine in FlyRes erfasste Zahlung, Auszahlung oder Ausbuchung (mit Grund); false, wenn das nicht geht. */
    public function cancelPayment(int $cid, int $id, string $reason, string $user): bool
    {
        $e = $this->em->getRepository(LedgerEntry::class)->findOneBy(['id' => $id, 'clientid' => $cid]);
        if (!$e || trim($reason) === '' || $e->getCancelledAt() || $e->getSource() !== Invoice::SOURCE_FLYRES
            || !in_array($e->getKind(), [LedgerEntry::KIND_PAYMENT, LedgerEntry::KIND_CORRECTION], true)) {
            return false;
        }
        $e->cancel(trim($reason), $user)->touchBy($user);
        $this->em->flush();
        $this->audit->log('ledger.payment.cancel', ['entry' => $id, 'amount' => $e->getAmount(), 'reason' => trim($reason)]);

        return true;
    }

    /** Kontostand eines Kontos (echte, gültige Buchungen): über die Konto-ID, sonst über die Kundennummer (Altkunde). */
    public function balanceOf(int $cid, ?int $accountId, ?string $customerNumber): float
    {
        if ($accountId === null && ($customerNumber === null || $customerNumber === '')) {
            return 0.0;
        }
        $where = $accountId !== null ? 'account_id = ?' : 'account_id IS NULL AND customer_number = ?';

        return round((float) $this->em->getConnection()->fetchOne(
            "SELECT COALESCE(SUM(amount), 0) FROM fres_ledger_entry WHERE clientid = ? AND {$where} AND mode = 'echt' AND cancelled_at IS NULL",
            [$cid, $accountId ?? $customerNumber]), 2);
    }

    /** Bucht eine gerade abgeschlossene Rechnung aufs Kundenkonto (−Brutto, Modus der Rechnung). Teil der Abschluss-Transaktion. */
    public function bookInvoice(Invoice $inv, string $user): void
    {
        $number = $inv->getAccountId() ? $this->em->find(AccountBilling::class, $inv->getAccountId())?->getCustomerNumber() : null;
        $e = (new LedgerEntry($inv->getClientid(), LedgerEntry::KIND_INVOICE, $inv->getInvoiceDate(),
            number_format(-(float) $inv->getGrossTotal(), 2, '.', ''), $inv->getMode()))
            ->setCustomer($inv->getAccountId(), $number ?? $inv->getLegacyCustomerNumber())
            ->describe(null, Invoice::TYPES[$inv->getDocType()] . ' ' . $inv->getNumber(), $inv->getDocType() . $inv->getNumber(), $inv->getId())
            ->touchBy($user);
        $this->em->persist($e);
    }

    /**
     * SQL-Bedingung für ein Konto: FlyRes-Konto über die ID, Altkunde über die Kundennummer, „k" (leer) = Sammelposten
     * der Altbuchungen ohne Kundennummer (meist Barverkäufe).
     * @return array{0: string, 1: list<int|string>}
     */
    public static function accountWhere(string $alias, ?int $acc, ?string $knr): array
    {
        if ($acc !== null) {
            return ["{$alias}.account_id = ?", [$acc]];
        }
        if ((string) $knr === '') {
            return ["{$alias}.account_id IS NULL AND ({$alias}.customer_number IS NULL OR {$alias}.customer_number = '')", []];
        }

        return ["{$alias}.account_id IS NULL AND {$alias}.customer_number = ?", [$knr]];
    }

    /** Zerlegt den Kontoschlüssel: „123" = Konto-ID, „k456" = Altkunde mit Kundennummer 456. */
    public static function parseKey(string $key): array
    {
        if (preg_match('/^\d+$/', $key)) {
            return [(int) $key, null];
        }
        if (preg_match('/^k([0-9A-Za-z]{0,20})$/', $key, $m)) {
            return [null, $m[1]];
        }

        return [null, null];
    }

    /**
     * Name und Kundennummer je Konto: FlyRes-Konto aus Stammdaten, Altkunde aus seinem letzten Beleg.
     * @return array<string, array{0: string, 1: ?string}>
     */
    public function names(int $cid, array $rows): array
    {
        $conn = $this->em->getConnection();
        $accs = array_values(array_filter(array_map(static fn ($r) => $r['account_id'] !== null ? (int) $r['account_id'] : null, $rows)));
        $knrs = array_values(array_filter(array_map(static fn ($r) => $r['account_id'] === null ? (string) $r['knr'] : null, $rows), static fn ($k) => $k !== null && $k !== ''));
        $out = [];
        if ($accs) {
            foreach ($conn->fetchAllAssociative(
                'SELECT a.id, a.firstname, a.lastname, b.company, b.customer_number FROM FRes_accounts a
                   LEFT JOIN fres_account_billing b ON b.account_id = a.id WHERE a.clientid = ? AND a.id IN (?)',
                [$cid, $accs], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER]) as $a) {
                $person = trim($a['lastname'] . ', ' . $a['firstname'], ', ');
                $out[(string) $a['id']] = [$a['company'] ? $a['company'] . ' (' . $person . ')' : $person, $a['customer_number']];
            }
        }
        if ($knrs) {
            foreach ($conn->fetchAllAssociative(
                'SELECT i.legacy_customer_number AS knr, i.name1 FROM fres_invoice i
                   JOIN (SELECT legacy_customer_number, MAX(id) AS id FROM fres_invoice WHERE clientid = ? AND legacy_customer_number IN (?) GROUP BY legacy_customer_number) m ON m.id = i.id',
                [$cid, $knrs], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::STRING]) as $r) {
                $out['k' . $r['knr']] = [(string) $r['name1'], $r['knr']];
            }
        }

        return $out;
    }
}
