<?php

namespace App\Legacy;

use App\Billing\FlightCost;
use App\Billing\FlightLog;
use App\Billing\FlightTimes;
use App\Billing\FlightTimesResult;
use App\Billing\LandingFeeCalculator;
use App\Billing\MasterData;
use App\Entity\Billing\Flight;
use App\Entity\FresAircraft;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Übernimmt die Flüge des Altsystems nach fres_flight (Stufe 2e) und gleicht sie mit FlyRes ab.
 *
 * - Wiederholbar: Schlüssel ist die Altsystem-Flugnummer (legacy_flight_no); vorhandene werden aktualisiert.
 * - Übernommen werden abgerechnete Flüge („gedruckt" → Status abgerechnet, Rechnungsnummer am Flug) und blockierte
 *   (→ Klärung). Im Altsystem noch offene/vorläufige Flüge bleiben draußen – sie werden dort noch abgerechnet und kommen
 *   mit einem späteren Lauf.
 * - Zeiten wie im Altsystem (Start/Landung UTC, Off-/Onblock, Blockzeit = FLUGDAUER), damit die Historie den alten
 *   Rechnungen entspricht. Landegebühr = Summe der LD-Positionen der Rechnung (Zustand „manuell").
 * - Reservierung wird verknüpft, wenn genau eine passt (gleiches Flugzeug, Start ±60 Min. um die Reservierung, bei
 *   mehreren die des Piloten).
 * - Überschneidet sich ein Altsystem-Flug mit einem in FlyRes erfassten Flug, wird er nicht übernommen, sondern verglichen.
 * - Abgleich ab einem Stichtag: Preis (Flugzeug + Lehrer) nach FlyRes-Stammdaten gegen die Rechnung, Landegebühr nach
 *   FlyRes-Regeln gegen die Rechnung, Blockzeit nach FlyRes-Rollzeitregel gegen das Altsystem.
 */
final class FlightImporter
{
    /** Größe der Schreibblöcke (flush/clear). */
    private const BATCH = 400;

    /** Bekommt Datenbank, Stammdaten und Kostenrechnung. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MasterData $data,
        private readonly FlightCost $cost,
        private readonly FlightLog $log,
    ) {
    }

    /**
     * Führt die Übernahme aus ($write = false: nur zählen und vergleichen) und liefert die Daten für den Bericht.
     *
     * @return array<string, mixed>
     */
    public function run(int $cid, FlightSource $src, string $from, string $compareFrom, bool $write, string $user): array
    {
        $aircraft   = $this->aircraftIds($cid);
        $customers  = $this->customerIds($cid);
        $types      = [];
        foreach ($this->data->flightTypes($cid) as $t) {
            $types[strtoupper($t->getCode())] = $t;
        }
        [$instructors, $instrReport] = $this->instructorIds($cid, $src->instructors(), $customers);
        $existing   = $this->existing($cid);
        $captured   = $this->captured($cid);
        $bookings   = $this->bookings($cid);
        $positions  = $src->positions();
        $taxiRules  = $this->data->taxiRules($cid);
        $kinds      = FlightLog::typeKinds($this->log->typesById($cid));
        $planes     = [];
        foreach ($this->em->getRepository(FresAircraft::class)->findBy(['clientid' => $cid]) as $p) {
            $planes[(int) $p->getId()] = ['mtow' => $p->getMtowKg(), 'noise' => $p->getNoiseClass()];
        }

        $st = ['gelesen' => 0, 'neu' => 0, 'aktualisiert' => 0, 'mit Reservierung' => 0, 'abgerechnet' => 0, 'Klärung (blockiert)' => 0];
        $skip = [];
        $unknown = ['Flugzeug' => [], 'Kunde' => 0, 'Flugart' => [], 'Lehrer' => []];
        $cmp  = ['n' => 0, 'price' => [], 'fee' => [], 'block' => [], 'both' => []];
        $cmpFlights = [];
        $pending    = 0;

        foreach ($src->flights() as $r) {
            $st['gelesen']++;
            if ($r['date'] === '' || $r['date'] < $from) {
                $r['date'] === '' ? $skip['ungültiges Datum'] = ($skip['ungültiges Datum'] ?? 0) + 1 : null;
                continue;
            }
            if (!in_array($r['state'], ['gedruckt', 'blockiert'], true)) {
                $skip['im Altsystem noch offen/vorläufig (kommt später)'] = ($skip['im Altsystem noch offen/vorläufig (kommt später)'] ?? 0) + 1;
                continue;
            }
            $aid = $aircraft[$r['aircraft']] ?? null;
            if (!$aid) {
                $unknown['Flugzeug'][$r['aircraft']] = ($unknown['Flugzeug'][$r['aircraft']] ?? 0) + 1;
                continue;
            }
            $pilot = $customers[$r['customer']] ?? null;
            if (!$pilot) {
                $unknown['Kunde']++;
                continue;
            }
            $type = $types[$r['type']] ?? null;
            if (!$type) {
                $unknown['Flugart'][$r['type']] = ($unknown['Flugart'][$r['type']] ?? 0) + 1;
                continue;
            }
            $times = self::times($r);
            if (!$times) {
                $skip['Zeiten unlesbar'] = ($skip['Zeiten unlesbar'] ?? 0) + 1;
                continue;
            }
            $instr = null;
            if ($r['instructor'] !== '') {
                $instr = $instructors[$r['instructor']] ?? null;
                if (!$instr) {
                    $unknown['Lehrer'][$r['instructor']] = ($unknown['Lehrer'][$r['instructor']] ?? 0) + 1;
                }
            }
            $times = new FlightTimesResult($times['date'], $times['takeoff'], $times['landing'], $times['off'], $times['on'],
                $times['flight'], $times['block'], $instr ? $times['block'] : 0, 0, 0, false);

            // In FlyRes erfasster Flug zur gleichen Zeit? Dann nicht übernehmen, sondern vergleichen.
            $clash = $this->clash($captured[$aid] ?? [], $times->takeoffUtc, $times->landingUtc);
            if ($clash) {
                $cmp['both'][] = ['no' => $r['no'], 'date' => $r['date'], 'aircraft' => $r['aircraft'],
                    'legacy' => sprintf('%s–%s, Block %d', $r['takeoff'], $r['landing'], $times->blockMinutes),
                    'flyres' => sprintf('%s–%s, Block %d', $clash['takeoff']->format('H:i'), $clash['landing']->format('H:i'), $clash['block'])];
                continue;
            }

            $old = isset($existing[$r['no']]) ? $this->em->find(Flight::class, $existing[$r['no']]) : null;
            if ($old && $old->isDeleted()) {
                $skip['in FlyRes gelöscht'] = ($skip['in FlyRes gelöscht'] ?? 0) + 1;
                continue;
            }
            $f = $old ?? new Flight($cid, $aid, $type->getId(), $pilot, $r['dep'] ?: 'XXXX', $r['arr'] ?: 'XXXX');
            $f->setAircraftId($aid)->setFlightTypeId($type->getId())->setPilotAccountId($pilot)->setInstructorAccountId($instr)
              ->setDepIcao(substr($r['dep'] ?: 'XXXX', 0, 4))->setArrIcao(substr($r['arr'] ?: 'XXXX', 0, 4))
              ->setLandings(min(99, $r['landings']))->applyTimes($times)
              ->setSource(Flight::SOURCE_LEGACY)->setLegacyFlightNo($r['no'])
              ->setRemark($r['remark'] !== '' ? mb_substr($r['remark'], 0, 255) : null);
            $booking = $this->matchBooking($bookings[$aid] ?? [], $times->takeoffUtc, $pilot);
            $f->setBookingId($booking);
            $st['mit Reservierung'] += $booking ? 1 : 0;

            $ld = $positions[$r['no']]['LD'] ?? null;
            if ($ld !== null) {
                $f->setLandingFee(number_format($ld, 5, '.', ''), Flight::FEE_MANUAL);
            } else {
                $f->setLandingFee(null, Flight::FEE_NONE);
            }
            if ($r['state'] === 'gedruckt') {
                $f->setStatus(Flight::STATUS_BILLED)->setLegacyInvoiceNo(substr(ltrim($r['invoice'], 'R'), 0, 12) ?: null);
                $st['abgerechnet']++;
            } else {
                $f->setStatus(Flight::STATUS_BLOCKED)->setLegacyInvoiceNo(null);
                if (!$f->getRemark()) {
                    $f->setRemark('im Altsystem blockiert');
                }
                $st['Klärung (blockiert)']++;
            }
            $f->touchBy($user);
            $old ? $st['aktualisiert']++ : $st['neu']++;

            // Abgleich (nur abgerechnete ab Stichtag mit Rechnungspositionen)
            if ($r['date'] >= $compareFrom && $r['state'] === 'gedruckt' && isset($positions[$r['no']])) {
                $fee = $this->ruleFee($cid, $f, $type, $aid, $planes[$aid] ?? ['mtow' => null, 'noise' => null]);
                $calc = FlightTimes::calculate($times->takeoffUtc, $times->landingUtc, $taxiRules, $f->getDepIcao(), $aid, false, $instr !== null);
                $cmpFlights[] = ['flight' => $f, 'r' => $r, 'pos' => $positions[$r['no']], 'fee' => $fee, 'block' => $calc->blockMinutes];
            }

            if ($write) {
                $this->em->persist($f);
                if (++$pending >= self::BATCH) {
                    $this->em->flush();
                    $cmpFlights = $this->compareBatch($cid, $cmpFlights, $kinds, $cmp);
                    $this->em->clear();
                    $pending = 0;
                }
            } elseif (count($cmpFlights) >= self::BATCH) {
                $cmpFlights = $this->compareBatch($cid, $cmpFlights, $kinds, $cmp);
            }
        }
        if ($write) {
            $this->em->flush();
        }
        $this->compareBatch($cid, $cmpFlights, $kinds, $cmp);
        if ($write) {
            $this->em->clear();
        }

        return ['stats' => $st, 'skip' => $skip, 'unknown' => $unknown, 'instructors' => $instrReport, 'compare' => $cmp,
                'from' => $from, 'compareFrom' => $compareFrom, 'write' => $write];
    }

    // ------------------------------------------------------------------ Abgleich

    /** Vergleicht einen Block von Flügen (Preis, Landegebühr, Blockzeit) und sammelt Abweichungen in $cmp. Liefert []. */
    private function compareBatch(int $cid, array $items, array $kinds, array &$cmp): array
    {
        if (!$items) {
            return [];
        }
        $costs = $this->cost->forFlights($cid, array_map(static fn ($i) => $i['flight'], $items), $kinds, true);
        foreach ($items as $idx => $it) {
            $cmp['n']++;
            $c   = $costs[$idx];
            $r   = $it['r'];
            $pos = $it['pos'];
            $ex  = ['no' => $r['no'], 'date' => $r['date'], 'aircraft' => $r['aircraft'], 'type' => $r['type']];

            $fly    = round(($c['aircraft']['net'] ?? 0) + ($c['discount']['net'] ?? 0) + ($c['instructor']['net'] ?? 0), 2);
            $legacy = round(($pos['F1'] ?? 0) + ($pos['FT'] ?? 0), 2);
            $why    = $c['missing'] ? 'kein Preis in FlyRes' : (($pos['discount'] ?? 0) > 0 ? 'mit Kundenrabatt' : 'Preis/Minuten');
            if (($pos['minutes'] ?? null) !== null && (int) round($pos['minutes']) !== $it['flight']->getBlockMinutes() && !$c['missing']) {
                $why = 'Minuten auf der Rechnung ≠ Blockzeit';
            }
            self::collect($cmp['price'], abs($fly - $legacy) > 0.02, $why, $fly - $legacy, $ex + ['flyres' => $fly, 'legacy' => $legacy]);

            $legFee = round($pos['LD'] ?? 0, 2);
            $flyFee = $it['fee'];
            $whyFee = $flyFee === null ? 'keine Regel in FlyRes' : ($legFee == 0.0 ? 'im Altsystem keine Landegebühr berechnet' : 'Betrag');
            self::collect($cmp['fee'], abs(($flyFee ?? 0) - $legFee) > 0.02, $whyFee, ($flyFee ?? 0) - $legFee,
                $ex + ['flyres' => $flyFee, 'legacy' => $legFee, 'arr' => $r['arr'], 'landings' => $r['landings']]);

            $lb = $it['flight']->getBlockMinutes();
            self::collect($cmp['block'], $it['block'] !== $lb, sprintf('FlyRes %+d Min.', $it['block'] - $lb), $it['block'] - $lb,
                $ex + ['flyres' => $it['block'], 'legacy' => $lb]);
        }

        return [];
    }

    /** Zählt eine Abweichung je Ursache (Anzahl, Summe, bis zu 8 Beispiele) bzw. einen Treffer. */
    private static function collect(array &$bucket, bool $diff, string $why, float $delta, array $example): void
    {
        if (!$diff) {
            $bucket['ok'] = ($bucket['ok'] ?? 0) + 1;

            return;
        }
        $b = &$bucket['diff'][$why];
        $b['n']   = ($b['n'] ?? 0) + 1;
        $b['sum'] = ($b['sum'] ?? 0) + $delta;
        if (count($b['examples'] ?? []) < 8) {
            $b['examples'][] = $example;
        }
    }

    /** Landegebühr nach FlyRes-Regeln (netto, Regel × Landungen) oder null ohne Regel bzw. 0 ohne Gebühr. */
    private function ruleFee(int $cid, Flight $f, $type, int $aid, array $plane): ?float
    {
        if ($type->isNoLandingFee() || $f->getLandings() === 0) {
            return 0.0;
        }
        static $rules = [];
        $key = $cid . '|' . $f->getArrIcao();
        $rules[$key] ??= $this->data->landingFeeRules($cid, $f->getArrIcao());
        $res = LandingFeeCalculator::calculate($rules[$key], FlightTimes::toLocal($f->getLandingUtc()), $type->getRateKind(), $aid, $plane['mtow'], $plane['noise']);

        return $res['rule'] ? round((float) $res['netExact'] * $f->getLandings(), 2) : null;
    }

    // ------------------------------------------------------------------ Zuordnungen

    /** Zeiten eines Altsystem-Flugs in UTC (Landung/Onblock über Mitternacht, Offblock vor Mitternacht) oder null. */
    private static function times(array $r): ?array
    {
        $utc = new \DateTimeZone('UTC');
        $mk  = static fn (string $hm) => preg_match('/^\d{2}:\d{2}$/', $hm) ? new \DateTimeImmutable($r['date'] . ' ' . $hm . ':00', $utc) : null;
        $to  = $mk($r['takeoff']);
        $la  = $mk($r['landing']);
        if (!$to || !$la) {
            return null;
        }
        if ($la <= $to) {
            $la = $la->modify('+1 day');
        }
        $off = $mk($r['offblock']) ?? $to;
        $on  = $mk($r['onblock']) ?? $la;
        if ($off > $to) {
            $off = $off->modify('-1 day');
        }
        if ($on < $la) {
            $on = $on->modify('+1 day');
        }
        $flight = intdiv($la->getTimestamp() - $to->getTimestamp(), 60);
        if ($flight <= 0 || $flight > 16 * 60) {
            return null;
        }

        return ['date' => new \DateTimeImmutable(FlightTimes::toLocal($to)->format('Y-m-d')), 'takeoff' => $to, 'landing' => $la,
                'off' => $off, 'on' => $on, 'flight' => $flight, 'block' => $r['block'] ?? intdiv($on->getTimestamp() - $off->getTimestamp(), 60)];
    }

    /** Kennung ohne „D-" => Flugzeug-ID (alle Flugzeuge des Mandanten, auch inaktive, nicht gelöschte). */
    private function aircraftIds(int $cid): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT id, kennung FROM FRes_aircraft WHERE clientid = ? AND is_deleted = 0', [$cid]) as $a) {
            $out[strtoupper(preg_replace('/^D-/i', '', trim((string) $a['kennung'])))] = (int) $a['id'];
        }

        return $out;
    }

    /** Altsystem-Kundennummer => Konto-ID. */
    private function customerIds(int $cid): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            'SELECT b.legacy_customer_number AS k, b.account_id AS a FROM fres_account_billing b
               JOIN FRes_accounts a ON a.id = b.account_id
              WHERE b.clientid = ? AND b.legacy_customer_number IS NOT NULL AND a.is_deleted = 0', [$cid]) as $r) {
            $out[trim((string) $r['k'])] = (int) $r['a'];
        }

        return $out;
    }

    /**
     * Lehrer-Kürzel => Konto-ID: über die Kundennummer des Lehrers, sonst über Nachname + Vorname (eindeutig, Fluglehrer
     * bevorzugt). Liefert die Zuordnung und eine Liste für den Bericht.
     *
     * @return array{0: array<string,int>, 1: list<array{code: string, name: string, how: string}>}
     */
    private function instructorIds(int $cid, array $legacy, array $customers): array
    {
        $byName = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            "SELECT a.id, a.lastname, a.firstname, MAX(f.role = 'ROLE_FI') AS fi FROM FRes_accounts a
               LEFT JOIN FRes_user2Functions af ON af.userid = a.id LEFT JOIN FRes_function f ON f.id = af.functionid
              WHERE a.clientid = ? AND a.is_deleted = 0 GROUP BY a.id, a.lastname, a.firstname", [$cid]) as $a) {
            $byName[mb_strtolower(trim((string) $a['lastname']))][] = ['id' => (int) $a['id'], 'fi' => (bool) $a['fi'], 'first' => mb_strtolower(trim((string) $a['firstname']))];
        }
        $map = [];
        $rep = [];
        foreach ($legacy as $code => $l) {
            $name = trim($l['lastname'] . ', ' . $l['firstname'], ', ');
            if ($l['customer'] !== '' && isset($customers[$l['customer']])) {
                $map[$code] = $customers[$l['customer']];
                $rep[] = ['code' => $code, 'name' => $name, 'how' => 'über Kundennummer'];
                continue;
            }
            // gleicher Nachname, Vorname gleich oder einer beginnt mit dem anderen („Andreas" ↔ „Andreas Peter")
            $first = mb_strtolower($l['firstname']);
            $cands = array_values(array_filter($byName[mb_strtolower($l['lastname'])] ?? [], static fn ($c) => $first !== '' && $c['first'] !== ''
                && (str_starts_with($c['first'], $first) || str_starts_with($first, $c['first']))));
            $fi    = array_values(array_filter($cands, static fn ($c) => $c['fi']));
            $pick  = count($fi) === 1 ? $fi[0] : (count($cands) === 1 ? $cands[0] : null);
            if ($pick) {
                $map[$code] = $pick['id'];
                $rep[] = ['code' => $code, 'name' => $name, 'how' => 'über den Namen' . ($pick['fi'] ? ' (Fluglehrer)' : '')];
            } else {
                $rep[] = ['code' => $code, 'name' => $name, 'how' => count($cands) > 1 ? 'nicht eindeutig – ohne Lehrer übernommen' : 'kein Konto gefunden – ohne Lehrer übernommen'];
            }
        }

        return [$map, $rep];
    }

    /** Altsystem-Flugnummer => Flug-ID der schon übernommenen Flüge. */
    private function existing(int $cid): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT id, legacy_flight_no FROM fres_flight WHERE clientid = ? AND legacy_flight_no IS NOT NULL', [$cid]) as $r) {
            $out[(int) $r['legacy_flight_no']] = (int) $r['id'];
        }

        return $out;
    }

    /** In FlyRes erfasste (nicht übernommene, nicht gelöschte) Flüge je Flugzeug: Start, Landung, Block. */
    private function captured(int $cid): array
    {
        $out = [];
        $utc = new \DateTimeZone('UTC');
        foreach ($this->em->getConnection()->fetchAllAssociative(
            "SELECT aircraft_id, takeoff_utc, landing_utc, block_minutes FROM fres_flight WHERE clientid = ? AND is_deleted = 0 AND source <> 'altsystem'", [$cid]) as $r) {
            $out[(int) $r['aircraft_id']][] = ['takeoff' => new \DateTimeImmutable($r['takeoff_utc'], $utc), 'landing' => new \DateTimeImmutable($r['landing_utc'], $utc), 'block' => (int) $r['block_minutes']];
        }

        return $out;
    }

    /** Erster erfasster Flug, der sich mit dem Zeitraum überschneidet, oder null. */
    private function clash(array $list, \DateTimeImmutable $to, \DateTimeImmutable $la): ?array
    {
        foreach ($list as $c) {
            if ($c['takeoff'] < $la && $to < $c['landing']) {
                return $c;
            }
        }

        return null;
    }

    /** Aktive Reservierungen je Flugzeug und Tag (Ortszeit): [Beginn, Ende, Pilot, ID]. */
    private function bookings(int $cid): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            "SELECT id, aircraftID, itemstart, itemstop, COALESCE(owner_user_id, createdByUserID) AS pilot FROM FRes_booking
              WHERE clientid = ? AND status = '0'", [$cid]) as $b) {
            $start = new \DateTimeImmutable($b['itemstart']);
            $out[(int) $b['aircraftID']][$start->format('Y-m-d')][] = [$start->getTimestamp(), (new \DateTimeImmutable($b['itemstop']))->getTimestamp(), (int) $b['pilot'], (int) $b['id']];
        }

        return $out;
    }

    /** Passende Reservierung: Start (Ortszeit) liegt höchstens 60 Min. vor Beginn bis 60 Min. nach Ende; bei mehreren die des Piloten. */
    private function matchBooking(array $byDay, \DateTimeImmutable $takeoffUtc, int $pilot): ?int
    {
        $local = FlightTimes::toLocal($takeoffUtc);
        $ts    = (new \DateTimeImmutable($local->format('Y-m-d H:i:s')))->getTimestamp();
        $hits  = array_values(array_filter($byDay[$local->format('Y-m-d')] ?? [], static fn ($b) => $ts >= $b[0] - 3600 && $ts <= $b[1] + 3600));
        if (count($hits) > 1) {
            $hits = array_values(array_filter($hits, static fn ($b) => $b[2] === $pilot));
        }

        return count($hits) === 1 ? $hits[0][3] : null;
    }
}
