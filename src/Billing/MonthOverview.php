<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Flight;
use App\Entity\Billing\MonthCheck;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Monatsablauf in vier Schritten (Abrechnung immer für ganze Monate):
 *  1. Flüge erfassen – Stand je Flugzeug und Shop (bestätigt);
 *  2. Landegebühren – Stand je Flugplatz, Abgleich mit der Rechnung des Platzes Zeile für Zeile;
 *  3. Rechnungen – Entwürfe des Monats mit markierten Problemen;
 *  4. Versand.
 * Rechnet nur den Stand aus; Speichern übernehmen FlightLog, ShopItems, InvoiceDrafts usw.
 */
final class MonthOverview
{
    public const STATE_OPEN    = 'offen';
    public const STATE_WORK    = 'in Arbeit';
    public const STATE_DONE    = 'geprüft';
    public const STATE_CHANGED = 'geändert';

    /** Bekommt Datenbank, Flugbuch, Stammdaten, Kostenrechnung, Entwürfe und Versand. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FlightLog $log,
        private readonly MasterData $data,
        private readonly FlightCost $cost,
        private readonly InvoiceDrafts $drafts,
        private readonly InvoiceSender $sender,
    ) {
    }

    /** Vorgeschlagener Monat: der Vormonat (abgerechnet wird ab Mitte des Folgemonats). */
    public static function defaultMonth(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('first day of last month 00:00');
    }

    /** Monat aus „JJJJ-MM", sonst der vorgeschlagene. */
    public static function parseMonth(?string $in): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('!Y-m', (string) $in) ?: self::defaultMonth();
    }

    /** Letzter Tag des Monats (Stichtag des Abrechnungslaufs). */
    public static function lastDay(\DateTimeImmutable $month): \DateTimeImmutable
    {
        return $month->modify('last day of this month')->setTime(0, 0);
    }

    /**
     * Stand je Flugzeug: Reservierungen, erfasste/geprüfte Flüge, offene Landegebühren, Klärungsfälle.
     * Flugzeuge ohne Reservierung und ohne Flug im Monat fehlen.
     * @return list<array{plane: object, bookings: int, open: int, flights: int, captured: int, checked: int, pendingFee: int, hold: int, state: string, by: ?string}>
     */
    public function aircraft(int $cid, \DateTimeImmutable $month): array
    {
        [$from, $to] = FlightLog::monthRange($month);
        $open     = $this->log->openBookingsByAircraft($cid, $month);
        $bookings = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            "SELECT aircraftID AS a, COUNT(*) AS n FROM FRes_booking WHERE clientid = ? AND status = '0' AND itemstart >= ? AND itemstart < ? AND itemstart <= ? GROUP BY aircraftID",
            [$cid, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), (new \DateTimeImmutable())->format('Y-m-d H:i:s')]) as $r) {
            $bookings[(int) $r['a']] = (int) $r['n'];
        }
        $out = [];
        foreach ($this->data->aircraft($cid) as $a) {
            $aid = (int) $a->getId();
            $row = ['plane' => $a, 'bookings' => $bookings[$aid] ?? 0, 'open' => $open[$aid] ?? 0, 'flights' => 0, 'captured' => 0,
                'checked' => 0, 'pendingFee' => 0, 'hold' => 0, 'state' => self::STATE_OPEN, 'by' => null];
            $last = null;
            foreach ($this->log->monthFlights($cid, $aid, $month) as $f) {
                $row['flights']++;
                $pending = $f->getLandingFeeState() === Flight::FEE_PENDING;
                $row['pendingFee'] += $pending ? 1 : 0;
                match ($f->getStatus()) {
                    Flight::STATUS_CAPTURED => $pending ? null : $row['captured']++,
                    Flight::STATUS_BLOCKED  => $row['hold']++,
                    default                 => $row['checked']++,
                };
                $at = $f->getUpdatedAt() ?? $f->getCreatedAt();
                if ($last === null || $at > $last) {
                    $last      = $at;
                    $row['by'] = $f->getUpdatedBy() ?? $f->getCreatedBy();
                }
            }
            if (!$row['flights'] && !$row['bookings']) {
                continue;
            }
            $row['state'] = match (true) {
                $row['open'] === 0 && $row['captured'] === 0 => self::STATE_DONE,
                $row['flights'] === 0                         => self::STATE_OPEN,
                default                                       => self::STATE_WORK,
            };
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Stand des Shops im Monat: Verkäufe mit Datum im Monat (auch schon abgerechnete) und die Bestätigung.
     * @return array{count: int, gross: float, open: int, state: string, check: ?MonthCheck}
     */
    public function shop(int $cid, \DateTimeImmutable $month): array
    {
        [$from, $to] = FlightLog::monthRange($month);
        $r = $this->em->getConnection()->fetchAssociative(
            'SELECT COUNT(*) AS n, COALESCE(SUM(ROUND(net * (1 + vat_rate / 100), 2)), 0) AS gross, SUM(invoice_id IS NULL) AS open
               FROM fres_account_item WHERE clientid = ? AND is_deleted = 0 AND item_date >= ? AND item_date < ?',
            [$cid, $from->format('Y-m-d'), $to->format('Y-m-d')]);
        $check = $this->check($cid, $month, MonthCheck::AREA_SHOP);
        $count = (int) $r['n'];
        $gross = round((float) $r['gross'], 2);

        return ['count' => $count, 'gross' => $gross, 'open' => (int) $r['open'], 'check' => $check,
            'state' => self::checkState($check, $count, $gross)];
    }

    /**
     * Landungen des Monats je Platz (alle Flugzeuge): Anzahl, Betrag laut FlyRes (brutto), fehlende Beträge, Bestätigung.
     * Nur Plätze, die eine Rechnung schicken (Stammdaten → Landegebühren). Ohne eingetragene Plätze: alle, und der
     * Heimatplatz rechnet nach eigener Gebührenordnung ab (kein Abgleich).
     * @return list<array{icao: string, name: string, home: bool, landings: int, flights: int, gross: float, pending: int, state: string, check: ?MonthCheck}>
     */
    public function airfields(int $cid, \DateTimeImmutable $month): array
    {
        $list  = $this->data->invoicingAirfields($cid);
        $home  = $list === null ? $this->log->homeIcao($cid) : '';   // mit Platzliste schickt auch der Heimatplatz eine Rechnung
        $names = $this->airfieldNames();
        foreach ($this->data->billingAirfields($cid) as $icao => $a) {
            $names[$icao] = $a->getName() ?? $names[$icao] ?? '';
        }
        $flat  = $this->flatAirfields($cid, $month);
        $out   = [];
        foreach ($this->landings($cid, $month) as $l) {
            $icao = $l['flight']->getArrIcao();
            if ($list !== null && !in_array($icao, $list, true)) {
                continue;   // Pilot zahlt vor Ort – für die Abrechnung ohne Bedeutung
            }
            $out[$icao] ??= ['icao' => $icao, 'name' => $names[$icao] ?? '', 'home' => $icao === $home, 'flat' => isset($flat[$icao]), 'landings' => 0, 'flights' => 0,
                'gross' => 0.0, 'pending' => 0, 'state' => self::STATE_OPEN, 'check' => null, 'diff' => null];
            $out[$icao]['landings'] += $l['flight']->getLandings();
            $out[$icao]['flights']++;
            $out[$icao]['gross'] += $l['gross'] ?? 0.0;
            $out[$icao]['pending'] += $l['pending'] ? 1 : 0;
        }
        foreach ($out as $icao => &$a) {
            $a['gross'] = round($a['gross'], 2);
            if ($a['home'] || $a['flat']) {   // keine Rechnung des Platzes: erledigt, sobald jede Landung eine Gebühr hat
                $a['state'] = $a['pending'] ? self::STATE_WORK : self::STATE_DONE;
                continue;
            }
            $a['check'] = $this->check($cid, $month, MonthCheck::AREA_AIRFIELD, $icao);
            $a['state'] = $a['pending'] ? self::STATE_WORK : self::checkState($a['check'], $a['landings'], $a['gross']);
            $doc        = $a['check']?->getDocAmount();
            $a['diff']  = $doc !== null && abs((float) $doc - $a['gross']) > self::roundingTolerance($a['flights']) ? round((float) $doc - $a['gross'], 2) : null;
        }
        unset($a);
        uasort($out, static fn ($x, $y) => [!$x['home'], $x['icao']] <=> [!$y['home'], $y['icao']]);

        return array_values($out);
    }

    /**
     * Plätze mit eingekaufter Landepauschale im Monat (Pauschal-Regel, nicht ersetzt, gilt an mindestens einem Tag):
     * dort schickt der Platz keine Rechnung je Landung, die Gebühr wird trotzdem den Kunden berechnet.
     * @return array<string, true>
     */
    public function flatAirfields(int $cid, \DateTimeImmutable $month): array
    {
        [$from, $to] = FlightLog::monthRange($month);
        $out = [];
        foreach ($this->data->landingFeeRules($cid) as $r) {
            if ($r->isFlat() && !$r->isSuperseded() && $r->getValidFrom() < $to && ($r->getValidTo() === null || $r->getValidTo() >= $from)) {
                $out[$r->getAirportIcao()] = true;
            }
        }

        return $out;
    }

    /**
     * Landungen des Monats (optional an einem Platz), nach Landezeit: Flug, Betrag brutto laut FlyRes (null = fehlt),
     * MwSt-Satz, ob fehlend, ob noch änderbar (nicht abgerechnet) und ob die Flugart keine Landegebühr kennt.
     * @return list<array{flight: Flight, gross: ?float, vat: float, pending: bool, editable: bool, free: bool, freeWhy: ?string}>
     */
    public function landings(int $cid, \DateTimeImmutable $month, ?string $icao = null): array
    {
        [$from, $to] = FlightLog::monthRange($month);
        $qb = $this->em->createQueryBuilder()->select('f')->from(Flight::class, 'f')
            ->where('f.clientid = :c AND f.isDeleted = false AND f.landings > 0 AND f.flightDate >= :from AND f.flightDate < :to')
            ->setParameter('c', $cid)->setParameter('from', $from->format('Y-m-d'))->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('f.landingUtc');
        if ($icao !== null) {
            $qb->andWhere('f.arrIcao = :i')->setParameter('i', strtoupper($icao));
        }
        $flights = $qb->getQuery()->getResult();
        if (!$flights) {
            return [];
        }
        $types = $this->log->typesById($cid);
        $costs = $this->cost->forFlights($cid, $flights, FlightLog::typeKinds($types));
        $vats  = $this->ruleVats($cid);
        $def   = (float) ($this->em->find(ClientBilling::class, $cid)?->getDefaultVatRate() ?? 19);
        $out   = [];
        foreach ($flights as $f) {
            $state = $f->getLandingFeeState();
            $out[] = ['flight' => $f, 'gross' => $state === Flight::FEE_NONE || $state === Flight::FEE_PENDING ? null : ($costs[$f->getId()]['fee']['gross'] ?? null),
                'vat' => $vats[$f->getLandingFeeRuleId() ?? 0] ?? $def, 'pending' => $state === Flight::FEE_PENDING,
                'editable' => $f->getInvoiceId() === null && $state !== Flight::FEE_NONE, 'free' => $state === Flight::FEE_NONE,
                'freeWhy' => $state === Flight::FEE_NONE ? self::freeReason($f, $types[$f->getFlightTypeId()] ?? null) : null];
        }

        return $out;
    }

    /**
     * Rechnungen des Monats: Entwürfe und abgeschlossene Belege der Läufe mit Stichtag Monatsende, je mit Problemen
     * (Anschrift fehlt, Mail-Adresse fehlt) und Versandweg.
     * @return list<array<string, mixed>>
     */
    public function invoices(int $cid, \DateTimeImmutable $month): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT i.id, i.status, i.number, i.account_id, i.name1, i.name2, i.zip, i.city, i.gross_total, i.mode, i.checked_at, i.sent_at,
                    (SELECT COUNT(*) FROM fres_flight f WHERE f.invoice_id = i.id) AS flights,
                    (SELECT COUNT(*) FROM fres_account_item s WHERE s.invoice_id = i.id) AS items
               FROM fres_invoice i JOIN fres_billing_run r ON r.id = i.run_id
              WHERE i.clientid = ? AND r.cutoff_date = ? AND i.status IN ('entwurf', 'abgeschlossen') AND i.doc_type <> 'L'
              ORDER BY i.name1, i.id",
            [$cid, self::lastDay($month)->format('Y-m-d')]);
        foreach ($rows as &$r) {
            $r['send']     = $this->sender->recipient($r);
            $r['problems'] = [];
            if ($r['status'] === 'entwurf' && $r['account_id']) {
                $addr = $this->address((int) $r['account_id']);
                if (!$addr) {
                    $r['problems'][] = 'Anschrift fehlt';
                }
            }
            if ($r['send']['channel'] === 'post' && $r['account_id'] && !in_array($r['send']['reason'], ['Kunde bekommt die Rechnung auf Papier'], true)) {
                $r['problems'][] = 'Mail-Adresse fehlt';
                $r['mailReason'] = $r['send']['reason'];
            }
        }
        unset($r);

        return $rows;
    }

    /**
     * Rechnungen aus dem Altsystem, die Leistungen dieses Monats enthalten (über das Leistungsdatum ihrer Positionen –
     * jede Altrechnung gehört zu genau einem Monat). Nur zum Ansehen; Nummer, Datum, Kunde, Flüge, Shop, Brutto.
     * @return list<array<string, mixed>>
     */
    public function legacyInvoices(int $cid, \DateTimeImmutable $month): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            "SELECT i.id, i.number, i.doc_type, i.invoice_date, i.name1, i.name2, i.gross_total,
                    (SELECT COUNT(DISTINCT l.flight_id) FROM fres_invoice_line l WHERE l.invoice_id = i.id AND l.flight_id IS NOT NULL) AS flights,
                    (SELECT COUNT(*) FROM fres_invoice_line l WHERE l.invoice_id = i.id AND l.flight_id IS NULL AND l.legacy_flight_no IS NULL AND l.gross <> 0) AS items
               FROM fres_invoice i
              WHERE i.clientid = ? AND i.source = 'altsystem' AND i.doc_type <> 'L'
                AND i.invoice_date BETWEEN ? AND ?   -- nur Belege ab Monatsbeginn bis 12 Monate danach prüfen (Index, schnell)
                AND EXISTS (SELECT 1 FROM fres_invoice_line l WHERE l.invoice_id = i.id AND l.service_date BETWEEN ? AND ?)
              ORDER BY i.name1, i.number",
            [$cid, $month->format('Y-m-d'), $month->modify('+12 months')->format('Y-m-d'), $month->format('Y-m-d'), self::lastDay($month)->format('Y-m-d')]);
    }

    /** Abrechenbare Kunden bis Monatsende (geprüfte, offene Flüge und Shop-Verkäufe) – für „Rechnungen erstellen". */
    public function candidates(int $cid, \DateTimeImmutable $month): array
    {
        return $this->drafts->candidates($cid, self::lastDay($month));
    }

    /** Grund, warum ein Flug keine Landegebühr hat – für die Anzeige im Platz-Abgleich. */
    public static function freeReason(Flight $f, ?object $type): string
    {
        if ($f->getCreatedBy() === 'altsystem-import') {
            return 'keine – so aus dem Altsystem übernommen';
        }
        if ($type !== null && method_exists($type, 'isNoLandingFee') && $type->isNoLandingFee()) {
            return 'keine – Flugart ohne Landegebühr';
        }

        return 'keine';
    }

    /**
     * Schritte des Monats nach aktuellem Stand (für die Reiter).
     * @return array{current: int, done: list<int>}
     */
    public function stepsFor(int $cid, \DateTimeImmutable $month): array
    {
        return self::steps($this->aircraft($cid, $month), $this->shop($cid, $month), $this->airfields($cid, $month), $this->invoices($cid, $month),
            (bool) $this->legacyInvoices($cid, $month));
    }

    /**
     * Fasst die vier Schritte zusammen: welcher ist dran, was ist erledigt.
     * @return array{current: int, done: list<int>}
     */
    public static function steps(array $aircraft, array $shop, array $airfields, array $invoices, bool $legacy = false): array
    {
        if ($legacy && !$invoices) {   // im Altsystem abgerechnet und versendet
            return ['current' => 0, 'done' => [1, 2, 3, 4]];
        }
        $done = [];
        $s1 = !array_filter($aircraft, static fn ($a) => $a['state'] !== self::STATE_DONE) && ($shop['count'] === 0 || $shop['state'] === self::STATE_DONE);
        if ($s1) {
            $done[] = 1;
        }
        $s2 = $s1 && !array_filter($airfields, static fn ($a) => $a['state'] !== self::STATE_DONE);
        if ($s2) {
            $done[] = 2;
        }
        $s3 = $s2 && $invoices && !array_filter($invoices, static fn ($i) => $i['status'] === 'entwurf');
        if ($s3) {
            $done[] = 3;
        }
        $s4 = $s3 && !array_filter($invoices, static fn ($i) => $i['status'] === 'abgeschlossen' && $i['sent_at'] === null);
        if ($s4) {
            $done[] = 4;
        }

        return ['current' => $s4 ? 0 : count($done) + 1, 'done' => $done];
    }

    /**
     * Rundungsspielraum beim Vergleich mit der Rechnung eines Platzes: FlyRes rechnet netto auf Cent, der Platz brutto –
     * je Flug kann das 1 Cent ausmachen.
     */
    public static function roundingTolerance(int $flights): float
    {
        return 0.01 * $flights + 0.005;
    }

    /** Liefert die Bestätigung eines Bereichs (oder null). */
    public function check(int $cid, \DateTimeImmutable $month, string $area, string $ref = ''): ?MonthCheck
    {
        return $this->em->getRepository(MonthCheck::class)->findOneBy(['clientid' => $cid, 'month' => $month->modify('first day of this month')->setTime(0, 0),
            'area' => $area, 'ref' => strtoupper($ref)]);
    }

    /** Liefert die Bestätigung eines Bereichs; legt sie an, wenn es sie noch nicht gibt (ohne zu speichern). */
    public function checkOrNew(int $cid, \DateTimeImmutable $month, string $area, string $ref = ''): MonthCheck
    {
        $c = $this->check($cid, $month, $area, $ref);
        if (!$c) {
            $c = new MonthCheck($cid, $month, $area, $ref);
            $this->em->persist($c);
        }

        return $c;
    }

    /** Stand aus einer Bestätigung: geprüft (unverändert), geändert (seitdem anders) oder offen. */
    private static function checkState(?MonthCheck $c, int $count, float $amount): string
    {
        if (!$c || $c->getCheckedAt() === null) {
            return self::STATE_OPEN;
        }

        return $c->isValidFor($count, $amount) ? self::STATE_DONE : self::STATE_CHANGED;
    }

    /** Liefert, ob für das Konto eine vollständige Anschrift (Name, PLZ, Ort) hinterlegt ist. */
    private function address(int $acc): bool
    {
        $r = $this->em->getConnection()->fetchAssociative('SELECT b.zip, b.city FROM fres_account_billing b WHERE b.account_id = ?', [$acc]);

        return $r && trim((string) $r['zip']) !== '' && trim((string) $r['city']) !== '';
    }

    /** MwSt-Satz je Landegebühren-Regel (ID => Satz). */
    private function ruleVats(int $cid): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT id, vat_rate FROM fres_landing_fee_rule WHERE clientid = ?', [$cid]) as $r) {
            $out[(int) $r['id']] = (float) $r['vat_rate'];
        }

        return $out;
    }

    /** Namen der Flugplätze (ICAO => Name) aus der Flugplatz-Liste. */
    private function airfieldNames(): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT kennung, airfield FROM FRes_airfield') as $r) {
            $k = strtoupper(trim((string) $r['kennung']));
            if (strlen($k) === 4 && trim((string) $r['airfield']) !== '') {
                $out[$k] ??= trim((string) $r['airfield']);
            }
        }

        return $out;
    }
}
