<?php

namespace App\Billing;

use App\Entity\Billing\Flight;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Probelauf vor der Umstellung: rechnet die Flüge eines Zeitraums, die das Altsystem schon abgerechnet hat, mit den
 * heutigen Preisen und Regeln von FlyRes nach (FlightCost – genau wie ein Abrechnungslauf) und vergleicht je Flug mit den
 * Positionen der Altsystem-Rechnung (F1 Flugzeug, FT Lehrer, LD Landungen). Ändert nichts.
 */
final class LegacyComparison
{
    /** Bekommt Datenbank, Kostenrechnung und Flugbuch (Preisart je Flugart). */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FlightCost $cost,
        private readonly FlightLog $log,
    ) {
    }

    /**
     * Vergleicht alle Flüge mit Flugtag im Zeitraum.
     * @return array{flights: list<array>, causes: array<string, array{n: int, diff: float}>, customers: list<array>,
     *               n: int, equal: int, split: int, legacy: float, flyres: float, notCompared: int}
     * equal = Betrag gleich; split = davon Schulungsflüge, die nur anders aufgeteilt sind (Lehrer als eigene Position).
     */
    public function compare(int $cid, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $conn = $this->em->getConnection();
        // Positionen der letzten Rechnung (vor Lieferschein) je Flug
        $rows = $conn->fetchAllAssociative(
            "SELECT l.flight_id, l.kind, l.quantity, l.unit_price, l.discount_pct, l.net, i.id AS invoice_id, i.number, i.doc_type, i.account_id
               FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id JOIN fres_flight f ON f.id = l.flight_id
              WHERE i.clientid = ? AND i.source = 'altsystem' AND i.status = 'abgeschlossen' AND i.doc_type IN ('R', 'L')
                AND l.kind IN ('F1', 'FT', 'LD') AND f.flight_date BETWEEN ? AND ?
              ORDER BY l.flight_id, (i.doc_type = 'R'), i.id",
            [$cid, $from->format('Y-m-d'), $to->format('Y-m-d')]);
        $legacy = [];
        foreach ($rows as $r) {
            $fid = (int) $r['flight_id'];
            if (!isset($legacy[$fid]) || $legacy[$fid]['invoice_id'] !== (int) $r['invoice_id']) {
                // spätere Rechnung (bzw. Rechnung nach Lieferschein) ersetzt die frühere
                $legacy[$fid] = ['invoice_id' => (int) $r['invoice_id'], 'number' => $r['doc_type'] . $r['number'], 'account' => (int) $r['account_id'], 'pos' => []];
            }
            $p = &$legacy[$fid]['pos'][$r['kind']];
            $p['net']   = ($p['net'] ?? 0.0) + (float) $r['net'];
            $p['qty']   = ($p['qty'] ?? 0.0) + (float) $r['quantity'];
            $p['price'] = (float) $r['unit_price'];
            $p['disc']  = (float) $r['discount_pct'];
            unset($p);
        }

        $flights = $legacy ? $this->em->getRepository(Flight::class)->findBy(['id' => array_keys($legacy)]) : [];
        $costs   = $this->cost->forFlights($cid, $flights, FlightLog::typeKinds($this->log->typesById($cid)));
        $planes  = array_column($conn->fetchAllAssociative('SELECT id, kennung FROM FRes_aircraft WHERE clientid = ?', [$cid]), 'kennung', 'id');
        $names   = $this->names(array_merge(array_column($legacy, 'account'), array_map(static fn (Flight $f) => $f->getPilotAccountId(), $flights)));

        $out = ['flights' => [], 'causes' => [], 'customers' => [], 'n' => 0, 'equal' => 0, 'split' => 0, 'legacy' => 0.0, 'flyres' => 0.0];
        $cust = [];
        usort($flights, static fn (Flight $a, Flight $b) => [$a->getFlightDate(), $a->getId()] <=> [$b->getFlightDate(), $b->getId()]);
        foreach ($flights as $f) {
            $l = $legacy[$f->getId()];
            $c = $costs[$f->getId()];
            $parts = [
                'Flugzeug'    => [round(($c['aircraft']['net'] ?? 0) + ($c['discount']['aircraft'] ?? 0), 2), round($l['pos']['F1']['net'] ?? 0, 2)],
                'Lehrer'      => [round(($c['instructor']['net'] ?? 0) + ($c['discount']['instructor'] ?? 0), 2), round($l['pos']['FT']['net'] ?? 0, 2)],
                'Landegebühr' => [round($c['fee']['net'] ?? 0, 2), round($l['pos']['LD']['net'] ?? 0, 2)],
            ];
            $fly = round(array_sum(array_column($parts, 0)), 2);
            $leg = round(array_sum(array_column($parts, 1)), 2);
            // Schulung: das Altsystem rechnet den Lehrer im Flugzeugpreis mit (keine eigene Lehrer-Position), FlyRes getrennt –
            // dann Flugzeug und Lehrer zusammen vergleichen
            $split = false;
            if (($l['pos']['FT']['net'] ?? 0.0) == 0.0 && $parts['Lehrer'][0] != 0.0 && abs($parts['Flugzeug'][1] - $parts['Flugzeug'][0]) > 0.01) {
                $split = true;
                $parts = ['Schulung (Flugzeug + Lehrer)' => [round($parts['Flugzeug'][0] + $parts['Lehrer'][0], 2), $parts['Flugzeug'][1]],
                    'Landegebühr' => $parts['Landegebühr']];
            }
            $causes = [];
            if (abs($fly - $leg) > 0.01) {
                foreach ($parts as $part => [$pf, $pl]) {
                    if (abs($pf - $pl) > 0.01) {
                        $why = $c['missing'] && $part !== 'Landegebühr' ? 'kein Preis in FlyRes'
                            : ($split && $part !== 'Landegebühr' ? self::schoolCause($c, $pf - $pl) : self::cause($part, $c, $l['pos'], $pf, $pl));
                        $causes[] = ['why' => $why, 'diff' => round($pf - $pl, 2)];
                        $out['causes'][$why]['n'] = ($out['causes'][$why]['n'] ?? 0) + 1;
                        $out['causes'][$why]['diff'] = round(($out['causes'][$why]['diff'] ?? 0) + $pf - $pl, 2);
                    }
                }
                if (!$causes) {
                    $why = 'Rundung: Flugzeug und Lehrer einzeln gerundet';
                    $causes[] = ['why' => $why, 'diff' => round($fly - $leg, 2)];
                    $out['causes'][$why]['n'] = ($out['causes'][$why]['n'] ?? 0) + 1;
                    $out['causes'][$why]['diff'] = round(($out['causes'][$why]['diff'] ?? 0) + $fly - $leg, 2);
                }
            }
            $out['split'] += $split && !$causes ? 1 : 0;
            $out['n']++;
            $out['legacy'] += $leg;
            $out['flyres'] += $fly;
            $acc = $l['account'];
            $cust[$acc] ??= ['account' => $acc, 'name' => $names[$acc] ?? ('Konto ' . $acc), 'n' => 0, 'diffN' => 0, 'legacy' => 0.0, 'flyres' => 0.0];
            $cust[$acc]['n']++;
            $cust[$acc]['legacy'] += $leg;
            $cust[$acc]['flyres'] += $fly;
            if (!$causes) {
                $out['equal']++;
                continue;
            }
            $cust[$acc]['diffN']++;
            $out['flights'][] = [
                'id' => (int) $f->getId(), 'date' => $f->getFlightDate(), 'aircraft' => $planes[$f->getAircraftId()] ?? '?', 'legacyNo' => $f->getLegacyFlightNo(),
                'pilot' => $names[$f->getPilotAccountId()] ?? '', 'customer' => $cust[$acc]['name'], 'account' => $acc, 'invoice' => $l['number'],
                'route' => $f->getDepIcao() . '–' . $f->getArrIcao(), 'legacy' => $leg, 'flyres' => $fly, 'diff' => round($fly - $leg, 2),
                'causes' => $causes, 'detail' => FlightCost::describe($c), 'legacyDetail' => self::describeLegacy($l['pos']),
            ];
        }
        uasort($out['causes'], static fn ($a, $b) => $b['n'] <=> $a['n']);
        foreach ($cust as &$x) {
            $x['legacy'] = round($x['legacy'], 2);
            $x['flyres'] = round($x['flyres'], 2);
            $x['diff']   = round($x['flyres'] - $x['legacy'], 2);
        }
        unset($x);
        $out['customers'] = array_values(array_filter($cust, static fn ($x) => $x['diffN'] > 0));
        usort($out['customers'], static fn ($a, $b) => abs($b['diff']) <=> abs($a['diff']));
        $out['legacy'] = round($out['legacy'], 2);
        $out['flyres'] = round($out['flyres'], 2);
        // abgerechnete Flüge im Zeitraum ohne Positionen auf einer Altsystem-Rechnung (z. B. ohne Berechnung)
        $out['notCompared'] = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM fres_flight WHERE clientid = ? AND flight_date BETWEEN ? AND ? AND source = 'altsystem' AND is_deleted = 0"
            . ($legacy ? ' AND id NOT IN (' . implode(',', array_map('intval', array_keys($legacy))) . ')' : ''),
            [$cid, $from->format('Y-m-d'), $to->format('Y-m-d')]);

        return $out;
    }

    /** Ursache einer Abweichung in einem Teil (Flugzeug, Lehrer, Landegebühr), möglichst konkret. */
    private static function cause(string $part, array $c, array $pos, float $fly, float $leg): string
    {
        $fmt = static fn (float $v) => number_format($v, 5, ',', '');
        if ($part === 'Landegebühr') {
            return match (true) {
                $leg == 0.0   => 'Landegebühr: im Altsystem nicht berechnet',
                $fly == 0.0   => 'Landegebühr: fehlt in FlyRes',
                default       => 'Landegebühr: anderer Betrag',
            };
        }
        [$key, $kind] = $part === 'Flugzeug' ? ['aircraft', 'F1'] : ['instructor', 'FT'];
        $p = $pos[$kind] ?? null;
        $a = $c[$key];
        if (!$p || $leg == 0.0) {
            return $part . ': im Altsystem nicht berechnet';
        }
        if (!$a) {
            return $part . ': fehlt in FlyRes';
        }
        if ((int) round($p['qty']) !== (int) $a['minutes']) {
            return $part . ': andere Minuten';
        }
        if (abs($p['price'] - $a['perMin']) > 0.00002) {
            return $part . ': anderer Minutenpreis';
        }
        if ($part === 'Flugzeug' && abs(($c['discount']['pct'] ?? 0) - $p['disc']) > 0.001) {
            return 'Flugzeug: anderer Rabatt';
        }

        return $part . ': Rundung';
    }

    /**
     * Ursache bei Schulungsflügen (Altsystem: ein Preis für Flugzeug + Lehrer): Cent-Rundung, weil FlyRes beide Positionen
     * einzeln rundet; Rabatt, den das Altsystem auch auf den Lehreranteil gab (FlyRes nur aufs Flugzeug); sonst Preis.
     */
    private static function schoolCause(array $c, float $diff): string
    {
        if (abs($diff) <= 0.02) {
            return 'Rundung: Flugzeug und Lehrer einzeln gerundet';
        }
        $pct = (float) ($c['discount']['pct'] ?? 0);
        if ($pct > 0 && $c['instructor'] && abs($diff - round($c['instructor']['net'] * $pct / 100, 2)) <= 0.03) {
            return 'Rabatt: Altsystem gibt ihn auch auf den Lehreranteil';
        }

        return 'Schulung: anderer Gesamtpreis (Flugzeug + Lehrer)';
    }

    /** Kurzbeschreibung der Altsystem-Positionen, z. B. „Flugzeug 50 Min. × 2,12883 (Rabatt 5 %) = 101,12 € · …". */
    private static function describeLegacy(array $pos): string
    {
        $eur = static fn (float $v) => number_format($v, 2, ',', '.') . ' €';
        $out = [];
        foreach (['F1' => 'Flugzeug', 'FT' => 'Lehrer'] as $k => $label) {
            if (isset($pos[$k])) {
                $out[] = sprintf('%s %d Min. × %s%s = %s', $label, (int) round($pos[$k]['qty']), number_format($pos[$k]['price'], 5, ',', ''),
                    $pos[$k]['disc'] > 0 ? ' (Rabatt ' . rtrim(rtrim(number_format($pos[$k]['disc'], 2, ',', ''), '0'), ',') . ' %)' : '', $eur($pos[$k]['net']));
            }
        }
        if (isset($pos['LD'])) {
            $out[] = 'Landegebühr ' . $eur($pos['LD']['net']);
        }

        return $out ? implode(' · ', $out) . ' (netto)' : '–';
    }

    /** Namen der Konten („Vorname Nachname"). */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            "SELECT id, TRIM(CONCAT(COALESCE(firstname, ''), ' ', COALESCE(lastname, ''))) AS n FROM FRes_accounts WHERE id IN (?)",
            [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]) as $r) {
            $out[(int) $r['id']] = $r['n'];
        }

        return $out;
    }
}
