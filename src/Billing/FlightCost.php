<?php

namespace App\Billing;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\AccountDiscount;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\Flight;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\PriceGroup;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Kostenvorschau je Flug (Stufe 2d): Flugzeug (Preis am Flugtag je Flugzeug, Preisart und Preisgruppe des Piloten ×
 * Block- bzw. Flugminuten, abzüglich Kundenrabatt), Lehrer (Preis am Flugtag × Lehrerminuten) und Landegebühr (am Flug
 * gespeichert). Je Position auf Cent gerundet, Brutto je Position mit ihrem MwSt-Satz. Nur Vorschau – die Rechnung
 * (Stufe 3) rechnet beim Abschließen selbst und speichert die Beträge.
 *
 * Preisregeln: erst ein Sonderpreis des Kunden für das Flugzeug (fres_special_rate, auch bei Schulung), dann die
 * Preisgruppe des Piloten, sonst der Standardpreis (ohne Gruppe). Schulung ohne eigenen
 * Schulungspreis nimmt den Charterpreis – im Altsystem war der Schulungspreis genau Charter + Lehrer, in FlyRes steht
 * der Lehrer als eigene Position. Kundenrabatt gilt auf Flugzeug und Lehrer (im Altsystem auf den ganzen Schulungspreis), nicht
 * auf Landegebühren; es zählt der Rabatt, der
 * am Flugtag galt (Rabatt-Geschichte), sonst der aktuelle.
 */
final class FlightCost
{
    /** Bekommt die Datenbank. */
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Rechnet die Kosten mehrerer Flüge.
     *
     * @param list<Flight>        $flights
     * @param array<int,string>   $typeKinds Flugart-ID => Preisart (school/charter/none)
     * @param bool                $byIndex   Ergebnis nach Listenposition statt Flug-ID (für noch nicht gespeicherte Flüge)
     * @return array<int, array{aircraft: ?array, discount: ?array, instructor: ?array, fee: ?array, net: float, gross: float, missing: list<string>}>
     */
    public function forFlights(int $cid, array $flights, array $typeKinds, bool $byIndex = false): array
    {
        if (!$flights) {
            return [];
        }
        $rates     = $this->aircraftRates($cid);
        $instRates = $this->instructorRates($cid);
        $accIds    = array_values(array_unique(array_map(static fn (Flight $f) => $f->getBilledAccountId(), $flights)));
        $customers = $this->customers($cid, $accIds);
        $specials  = $this->specialRates($cid, $accIds);
        $fiGroup   = $this->instructorGroup($cid);
        $feeVat    = $this->feeVat($cid, array_values(array_unique(array_filter(array_map(static fn (Flight $f) => $f->getLandingFeeRuleId(), $flights)))));

        $out = [];
        foreach (array_values($flights) as $idx => $f) {
            $day  = $f->getFlightDate();
            $kind = $typeKinds[$f->getFlightTypeId()] ?? 'none';
            $cust = $customers[$f->getBilledAccountId()] ?? ['group' => null, 'discount' => 0.0, 'history' => []];
            foreach ($cust['history'] as $h) {
                if ($h->covers($day)) {
                    $cust['discount'] = (float) $h->getDiscountPct();
                    break;
                }
            }
            $c    = ['aircraft' => null, 'discount' => null, 'instructor' => null, 'fee' => null, 'net' => 0.0, 'gross' => 0.0, 'missing' => []];

            $rate = $sp = null;
            if ($kind !== 'none') {
                $rate = $this->aircraftRate($rates, $f->getAircraftId(), $kind, $cust['group'], $day);
                $sp   = $this->specialOn($specials[$f->getAircraftId() . '|' . $f->getBilledAccountId()] ?? [], $day);
                if ($sp) {
                    // Sonderpreis ersetzt den Flugzeugpreis (Charter und Schulung); Grundlage wie beim normalen Preis
                    $std = $this->aircraftRate($rates, $f->getAircraftId(), 'charter', null, $day);
                    $min = $std && $std->getBillingBasis() === 'flight' ? $f->getFlightMinutes() : $f->getBlockMinutes();
                    $c['aircraft'] = self::position((float) $sp['price_per_min'], $min, (float) $sp['vat_rate']) + ['fallback' => false, 'group' => 'Sonderpreis', 'special' => (int) $sp['id']];
                } elseif ($rate) {
                    $min = $rate->getBillingBasis() === 'flight' ? $f->getFlightMinutes() : $f->getBlockMinutes();
                    $c['aircraft'] = self::position((float) $rate->getPricePerMin(), $min, (float) $rate->getVatRate())
                        + ['fallback' => $rate->getRateKind() !== $kind, 'group' => $rate->getPriceGroup()?->getName()];
                } else {
                    $c['missing'][] = sprintf('Kein Flugzeugpreis (%s) am %s – bitte unter Stammdaten → Preise ergänzen.',
                        $kind === 'school' ? 'Schulung' : 'Charter', $day->format('d.m.Y'));
                }
            }

            // Lehrerminuten ohne Lehrer-Konto gibt es nur bei übernommenen Altflügen (z. B. Solo ohne Kürzel): Preis für alle
            $inst = $f->getInstructorAccountId();
            if ($f->getInstructorMinutes() > 0) {
                // Vorrang: Lehrer + Schüler, dann Lehrer, dann „alle Lehrer“
                $ir = ($inst ? PriceTimeline::validOn($instRates[$inst . '|' . $f->getPilotAccountId()] ?? [], $day) : null)
                    ?? ($inst ? PriceTimeline::validOn($instRates[$inst] ?? [], $day) : null) ?? PriceTimeline::validOn($instRates[0] ?? [], $day);
                if ($ir) {
                    $c['instructor'] = self::position((float) $ir->getPricePerMin(), $f->getInstructorMinutes(), (float) $ir->getVatRate());
                } else {
                    $c['missing'][] = sprintf('Kein Lehrerpreis am %s.', $day->format('d.m.Y'));
                }
            }

            // Fluglehrer-Preis ersetzt den Kundenrabatt (nur ein Vorteil, nicht beides – anders als früher im Altsystem)
            if ($fiGroup !== null && $rate && !$sp && $rate->getPriceGroup()?->getId() === $fiGroup) {
                $cust['discount'] = 0.0;
            }

            // Kundenrabatt auf Flugzeug und Lehrer (wie im Altsystem auf den ganzen Schulungspreis), nicht auf Landegebühren
            if ($cust['discount'] > 0 && ($c['aircraft'] || $c['instructor'])) {
                $da = $c['aircraft'] ? -round($c['aircraft']['net'] * $cust['discount'] / 100, 2) : 0.0;
                $di = $c['instructor'] ? -round($c['instructor']['net'] * $cust['discount'] / 100, 2) : 0.0;
                $c['discount'] = ['pct' => $cust['discount'], 'net' => round($da + $di, 2), 'aircraft' => $da, 'instructor' => $di,
                    'vat' => ($c['aircraft'] ?? $c['instructor'])['vat'],
                    'gross' => round(($c['aircraft'] ? round($da * (1 + $c['aircraft']['vat'] / 100), 2) : 0) + ($c['instructor'] ? round($di * (1 + $c['instructor']['vat'] / 100), 2) : 0), 2)];
            }

            if ($f->getLandingFee() !== null && $f->getLandingFeeState() !== Flight::FEE_NONE) {
                $net = round((float) $f->getLandingFee(), 2);
                $vat = $feeVat[$f->getLandingFeeRuleId() ?? 0] ?? 19.0;
                $c['fee'] = ['net' => $net, 'vat' => $vat, 'gross' => round($net * (1 + $vat / 100), 2)];
            }

            foreach (['aircraft', 'discount', 'instructor', 'fee'] as $k) {
                if ($c[$k]) {
                    $c['net']   += $c[$k]['net'];
                    $c['gross'] += $c[$k]['gross'];
                }
            }
            $c['net']   = round($c['net'], 2);
            $c['gross'] = round($c['gross'], 2);
            $out[$byIndex ? $idx : (int) $f->getId()] = $c;
        }

        return $out;
    }

    /** Kurzbeschreibung der Kosten für Tooltip und Liste, z. B. „Flugzeug 50 Min. × 2,12883 = 106,44 € netto · …". */
    public static function describe(array $c): string
    {
        $eur   = static fn (float $v) => number_format($v, 2, ',', '.') . ' €';
        $parts = [];
        if ($c['aircraft']) {
            $a = $c['aircraft'];
            $parts[] = sprintf('Flugzeug %d Min. × %s = %s%s', $a['minutes'], number_format($a['perMin'], 5, ',', '.'), $eur($a['net']),
                $a['fallback'] ? ' (Charterpreis)' : '') . ($a['group'] ? ' [' . $a['group'] . ']' : '');
        }
        if ($c['discount']) {
            $parts[] = sprintf('Rabatt %s %% = %s', rtrim(rtrim(number_format($c['discount']['pct'], 2, ',', ''), '0'), ','), $eur($c['discount']['net']));
        }
        if ($c['instructor']) {
            $i = $c['instructor'];
            $parts[] = sprintf('Lehrer %d Min. × %s = %s', $i['minutes'], number_format($i['perMin'], 5, ',', '.'), $eur($i['net']));
        }
        if ($c['fee']) {
            $parts[] = 'Landegebühr ' . $eur($c['fee']['net']);
        }
        $parts[] = sprintf('netto %s, brutto %s', $eur($c['net']), $eur($c['gross']));

        return implode(' · ', $parts);
    }

    /** Eine Position: Preis je Minute × Minuten, netto auf Cent, brutto mit MwSt-Satz. */
    private static function position(float $perMin, int $minutes, float $vat): array
    {
        $net = round($perMin * $minutes, 2);

        return ['minutes' => $minutes, 'perMin' => $perMin, 'net' => $net, 'vat' => $vat, 'gross' => round($net * (1 + $vat / 100), 2)];
    }

    /**
     * Am Tag gültiger Flugzeugpreis: Preisgruppe des Kunden vor Standard; Schulung ohne Schulungspreis → Charter.
     */
    private function aircraftRate(array $rates, int $aid, string $kind, ?int $group, \DateTimeImmutable $day): ?AircraftRate
    {
        foreach (array_unique([$kind, $kind === 'school' ? 'charter' : $kind]) as $k) {
            foreach (array_unique([$group ?? 0, 0]) as $g) {
                $r = PriceTimeline::validOn($rates["{$aid}|{$k}|{$g}"] ?? [], $day);
                if ($r) {
                    return $r;
                }
            }
        }

        return null;
    }

    /** Flugzeugpreise je „Flugzeug|Preisart|Preisgruppe" (0 = Standard). */
    private function aircraftRates(int $cid): array
    {
        $out = [];
        foreach ($this->em->getRepository(AircraftRate::class)->findBy(['clientid' => $cid]) as $r) {
            $out[$r->getAircraftId() . '|' . $r->getRateKind() . '|' . ($r->getPriceGroup()?->getId() ?? 0)][] = $r;
        }

        return $out;
    }

    /**
     * Sonderpreis-Regeln (nicht gelöscht) der Kunden je „Flugzeug|Konto", aufsteigend nach gültig ab.
     * @return array<string, list<array{valid_from: string, price_per_min: string, vat_rate: string}>>
     */
    private function specialRates(int $cid, array $accountIds): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            'SELECT s.id, s.aircraft_id, a.account_id, s.valid_from, s.valid_to, s.price_per_min, s.vat_rate FROM fres_special_rate s
               JOIN fres_special_rate_account a ON a.special_rate_id = s.id
              WHERE s.clientid = ? AND s.is_deleted = 0 AND a.account_id IN (?) ORDER BY s.valid_from, s.id',
            [$cid, $accountIds], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER]) as $r) {
            $out[$r['aircraft_id'] . '|' . $r['account_id']][] = $r;
        }

        return $out;
    }

    /** Am Tag gültige Sonderpreis-Regel (die jüngste mit gültig ab ≤ Tag ≤ gilt bis) oder null. */
    private function specialOn(array $list, \DateTimeImmutable $day): ?array
    {
        $hit = null;
        $d   = $day->format('Y-m-d');
        foreach ($list as $r) {
            if ($r['valid_from'] <= $d && ($r['valid_to'] === null || $d <= $r['valid_to'])) {
                $hit = $r;
            }
        }

        return $hit;
    }

    /** Lehrerpreise je Lehrer-ID (0 = für alle; „Lehrer|Schüler“ = nur für diesen Schüler). */
    private function instructorRates(int $cid): array
    {
        $out = [];
        foreach ($this->em->getRepository(InstructorRate::class)->findBy(['clientid' => $cid]) as $r) {
            $key = $r->getInstructorAccountId() ?? 0;
            $out[$r->getPilotAccountId() && $key ? $key . '|' . $r->getPilotAccountId() : $key][] = $r;
        }

        return $out;
    }

    /**
     * Preisgruppe, aktueller Rabatt und frühere Rabatte (Zeiträume) der Rechnungsempfänger. Fluglehrer (Rolle Fluglehrer)
     * ohne eigene Preisgruppe bekommen automatisch die aktive Preisgruppe „Fluglehrer", falls es sie gibt.
     *
     * @return array<int, array{group: ?int, discount: float, history: list<AccountDiscount>}>
     */
    private function customers(int $cid, array $accountIds): array
    {
        $out = [];
        foreach ($this->em->getRepository(AccountBilling::class)->findBy(['clientid' => $cid, 'accountId' => $accountIds]) as $b) {
            $out[$b->getAccountId()] = ['group' => $b->getPriceGroup()?->getId(), 'discount' => (float) $b->getDiscountPct(), 'history' => []];
        }
        foreach ($this->em->getRepository(AccountDiscount::class)->findBy(['clientid' => $cid, 'accountId' => $accountIds]) as $h) {
            $out[$h->getAccountId()] ??= ['group' => null, 'discount' => 0.0, 'history' => []];
            $out[$h->getAccountId()]['history'][] = $h;
        }
        if ($fiGroup = $this->instructorGroup($cid)) { // eigener Abruf, damit customers() allein vollständig bleibt
            foreach ($this->instructors($cid, $accountIds) as $acc) {
                $out[$acc] ??= ['group' => null, 'discount' => 0.0, 'history' => []];
                $out[$acc]['group'] ??= $fiGroup;
            }
        }

        return $out;
    }

    /** ID der aktiven Preisgruppe „Fluglehrer" des Mandanten (null, wenn es keine gibt). */
    public function instructorGroup(int $cid): ?int
    {
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM fres_price_group WHERE clientid = ? AND name = ? AND active = 1 ORDER BY id LIMIT 1',
            [$cid, PriceGroup::INSTRUCTORS]);

        return $id !== false ? (int) $id : null;
    }

    /**
     * Welche der Konten als Fluglehrer markiert sind (Funktion mit Rolle ROLE_FI).
     * @param list<int> $accountIds
     * @return list<int>
     */
    private function instructors(int $cid, array $accountIds): array
    {
        if (!$accountIds) {
            return [];
        }

        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT a.id FROM FRes_accounts a JOIN FRes_user2Functions uf ON uf.userid = a.id JOIN FRes_function f ON f.id = uf.functionid
              WHERE a.clientid = ? AND f.role = 'ROLE_FI' AND a.id IN (?)",
            [$cid, $accountIds], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER]));
    }

    /** MwSt-Satz je Landegebühr-Regel. */
    private function feeVat(int $cid, array $ruleIds): array
    {
        $out = [];
        if ($ruleIds) {
            foreach ($this->em->getRepository(LandingFeeRule::class)->findBy(['clientid' => $cid, 'id' => $ruleIds]) as $r) {
                $out[(int) $r->getId()] = (float) $r->getVatRate();
            }
        }

        return $out;
    }
}
