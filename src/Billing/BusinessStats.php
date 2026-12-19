<?php

namespace App\Billing;

use App\Entity\Billing\Invoice;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Geschäftszahlen für die Startseite der System-Admins (nur lesend): Umsatz, Flugstunden, Schulung/Charter, Flugzeuge,
 * Kunden aus den abgeschlossenen Rechnungen (Altsystem und FlyRes), Forderungen und Guthaben aus dem Kundenkonto.
 * Gezählt werden nur abgeschlossene Monate (Monatsabrechnung fertig), zugeordnet nach Leistungsmonat (Flugtag, sonst
 * Rechnungsdatum). Storno und Gutschrift werden abgezogen. Angebote, Aufträge und Lieferscheine zählen nicht.
 * Zwischengespeichert: Rechnungszahlen 1 Stunde, Forderungen/Guthaben 10 Minuten.
 */
final class BusinessStats
{
    /** Belegarten, die Umsatz sind (+) bzw. ihn mindern (−). */
    private const PLUS  = ['R', 'B'];
    private const MINUS = ['G', 'T'];
    /** Monatsnamen (kurz) für Diagramm und Beschriftungen. */
    public const MONTHS = [1 => 'Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];

    /** Bekommt Datenbank, Monatsübersicht (welcher Monat fertig ist), offene Posten und Zwischenspeicher. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MonthOverview $months,
        private readonly OpenItems $openItems,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire(service: 'cache.business')]
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * Letzter abgeschlossener Monat (erster Tag): der jüngste Monat vor dem laufenden, dessen Monatsabrechnung fertig
     * ist (Altsystem-Monate gelten als fertig). Höchstens 24 Monate zurück; null, wenn es keinen gibt.
     */
    public function lastClosedMonth(int $cid, \DateTimeImmutable $today): ?\DateTimeImmutable
    {
        $key = sprintf('business_closed_%d_%s', $cid, $today->format('Y-m-d-H'));

        $ym = $this->cache->get($key, function (ItemInterface $item) use ($cid, $today): ?string {
            $item->expiresAfter(600);
            $m = $today->modify('first day of this month')->setTime(0, 0)->modify('-1 month');
            for ($i = 0; $i < 24; $i++, $m = $m->modify('-1 month')) {
                if ($this->months->stepsFor($cid, $m)['current'] === 0) {
                    return $m->format('Y-m-d');
                }
            }

            return null;
        });

        return $ym !== null ? new \DateTimeImmutable($ym) : null;
    }

    /**
     * Alle Zahlen für einen Zeitraum: $year = null → die letzten 12 abgeschlossenen Monate gegen die 12 davor,
     * sonst das Kalenderjahr gegen das Vorjahr. Liefert null, wenn es noch keinen abgeschlossenen Monat gibt.
     * @return array<string, mixed>|null
     */
    public function overview(int $cid, ?int $year, \DateTimeImmutable $today): ?array
    {
        $last = $this->lastClosedMonth($cid, $today);
        if ($last === null) {
            return null;
        }
        $years = $this->fullYears($cid, $last);
        if ($year !== null && !in_array($year, $years, true)) {
            $year = null;
        }
        $to   = $year !== null ? new \DateTimeImmutable($year . '-12-01') : $last;
        $from = $to->modify('-11 months');
        $key  = sprintf('business_stats_%d_%s_%s', $cid, $last->format('Ym'), $year ?? '12m');

        $data = $this->cache->get($key, function (ItemInterface $item) use ($cid, $from, $to, $last): array {
            $item->expiresAfter(3600);

            return $this->compute($cid, $from, $to, $last);
        });

        $money = $this->cache->get(sprintf('business_money_%d_%s', $cid, $today->format('Y-m-d')), function (ItemInterface $item) use ($cid, $today): array {
            $item->expiresAfter(600);

            return $this->money($cid, $today);
        });

        return $data + ['money' => $money, 'year' => $year, 'years' => $years];
    }

    /** Kalenderjahre mit Daten, die ganz abgeschlossen sind (für die Auswahl „Kalenderjahr“), neueste zuerst. @return list<int> */
    private function fullYears(int $cid, \DateTimeImmutable $last): array
    {
        $first = $this->em->getConnection()->fetchOne(
            "SELECT MIN(YEAR(i.invoice_date)) FROM fres_invoice i WHERE i.clientid = ? AND i.status = ? AND i.doc_type IN ('R', 'B')",
            [$cid, Invoice::STATUS_CLOSED]);
        if (!$first) {
            return [];
        }
        $lastFull = (int) $last->format('n') === 12 ? (int) $last->format('Y') : (int) $last->format('Y') - 1;

        return $lastFull >= (int) $first ? range($lastFull, (int) $first) : [];
    }

    /**
     * Rechnet alles aus den Rechnungszeilen bis einschließlich Monat $last: Kennzahlen und Vergleich für [$from, $to],
     * Monatsverlauf, Bereiche, Flugzeuge, Schulung/Charter, Kunden und die Jahrestabellen.
     * @return array<string, mixed>
     */
    private function compute(int $cid, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $last): array
    {
        $rows = $this->monthly($cid, $last);
        $prevFrom = $from->modify('-12 months');
        $prevTo   = $to->modify('-12 months');
        $cur  = self::sum($rows, $from, $to);
        $prev = self::sum($rows, $prevFrom, $prevTo);

        // Monatsverlauf: 12 Monate des Zeitraums und dieselben Monate ein Jahr früher
        $series = [];
        for ($m = $from; $m <= $to; $m = $m->modify('+1 month')) {
            $a = self::sum($rows, $m, $m);
            $b = self::sum($rows, $m->modify('-12 months'), $m->modify('-12 months'));
            $series[] = ['label' => self::MONTHS[(int) $m->format('n')], 'year' => (int) $m->format('Y'),
                'revenue' => $a['revenue'], 'hours' => $a['hours'], 'revenuePrev' => $b['revenue'], 'hoursPrev' => $b['hours']];
        }

        // Flugzeuge im Zeitraum und davor
        $planes = [];
        foreach (['cur' => [$from, $to], 'prev' => [$prevFrom, $prevTo]] as $p => [$f, $t]) {
            foreach ($rows as $r) {
                if ($r['ym'] >= $f->format('Y-m') && $r['ym'] <= $t->format('Y-m') && $r['kind'] === 'F1' && $r['aircraft'] !== '') {
                    $planes[$r['aircraft']][$p . 'Hours'] = ($planes[$r['aircraft']][$p . 'Hours'] ?? 0) + $r['minutes'] / 60;
                    $planes[$r['aircraft']][$p . 'Net']   = ($planes[$r['aircraft']][$p . 'Net'] ?? 0) + $r['net'];
                }
            }
        }
        $planes = array_filter($planes, static fn ($p) => ($p['curHours'] ?? 0) > 0.5);
        uasort($planes, static fn ($a, $b) => ($b['curNet'] ?? 0) <=> ($a['curNet'] ?? 0));

        // Jahre: Umsatz, Flugzeuge, Stunden, Schulung/Charter (das laufende Jahr bis $last)
        $yearsOut = [];
        // ab dem ersten Rechnungsjahr (einzelne Altzeilen mit älterem Leistungsdatum bilden kein eigenes Jahr)
        $firstYear = (int) ($this->em->getConnection()->fetchOne(
            "SELECT MIN(YEAR(invoice_date)) FROM fres_invoice WHERE clientid = ? AND status = ? AND doc_type IN ('R', 'B')",
            [$cid, Invoice::STATUS_CLOSED]) ?: $last->format('Y'));
        for ($y = (int) $last->format('Y'); $y >= $firstYear; $y--) {
            $s = self::sum($rows, new \DateTimeImmutable($y . '-01-01'), min($last, new \DateTimeImmutable($y . '-12-01')));
            if ($s['revenue'] == 0.0 && $s['hours'] == 0.0) {
                continue;
            }
            $yearsOut[$y] = $s + ['partial' => $y === (int) $last->format('Y') && (int) $last->format('n') < 12, 'upTo' => self::MONTHS[(int) $last->format('n')]];
        }
        $customersByYear = $this->customersByYear($cid, $last);
        foreach ($yearsOut as $y => &$s) {
            $s['customers'] = $customersByYear[$y] ?? 0;
            $p = $yearsOut[$y - 1] ?? null;
            $s['change'] = !$s['partial'] && $p && $p['revenue'] > 0 ? ($s['revenue'] - $p['revenue']) / $p['revenue'] * 100 : null;
        }
        unset($s);

        // Gleitende 12-Monats-Zeiträume, die am letzten abgeschlossenen Monat enden (je ein Jahr zurück), mit Vergleich
        $rolling = [];
        $customersByWindow = $this->customersByWindow($cid, $last);
        for ($k = 0, $end = $last; $end->format('Y') >= $firstYear; $k++, $end = $end->modify('-12 months')) {
            $start = $end->modify('-11 months');
            $s = self::sum($rows, $start, $end);
            if ($s['revenue'] == 0.0 && $s['hours'] == 0.0) {
                break;
            }
            $rolling[$k] = $s + ['label' => self::MONTHS[(int) $start->format('n')] . ' ' . $start->format('Y') . ' – '
                . self::MONTHS[(int) $end->format('n')] . ' ' . $end->format('Y'), 'partial' => false,
                'complete' => $start->format('Y') >= $firstYear, 'customers' => $customersByWindow[$k] ?? 0];
        }
        foreach ($rolling as $k => &$s) {
            $p = $rolling[$k + 1] ?? null;
            $s['change'] = $p && $p['complete'] && $p['revenue'] > 0 ? ($s['revenue'] - $p['revenue']) / $p['revenue'] * 100 : null;
        }
        unset($s);

        $cur  += $this->customers($cid, $from, $to);
        $prev += $this->customers($cid, $prevFrom, $prevTo);
        // Kunden, die davor eine Rechnung hatten, im Zeitraum aber keine mehr
        $cur['lostCustomers'] = count(array_diff($prev['customerIds'], $cur['customerIds']));
        unset($cur['customerIds'], $prev['customerIds']);

        return [
            'from' => $from, 'to' => $to, 'prevFrom' => $prevFrom, 'prevTo' => $prevTo, 'last' => $last,
            'cur' => $cur, 'prev' => $prev,
            'series' => $series, 'planes' => $planes, 'yearRows' => $yearsOut, 'rollingRows' => $rolling,
            'discountCustomers' => (int) $this->em->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM fres_account_billing WHERE clientid = ? AND discount_pct > 0', [$cid]),
        ];
    }

    /**
     * Summen je Leistungsmonat, Positionsart, Flugzeug und Preisart der Flugart (school/charter/none/''), Storno und
     * Gutschrift negativ. Nur abgeschlossene, echte Belege bis Monat $last.
     * @return list<array{ym: string, kind: string, aircraft: string, rk: string, net: float, minutes: float}>
     */
    private function monthly(int $cid, \DateTimeImmutable $last): array
    {
        $sign = "CASE WHEN i.doc_type IN ('" . implode("','", self::MINUS) . "') THEN -1 ELSE 1 END";
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT DATE_FORMAT(COALESCE(l.service_date, i.invoice_date), '%Y-%m') AS ym, COALESCE(l.kind, '') AS kind,
                    COALESCE(l.aircraft, '') AS aircraft, COALESCE(t.rate_kind, '') AS rk,
                    SUM($sign * l.net) AS net, SUM(CASE WHEN l.kind = 'F1' THEN $sign * l.quantity ELSE 0 END) AS minutes
               FROM fres_invoice_line l
               JOIN fres_invoice i ON i.id = l.invoice_id
               LEFT JOIN fres_flight f ON f.id = l.flight_id
               LEFT JOIN fres_flight_type t ON t.id = f.flight_type_id
              WHERE i.clientid = ? AND i.status = ? AND i.mode = 'echt' AND i.doc_type IN ('" . implode("','", array_merge(self::PLUS, self::MINUS)) . "')
                AND COALESCE(l.service_date, i.invoice_date) >= '2000-01-01' AND COALESCE(l.service_date, i.invoice_date) < ?
              GROUP BY ym, kind, aircraft, rk",
            [$cid, Invoice::STATUS_CLOSED, $last->modify('+1 month')->format('Y-m-d')]);

        return array_map(static fn (array $r) => ['ym' => $r['ym'], 'kind' => $r['kind'], 'aircraft' => $r['aircraft'], 'rk' => $r['rk'],
            'net' => (float) $r['net'], 'minutes' => (float) $r['minutes']], $rows);
    }

    /**
     * Fasst die Monatszeilen von $from bis $to (je erster Tag) zusammen: Umsatz, Bereiche, Flugzeugumsatz, Stunden,
     * Schulung und Charter (Stunden, Umsatz inkl. Lehreranteil, Flüge).
     * @return array<string, float>
     */
    public static function sum(array $rows, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $a = $from->format('Y-m');
        $b = $to->format('Y-m');
        $s = ['revenue' => 0.0, 'flights' => 0.0, 'planeNet' => 0.0, 'hours' => 0.0, 'shop' => 0.0, 'articles' => 0.0, 'fees' => 0.0, 'other' => 0.0,
            'schoolHours' => 0.0, 'schoolNet' => 0.0, 'charterHours' => 0.0, 'charterNet' => 0.0];
        foreach ($rows as $r) {
            if ($r['ym'] < $a || $r['ym'] > $b) {
                continue;
            }
            $s['revenue'] += $r['net'];
            switch ($r['kind']) {
                case 'F1':
                case 'FT':
                    $s['flights'] += $r['net'];
                    if ($r['kind'] === 'F1') {
                        $s['planeNet'] += $r['net'];
                        $s['hours']    += $r['minutes'] / 60;
                    }
                    if ($r['rk'] === 'school' || $r['rk'] === 'charter') {
                        $s[$r['rk'] . 'Net']   += $r['net'];
                        $s[$r['rk'] . 'Hours'] += $r['minutes'] / 60;
                    }
                    break;
                case 'MA':
                    $s['shop'] += $r['net'];
                    break;
                case 'AT':
                case 'ET':
                    $s['articles'] += $r['net'];
                    break;
                case 'LD':
                    $s['fees'] += $r['net'];
                    break;
                default:
                    $s['other'] += $r['net'];
            }
        }

        return $s;
    }

    /**
     * Kunden im Zeitraum: mit Rechnung, davon neu (erste Rechnung überhaupt im Zeitraum), Ø Umsatz und Schulungs-/
     * Charter-Piloten sowie Schulungs- und Charterflüge.
     * @return array<string, int|float>
     */
    private function customers(int $cid, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $conn = $this->em->getConnection();
        $range = [$from->format('Y-m-d'), $to->modify('+1 month')->format('Y-m-d')];
        $plus  = "('" . implode("','", self::PLUS) . "')";
        $ids = array_map('intval', $conn->fetchFirstColumn(
            "SELECT DISTINCT i.account_id FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id
              WHERE i.clientid = ? AND i.status = ? AND i.mode = 'echt' AND i.doc_type IN $plus AND i.account_id IS NOT NULL
                AND COALESCE(l.service_date, i.invoice_date) >= ? AND COALESCE(l.service_date, i.invoice_date) < ?",
            [$cid, Invoice::STATUS_CLOSED, ...$range]));
        $new = 0;
        if ($ids) {
            $new = (int) $conn->fetchOne(
                "SELECT COUNT(*) FROM (SELECT i.account_id, MIN(i.invoice_date) AS first FROM fres_invoice i
                   WHERE i.clientid = ? AND i.status = ? AND i.doc_type IN $plus AND i.account_id IN (?) GROUP BY i.account_id) x
                  WHERE x.first >= ?",
                [$cid, Invoice::STATUS_CLOSED, $ids, $range[0]],
                [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::INTEGER, \Doctrine\DBAL\ParameterType::STRING]);
        }
        $fl = $conn->fetchAllKeyValue(
            "SELECT t.rate_kind, CONCAT(COUNT(DISTINCT f.id), '|', COUNT(DISTINCT f.pilot_account_id)) FROM fres_invoice_line l
               JOIN fres_invoice i ON i.id = l.invoice_id JOIN fres_flight f ON f.id = l.flight_id JOIN fres_flight_type t ON t.id = f.flight_type_id
              WHERE i.clientid = ? AND i.status = ? AND i.mode = 'echt' AND i.doc_type IN $plus AND l.kind = 'F1'
                AND l.service_date >= ? AND l.service_date < ? GROUP BY t.rate_kind",
            [$cid, Invoice::STATUS_CLOSED, ...$range]);
        $split = static fn (string $k) => array_map('intval', explode('|', $fl[$k] ?? '0|0'));

        return ['customers' => count($ids), 'customerIds' => $ids, 'newCustomers' => $new,
            'schoolFlights' => $split('school')[0], 'schoolPilots' => $split('school')[1],
            'charterFlights' => $split('charter')[0], 'charterPilots' => $split('charter')[1]];
    }

    /** Kunden mit Rechnung je Kalenderjahr (Leistungsdatum) bis Monat $last. @return array<int, int> */
    private function customersByYear(int $cid, \DateTimeImmutable $last): array
    {
        return array_map('intval', $this->em->getConnection()->fetchAllKeyValue(
            "SELECT YEAR(COALESCE(l.service_date, i.invoice_date)) AS y, COUNT(DISTINCT i.account_id) FROM fres_invoice_line l
               JOIN fres_invoice i ON i.id = l.invoice_id
              WHERE i.clientid = ? AND i.status = ? AND i.mode = 'echt' AND i.doc_type IN ('" . implode("','", self::PLUS) . "')
                AND COALESCE(l.service_date, i.invoice_date) >= '2000-01-01' AND COALESCE(l.service_date, i.invoice_date) < ?
              GROUP BY y",
            [$cid, Invoice::STATUS_CLOSED, $last->modify('+1 month')->format('Y-m-d')]));
    }

    /**
     * Kunden mit Rechnung je gleitendem 12-Monats-Zeitraum (0 = die 12 Monate bis $last, 1 = die 12 davor, …).
     * @return array<int, int>
     */
    private function customersByWindow(int $cid, \DateTimeImmutable $last): array
    {
        return array_map('intval', $this->em->getConnection()->fetchAllKeyValue(
            "SELECT FLOOR(PERIOD_DIFF(?, EXTRACT(YEAR_MONTH FROM COALESCE(l.service_date, i.invoice_date))) / 12) AS w, COUNT(DISTINCT i.account_id)
               FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id
              WHERE i.clientid = ? AND i.status = ? AND i.mode = 'echt' AND i.doc_type IN ('" . implode("','", self::PLUS) . "')
                AND COALESCE(l.service_date, i.invoice_date) >= '2000-01-01' AND COALESCE(l.service_date, i.invoice_date) < ?
              GROUP BY w",
            [(int) $last->format('Ym'), $cid, Invoice::STATUS_CLOSED, $last->modify('+1 month')->format('Y-m-d')]));
    }

    /**
     * Geld heute (10 Minuten zwischengespeichert): offene Forderungen nach Fälligkeit (aus den offenen Posten) und Guthaben
     * der Kunden (Konten im Plus).
     * @return array<string, mixed>
     */
    private function money(int $cid, \DateTimeImmutable $today): array
    {
        $buckets = ['nicht fällig' => [0.0, []], 'bis 30 Tage überfällig' => [0.0, []], '31–90 Tage überfällig' => [0.0, []], 'über 90 Tage überfällig' => [0.0, []]];
        $open = 0.0;
        $openKeys = [];
        foreach ($this->openItems->all($cid) as $i) {
            if (!empty($i['probe'])) {
                continue;
            }
            $days = (int) (new \DateTimeImmutable($i['due']))->diff($today)->format('%r%a');
            $b = $days <= 0 ? 'nicht fällig' : ($days <= 30 ? 'bis 30 Tage überfällig' : ($days <= 90 ? '31–90 Tage überfällig' : 'über 90 Tage überfällig'));
            $buckets[$b][0] += $i['rest'];
            $buckets[$b][1][$i['key']] = true;
            $open += $i['rest'];
            $openKeys[$i['key']] = true;
        }
        $credit = $this->em->getConnection()->fetchAssociative(
            "SELECT COALESCE(SUM(b), 0) AS sum, COUNT(*) AS n FROM (SELECT SUM(amount) AS b FROM fres_ledger_entry
               WHERE clientid = ? AND mode = 'echt' AND cancelled_at IS NULL GROUP BY COALESCE(CONCAT('a', account_id), CONCAT('k', customer_number)) HAVING b > 0.005) x", [$cid]);

        return ['open' => round($open, 2), 'openCustomers' => count($openKeys),
            'buckets' => array_map(static fn ($b) => ['sum' => round($b[0], 2), 'customers' => count($b[1])], $buckets),
            'credit' => round((float) $credit['sum'], 2), 'creditCustomers' => (int) $credit['n']];
    }
}
