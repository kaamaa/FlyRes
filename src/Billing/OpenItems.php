<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Offene Posten (Martin 2026-12-18): Der Kontostand bleibt die Wahrheit; daraus wird je Rechnung abgeleitet, ob sie
 * bezahlt, teilweise bezahlt oder offen ist. Zahlungen, Gutschriften und Guthaben gleichen die älteste offene Rechnung
 * zuerst aus. Ausnahme: Ist bei einer Zahlung eine Rechnung angegeben (bzw. bei einem Storno die aufgehobene Rechnung,
 * bei einer Ausbuchung die ausgebuchte, bei Altsystem-Zahlungen die Rechnungsnummer im Text), geht der Betrag zuerst dorthin. Niemand muss von Hand „ausziffern".
 */
final class OpenItems
{
    /** Bis zu diesem Rest (€) darf eine Rechnung ausgebucht werden. */
    public const WRITE_OFF_MAX = 5.00;

    /** Bekommt Datenbank und Kundenkonto-Dienst (für Namen). */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Ledger $ledger,
    ) {
    }

    /**
     * Verteilt die Gutschriften eines Kontos auf seine Belastungen: zuerst gezielte (Ziel-Rechnung), dann der Rest
     * an die älteste offene Belastung. Reine Rechnung ohne Datenbank.
     * @param list<array{id: int, date: string, amount: float, invoice: ?int, target: ?int}> $entries gültige Buchungen
     *        (invoice = Beleg der Buchung, target = Rechnung, auf die eine Gutschrift zielt)
     * @return array<int, array{id: int, date: string, amount: float, paid: float, rest: float, invoice: ?int}> Belastungen je Buchungs-ID, älteste zuerst
     */
    public static function allocate(array $entries): array
    {
        usort($entries, static fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        $debits = [];
        $byInvoice = [];
        foreach ($entries as $e) {
            if ($e['amount'] < -0.004) {
                $debits[$e['id']] = ['id' => $e['id'], 'date' => $e['date'], 'amount' => round(-$e['amount'], 2), 'paid' => 0.0, 'rest' => round(-$e['amount'], 2), 'invoice' => $e['invoice']];
                if ($e['invoice'] !== null) {
                    $byInvoice[$e['invoice']] = $e['id'];
                }
            }
        }
        $pool = 0.0;
        foreach ($entries as $e) {
            if ($e['amount'] <= 0.004) {
                continue;
            }
            $left = $e['amount'];
            $d = $e['target'] !== null ? ($byInvoice[$e['target']] ?? null) : null;
            if ($d !== null) {
                $use = min($left, $debits[$d]['rest']);
                $debits[$d]['paid'] = round($debits[$d]['paid'] + $use, 2);
                $debits[$d]['rest'] = round($debits[$d]['rest'] - $use, 2);
                $left -= $use;
            }
            $pool += $left;
        }
        foreach ($debits as &$d) {
            if ($pool < 0.005) {
                break;
            }
            $use = min($pool, $d['rest']);
            $d['paid'] = round($d['paid'] + $use, 2);
            $d['rest'] = round($d['rest'] - $use, 2);
            $pool -= $use;
        }
        unset($d);

        return $debits;
    }

    /** Ob Probe-Buchungen mitzählen (im Probebetrieb, damit man die Abläufe ausprobieren kann). */
    public function withProbe(int $cid): bool
    {
        return $this->em->find(ClientBilling::class, $cid)?->isProbe() ?? true;
    }

    /**
     * Rechnungen und andere Belastungen eines Kontos mit bezahltem Betrag, Rest und Status, neueste zuerst.
     * @return list<array<string, mixed>>
     */
    public function forAccount(int $cid, string $key): array
    {
        [$acc, $knr] = Ledger::parseKey($key);
        if ($acc === null && $knr === null) {
            return [];
        }
        $where = $acc !== null ? 'e.account_id = ?' : 'e.account_id IS NULL AND e.customer_number = ?';

        return array_reverse($this->build($cid, $where, [$acc ?? $knr])[$key] ?? []);
    }

    /**
     * Alle offenen Posten des Mandanten (Rest > 0), älteste zuerst, mit Kundenname; Filter: '' alle, 'ueberfaellig', 'teilweise'.
     * @return list<array<string, mixed>>
     */
    public function all(int $cid, string $filter = ''): array
    {
        $byKey = $this->build($cid, '1 = 1', []);
        $names = $this->ledger->names($cid, array_map(static function (string $k) {
            [$acc, $knr] = Ledger::parseKey($k);

            return ['account_id' => $acc, 'knr' => $knr];
        }, array_map('strval', array_keys($byKey))));
        $out = [];
        foreach ($byKey as $key => $items) {
            foreach ($items as $i) {
                if ($i['rest'] < 0.005 || ($filter === 'ueberfaellig' && $i['status'] !== 'ueberfaellig') || ($filter === 'teilweise' && $i['paid'] < 0.005)) {
                    continue;
                }
                [$name, $number] = $names[(string) $key] ?? ['Altkunde ' . substr((string) $key, 1), null];
                $out[] = $i + ['key' => (string) $key, 'name' => $name, 'number' => $number];
            }
        }
        usort($out, static fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return $out;
    }

    /** Filter der Liste „Offene Posten“. */
    public const FILTERS = ['' => 'alle offenen', 'ueberfaellig' => 'überfällig', 'teilweise' => 'teilweise bezahlt'];

    /**
     * Liest die gültigen Buchungen (mit Beleg, Storno-Bezug, Fälligkeit) und verteilt sie je Konto.
     * @return array<string, list<array<string, mixed>>>
     */
    private function build(int $cid, string $where, array $params): array
    {
        $modes = $this->withProbe($cid) ? "('echt','probe')" : "('echt')";
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT e.id, e.account_id, e.customer_number, e.entry_date, e.amount, e.kind, e.text, e.reference, e.invoice_id, e.mode,
                    i.doc_type, i.number, i.due_date, o.id AS cancels_id
               FROM fres_ledger_entry e
               LEFT JOIN fres_invoice i ON i.id = e.invoice_id
               LEFT JOIN fres_invoice o ON o.cancelled_by_id = e.invoice_id AND e.amount > 0
              WHERE e.clientid = ? AND {$where} AND e.cancelled_at IS NULL AND e.mode IN {$modes}", array_merge([$cid], $params));
        $groups = [];
        $info = [];
        foreach ($rows as $r) {
            $key = $r['account_id'] !== null ? (string) $r['account_id'] : 'k' . $r['customer_number'];
            $groups[$key][] = ['id' => (int) $r['id'], 'date' => $r['entry_date'], 'amount' => (float) $r['amount'],
                'invoice' => $r['invoice_id'] !== null ? (int) $r['invoice_id'] : null,
                'target' => $r['cancels_id'] !== null ? (int) $r['cancels_id'] : ($r['invoice_id'] !== null && (float) $r['amount'] > 0 && $r['kind'] !== 'rechnung' ? (int) $r['invoice_id'] : null)];
            $info[(int) $r['id']] = $r;
        }
        // Altsystem-Zahlungen nennen die Rechnung nur im Text („Re.Nr.121069", „RE 120943 v. …"): sechsstellige Nummer
        // einer Rechnung desselben Kontos → Zahlung geht zuerst dorthin
        foreach ($groups as &$entries) {
            $byNumber = [];
            foreach ($entries as $e) {
                $num = $info[$e['id']]['number'];
                if ($e['amount'] < 0 && $e['invoice'] !== null && $num !== null) {
                    $byNumber[(string) $num] = $e['invoice'];
                }
            }
            foreach ($entries as &$e) {
                if ($e['amount'] > 0 && $e['target'] === null && preg_match_all('/(?<!\d)(\d{6})(?!\d)/', (string) $info[$e['id']]['text'], $m)) {
                    foreach ($m[1] as $n) {
                        if (isset($byNumber[$n])) {
                            $e['target'] = $byNumber[$n];
                            break;
                        }
                    }
                }
            }
            unset($e);
        }
        unset($entries);
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        // ohne gespeichertes Fälligkeitsdatum (Altbelege): Belegdatum + Zahlungsziel aus den Einstellungen
        $terms = $this->em->find(ClientBilling::class, $cid)?->getPaymentTermsDays() ?? 14;
        $out = [];
        foreach ($groups as $key => $entries) {
            foreach (self::allocate($entries) as $d) {
                $r = $info[$d['id']];
                $status = $d['rest'] < 0.005 ? 'bezahlt' : ($d['paid'] >= 0.005 ? 'teilweise' : 'offen');
                $r['due_date'] ??= (new \DateTimeImmutable($r['entry_date']))->modify("+{$terms} days")->format('Y-m-d');
                if ($status !== 'bezahlt' && $r['due_date'] < $today) {
                    $status = 'ueberfaellig';
                }
                $out[$key][] = $d + ['status' => $status, 'kind' => $r['kind'], 'docType' => $r['doc_type'], 'invNumber' => $r['number'],
                    'reference' => $r['reference'], 'text' => $r['text'], 'due' => $r['due_date'], 'probe' => $r['mode'] === 'probe'];
            }
        }

        return $out;
    }

    /** Bezeichnungen der Status für die Anzeige. */
    public const STATUS = ['bezahlt' => 'bezahlt', 'teilweise' => 'teilweise bezahlt', 'offen' => 'offen', 'ueberfaellig' => 'überfällig'];
}
