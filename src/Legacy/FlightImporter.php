<?php

namespace App\Legacy;

use App\Billing\FlightCost;
use App\Billing\FlightLog;
use App\Billing\FlightTimes;
use App\Billing\FlightTimesResult;
use App\Billing\LandingFeeCalculator;
use App\Billing\MasterData;
use App\Entity\Billing\AccountDiscount;
use App\Entity\Billing\Flight;
use App\Entity\Billing\LandingFeeRule;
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
     * $fixedInstructors: feste Zuordnung Lehrer-Kürzel => Konto-ID oder anderes Kürzel (geht vor der automatischen).
     * $customerHints: Kundennummer => Konto-ID aus dem Kundenvorschlag (zweite Nummern derselben Person), als Rückfall.
     *
     * @return array<string, mixed>
     */
    public function run(int $cid, FlightSource $src, string $from, string $compareFrom, bool $write, string $user, array $fixedInstructors = [], array $customerHints = []): array
    {
        $aircraft   = $this->aircraftIds($cid);
        [$customers, $aliases] = $this->customerMap($cid, $src, $customerHints);
        $types      = [];
        foreach ($this->data->flightTypes($cid) as $t) {
            $types[strtoupper($t->getCode())] = $t;
        }
        [$instructors, $instrReport] = $this->instructorIds($cid, $src->instructors(), $customers, $fixedInstructors);
        $fiAccounts     = $this->fiAccounts($cid);
        $legacyTeachers = array_flip(array_filter(array_values($instructors)));
        $existing   = $this->existing($cid);
        $captured   = $this->captured($cid);
        $bookings   = $this->bookings($cid);
        $positions  = $src->positions();
        $taxiRules  = $this->data->taxiRules($cid);
        $kinds      = FlightLog::typeKinds($this->log->typesById($cid));
        // Rabatt-Geschichte zuerst, damit der Abgleich schon mit den damaligen Rabatten rechnet
        [$discounts, $feeRules] = $this->histories($cid, $src, $customers, $positions, $from, $aircraft, $types, $kinds);
        if ($write) {
            $this->writeDiscounts($cid, $discounts, $user);
            $this->writeFeeRules($cid, $feeRules, $user);
        }
        $planes     = [];
        foreach ($this->em->getRepository(FresAircraft::class)->findBy(['clientid' => $cid]) as $p) {
            $planes[(int) $p->getId()] = ['mtow' => $p->getMtowKg(), 'noise' => $p->getNoiseClass()];
        }

        $st = ['gelesen' => 0, 'neu' => 0, 'aktualisiert' => 0, 'mit Reservierung' => 0, 'abgerechnet' => 0, 'ohne Rechnung (blockiert, eingeordnet)' => 0, 'Klärung (blockiert)' => 0,
               'Charter mit Lehrer ohne Lehrerpreis' => 0,
               'offen: ohne Rechnung (bis 2022)' => 0, 'offen: Klärung' => 0, 'offen: erfasst (2026)' => 0];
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
            if (!in_array($r['state'], ['gedruckt', 'blockiert', 'offen', 'vorläufig'], true)) {
                $skip['unbekannter Status im Altsystem'] = ($skip['unbekannter Status im Altsystem'] ?? 0) + 1;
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
            // Charterflug mit Lehrer, für den das Altsystem keinen Lehrer berechnet hat: bleibt so (Martin 2026-12-16)
            $noInstrCharge = $instr && ($kinds[$type->getId()] ?? null) === 'charter' && $r['state'] === 'gedruckt'
                && isset($positions[$r['no']]) && (float) ($positions[$r['no']]['FT'] ?? 0) == 0.0;
            if ($noInstrCharge) {
                $st['Charter mit Lehrer ohne Lehrerpreis']++;
            }
            $times = new FlightTimesResult($times['date'], $times['takeoff'], $times['landing'], $times['off'], $times['on'],
                $times['flight'], $times['block'], ($instr || $type->isWithInstructor()) && !$noInstrCharge ? $times['block'] : 0, 0, 0, false);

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
            // Blockierter Altflug, über den in FlyRes schon entschieden wurde (nicht mehr Klärung): bleibt, wie er ist
            if ($old && $r['state'] === 'blockiert' && $old->getStatus() !== Flight::STATUS_BLOCKED
                && !($old->getStatus() === Flight::STATUS_NO_CHARGE && ($old->getUpdatedBy() ?? $old->getCreatedBy()) === $user)) {
                $skip['in FlyRes schon entschieden (unverändert)'] = ($skip['in FlyRes schon entschieden (unverändert)'] ?? 0) + 1;
                continue;
            }
            // Offener Altflug, den in FlyRes schon jemand bearbeitet hat (geprüft, abgerechnet, Grund …): bleibt, wie er ist
            if ($old && in_array($r['state'], ['offen', 'vorläufig'], true) && ($old->getUpdatedBy() ?? $old->getCreatedBy()) !== $user) {
                $skip['in FlyRes schon bearbeitet (unverändert)'] = ($skip['in FlyRes schon bearbeitet (unverändert)'] ?? 0) + 1;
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
            } elseif ($r['state'] !== 'blockiert') {
                $this->openFlight($cid, $f, $r, $type, $aid, $planes[$aid] ?? ['mtow' => null, 'noise' => null], $ld !== null, $st);
            } elseif ($reason = self::noChargeReason($r, $type->getCode(),
                isset($fiAccounts[$pilot]) || (isset($legacyTeachers[$pilot]) && $instr === null))) {
                $f->setLegacyInvoiceNo(null)->setNoCharge($reason);
                if (!$f->getRemark()) {
                    $f->setRemark('im Altsystem blockiert');
                }
                $st['ohne Rechnung (blockiert, eingeordnet)']++;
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
                $cmpFlights[] = ['flight' => $f, 'r' => $r, 'pos' => $positions[$r['no']], 'fee' => $fee, 'block' => $calc->blockMinutes, 'before' => $calc->minutesBefore];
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
        foreach ($cmp['special'] ?? [] as $list) {
            foreach ($list as [$why, $delta, $ex]) {
                self::collect($cmp['price'], true, count($list) >= self::SPECIAL_MIN
                    ? 'erklärt: Sonderpreis für diesen Piloten (gleicher Preis auf dem Flugzeug, mehrfach)' : $why, $delta, $ex);
            }
        }
        unset($cmp['special']);

        return ['stats' => $st, 'discounts' => ['konten' => count($discounts), 'zeitraeume' => array_sum(array_map('count', $discounts))],
                'feeRules' => self::feeRuleSummary($feeRules), 'skip' => $skip, 'unknown' => $unknown, 'instructors' => $instrReport, 'aliases' => $aliases, 'compare' => $cmp,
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
            $base   = ($c['aircraft']['net'] ?? 0) + ($c['instructor']['net'] ?? 0);   // FlyRes ohne Rabatt
            $why    = self::priceCause($c, $pos, $legacy, $base, $it['flight']->getBlockMinutes(), $kinds[$it['flight']->getFlightTypeId()] ?? 'none');
            $exP = $ex + ['flyres' => $fly, 'legacy' => $legacy,
                'note' => sprintf('%s/Min. gegen %s/Min.', number_format($it['flight']->getBlockMinutes() ? $base / $it['flight']->getBlockMinutes() : 0, 5, ',', ''), number_format($pos['ep'] ?? 0, 5, ',', ''))];
            if (abs($fly - $legacy) > 0.02 && str_starts_with($why, 'Minutenpreis abweichend')) {
                // erst am Ende zuordnen: gleicher Pilot, gleiches Flugzeug, gleicher Altsystem-Preis mehrfach = Sonderpreis
                $key = $it['flight']->getPilotAccountId() . '|' . $it['flight']->getAircraftId() . '|' . number_format((float) ($pos['ep'] ?? 0), 4, '.', '');
                $cmp['special'][$key][] = [$why, $fly - $legacy, $exP];
            } else {
                self::collect($cmp['price'], abs($fly - $legacy) > 0.02, $why, $fly - $legacy, $exP);
            }

            $legFee = round($pos['LD'] ?? 0, 2);
            $flyFee = $it['fee'];
            $whyFee = $flyFee === null ? 'keine Regel in FlyRes' : ($legFee == 0.0
                ? ($r['arr'] === 'EDFV' ? 'Worms: nicht auf der Rechnung (meist bar bezahlt)' : 'im Altsystem keine Landegebühr berechnet')
                : self::feeCause($flyFee, $legFee, (int) $r['landings'], (float) ($pos['LDqty'] ?? 0), $r['arr']));
            self::collect($cmp['fee'], abs(($flyFee ?? 0) - $legFee) > 0.02, $whyFee, ($flyFee ?? 0) - $legFee,
                $ex + ['flyres' => $flyFee, 'legacy' => $legFee, 'arr' => $r['arr'], 'landings' => $r['landings']]);

            $lb = $it['flight']->getBlockMinutes();
            // Weiterflug: das Altsystem rechnete bei einem Abschnitt direkt nach einer Landung keine Rollzeit vor dem Start
            $whyBlock = $it['block'] - $lb === $it['before'] && $it['before'] > 0
                ? 'erklärt: Weiterflug – Altsystem ohne Rollzeit vor dem Start' : sprintf('FlyRes %+d Min.', $it['block'] - $lb);
            self::collect($cmp['block'], $it['block'] !== $lb, $whyBlock, $it['block'] - $lb,
                $ex + ['flyres' => $it['block'], 'legacy' => $lb]);
        }

        return [];
    }

    /**
     * Ursache einer Preisabweichung. „erklärt: …" = bekannte Besonderheit des Altsystems, kein Preisfehler:
     * Flug ohne Berechnung (0 €), Charterflug mit Lehrer (Altsystem: Lehrer 0 €), nur die Minuten von Hand geändert
     * (Minutenpreis gleich), Rabatt anders (damals anderer Satz bzw. auch auf den Lehreranteil; Betrag vor Rabatt gleich).
     */
    private static function priceCause(array $c, array $pos, float $legacy, float $base, int $block, string $kind): string
    {
        $tol = 0.02 + $block * 0.0002;
        if ($legacy == 0.0 && $base > 0) {
            return 'erklärt: im Altsystem ohne Berechnung (0 €)';
        }
        if ($c['missing']) {
            return 'kein Preis in FlyRes';
        }
        // Minutenpreis des Altsystems gegen die FlyRes-Preise des Tages (Flugzeug bzw. Flugzeug + Lehrer)
        $r     = (float) ($pos['discount'] ?? 0);
        $ep    = (float) ($pos['ep'] ?? 0);
        $air   = (float) ($c['aircraft']['perMin'] ?? 0);
        $instr = (float) ($c['instructor']['perMin'] ?? 0);
        if ($ep == 0.0 && (float) ($pos['FT'] ?? 0) > 0) {
            return 'erklärt: Flugzeug im Altsystem 0 €, nur Lehrer berechnet';
        }
        if ($instr > 0 && (float) ($pos['FT'] ?? 0) == 0.0 && abs($ep - $air) < 0.0005) {
            return $kind === 'charter' ? 'erklärt: Charterflug mit Lehrer – Altsystem ohne Lehrerpreis'
                : 'erklärt: Schul-/Soloflug zum Charterpreis (Altsystem ohne Lehreranteil)';
        }
        if ($instr == 0.0 && $ep > $air + 0.3) {
            return 'erklärt: Altsystem berechnete den Schulpreis (Flug ohne Lehrer)';
        }
        $legBase  = $r > 0 && $r < 100 ? $legacy / (1 - $r / 100) : $legacy;
        $minutes  = (int) round((float) ($pos['minutes'] ?? $block));
        if ($minutes !== $block) {
            return $minutes > 0 && $block > 0 && abs($legBase / $minutes - $base / $block) < 0.0005
                ? 'erklärt: nur Minuten von Hand geändert (Minutenpreis gleich)' : 'Minuten von Hand geändert und Preis abweichend';
        }
        if (abs($legBase - $base) <= $tol) {
            $flyPct = (float) ($c['discount']['pct'] ?? 0);

            return abs($flyPct - $r) > 0.001 ? 'erklärt: Einzelrabatt im Altsystem (weicht vom Rabatt-Zeitraum ab)'
                : ($r > 0 ? 'erklärt: Rabatt auch auf den Lehreranteil (Altsystem)' : 'erklärt: Rundung');
        }

        return $r > 0 ? 'Minutenpreis abweichend (mit Rabatt)' : 'Minutenpreis abweichend';
    }

    /**
     * Ursache einer abweichenden Landegebühr: andere Zahl berechneter Landungen (Preis je Landung gleich), sonst
     * Betrag je Landung abweichend – je Platz, damit sich Muster zeigen.
     */
    private static function feeCause(float $fly, float $legacy, int $landings, float $legacyQty, string $arr): string
    {
        if ($legacyQty > 0 && (int) round($legacyQty) !== $landings && $landings > 0
            && abs($fly / $landings - $legacy / $legacyQty) < 0.011) {
            return 'erklärt: andere Zahl Landungen berechnet (Preis je Landung gleich)';
        }

        return "Preis je Landung abweichend ({$arr})";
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

    /**
     * Im Altsystem offener bzw. vorläufig abgerechneter Flug (Martin 2026-12-16): bis 2022 ohne Rechnung (verjährt),
     * 2023–2025 und vorläufige aus 2026 zur Klärung, offene aus 2026 erfasst zur Abrechnung in FlyRes (Landegebühr dann
     * nach FlyRes-Regel, außer das Altsystem hatte schon eine Position).
     */
    private function openFlight(int $cid, Flight $f, array $r, $type, int $aid, array $plane, bool $hasFee, array &$st): void
    {
        $f->setLegacyInvoiceNo(null);
        $note = $r['state'] === 'vorläufig' ? 'im Altsystem vorläufig abgerechnet (Entwurf ' . $r['invoice'] . ')' : 'im Altsystem nie abgerechnet';
        $f->setRemark(mb_substr($f->getRemark() ? $f->getRemark() . ' · ' . $note : $note, 0, 255));
        if ($r['date'] < '2023-01-01') {
            $f->setNoCharge('sonstiges');
            $st['offen: ohne Rechnung (bis 2022)']++;
        } elseif ($r['date'] < '2026-01-01' || $r['state'] === 'vorläufig') {
            $f->setStatus(Flight::STATUS_BLOCKED);
            $st['offen: Klärung']++;
        } else {
            $f->setStatus(Flight::STATUS_CAPTURED);
            $st['offen: erfasst (2026)']++;
            if (!$hasFee) {
                if ($type->isNoLandingFee() || $f->getLandings() === 0) {
                    $f->setLandingFee(null, Flight::FEE_NONE);
                } else {
                    $res = LandingFeeCalculator::calculate($this->data->landingFeeRules($cid, $f->getArrIcao()), FlightTimes::toLocal($f->getLandingUtc()),
                        $type->getRateKind(), $aid, $plane['mtow'], $plane['noise']);
                    $res['rule'] ? $f->setLandingFee(number_format((float) $res['netExact'] * $f->getLandings(), 5, '.', ''), Flight::FEE_RULE, $res['rule']->getId())
                        : $f->setLandingFee(null, Flight::FEE_PENDING);
                }
            }
        }
    }

    /**
     * Einordnung blockierter Altflüge (abgestimmt mit Martin 2026-12-16): bis 2025 Rundflug und „Pilot für 1 Tag" →
     * Gutschein/bar, Werkstattflug → Werkstatt, Bemerkung „ASW…" → Vereinskonto; der Rest bis 2022 → Sonstiges
     * (verjährt). 2026: Rundflüge → Gutschein. Ab 2023 fliegt ein Fluglehrer selbst ($pilotIsFi: FI-Recht, oder früherer
     * Lehrer allein) → Fluglehrerflug. Sonst null (bleibt Klärung).
     */
    private static function noChargeReason(array $r, string $typeCode, bool $pilotIsFi = false): ?string
    {
        $code = strtoupper($typeCode);
        if ($r['date'] >= '2026-01-01') {
            return $code === 'R' ? 'gutschein' : ($pilotIsFi ? 'lehrer' : null);
        }

        return match (true) {
            in_array($code, ['R', 'P'], true)                => 'gutschein',
            $code === 'W'                                     => 'werkstatt',
            (bool) preg_match('/^\s*ASW\b/i', $r['remark'])    => 'verein',
            $r['date'] < '2023-01-01'                         => 'sonstiges',
            $pilotIsFi                                        => 'lehrer',
            default                                           => null,
        };
    }

    /** Liefert die Konten mit Fluglehrer-Recht (ROLE_FI) des Mandanten als Schlüssel. */
    private function fiAccounts(int $cid): array
    {
        return array_flip(array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT af.userid FROM FRes_user2Functions af JOIN FRes_function f ON f.id = af.functionid
              JOIN FRes_accounts a ON a.id = af.userid WHERE a.clientid = ? AND f.role = 'ROLE_FI'", [$cid])));
    }

    // ------------------------------------------------------------------ Rabatt-Geschichte

    /** Ab so vielen Flügen eines Piloten auf einem Flugzeug zum selben abweichenden Preis gilt das als Sonderpreis. */
    private const SPECIAL_MIN = 5;

    /** Bemerkung der aus dem Altsystem abgeleiteten Rabatt-Zeiträume (nur diese ersetzt ein weiterer Lauf). */
    public const DISCOUNT_REMARK = 'aus den Altsystem-Rechnungen ermittelt';

    /**
     * Leitet aus den abgerechneten Altflügen ab: je Kunde die Rabatt-Zeiträume (Rabatt der Flugzeug-Position, Stufen wie
     * bei den Preisen, Einzelfälle zählen nicht; Kunden mit durchgehend gleichem Rabatt wie heute brauchen keinen
     * Eintrag) und die früheren Landegebühr-Regeln (LandingFeeHistory, vor der ersten vorhandenen Regel je Platz).
     *
     * @return array{0: array<int, list<array{from: string, to: string, pct: string}>>, 1: list<array>} Rabatte je Konto, Regeln
     */
    private function histories(int $cid, FlightSource $src, array $customers, array $positions, string $from, array $aircraft, array $types, array $kinds): array
    {
        $items   = [];
        $fees    = new LandingFeeHistory();
        $landing = $src->landingPositions();
        foreach ($src->flights() as $r) {
            $acc = $customers[$r['customer']] ?? null;
            if ($r['state'] !== 'gedruckt' || $r['date'] < $from) {
                continue;
            }
            $pos = $positions[$r['no']] ?? null;
            if ($acc && $pos && ($pos['ep'] ?? 0) > 0) {
                $items[$acc][] = [$r['date'], (string) ($pos['discount'] ?? 0)];
            }
            $aid  = $aircraft[$r['aircraft']] ?? null;
            $type = $types[$r['type']] ?? null;
            $t    = isset($landing[$r['no']]) && $aid && $type ? self::times($r) : null;
            if ($t) {
                foreach ($landing[$r['no']] as $ld) {
                    $fees->add($ld['airport'] ?: $r['arr'], $aid, $kinds[$type->getId()] ?? 'none', FlightTimes::toLocal($t['landing']), $ld['ep']);
                }
            }
        }
        $current = [];
        foreach ($this->em->getConnection()->fetchAllKeyValue('SELECT account_id, discount_pct FROM fres_account_billing WHERE account_id IN ('
            . (implode(',', array_map('intval', array_keys($items))) ?: '0') . ')') as $a => $p) {
            $current[(int) $a] = (float) $p;
        }

        $out = [];
        foreach ($items as $acc => $list) {
            $steps = PriceSteps::derive($list, 2, 2, 0.001);
            if (!$steps || (count($steps) === 1 && abs((float) $steps[0]['price'] - ($current[$acc] ?? 0.0)) < 0.001)) {
                continue;
            }
            $last = max(array_column($list, 0));
            foreach ($steps as $i => $s) {
                $to = isset($steps[$i + 1]) ? (new \DateTimeImmutable($steps[$i + 1]['validFrom']))->modify('-1 day')->format('Y-m-d') : $last;
                $out[$acc][] = ['from' => $i === 0 ? substr($s['validFrom'], 0, 7) . '-01' : $s['validFrom'], 'to' => $to, 'pct' => $s['price']];
            }
        }

        // erste vorhandene (nicht abgeleitete, nicht ersetzte) Regel je Platz: davor wird ergänzt
        $first = $this->em->getConnection()->fetchAllKeyValue('SELECT airport_icao, MIN(valid_from) FROM fres_landing_fee_rule
             WHERE clientid = ? AND superseded_at IS NULL AND (remark IS NULL OR remark <> ?) GROUP BY airport_icao', [$cid, self::DISCOUNT_REMARK]);

        return [$out, $fees->build($first)];
    }

    /** Ersetzt die abgeleiteten Landegebühr-Regeln (Bemerkung DISCOUNT_REMARK); alle anderen Regeln bleiben. */
    private function writeFeeRules(int $cid, array $rules, string $user): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM fres_landing_fee_rule WHERE clientid = ? AND remark = ?', [$cid, self::DISCOUNT_REMARK]);
        foreach ($rules as $r) {
            $this->em->persist((new LandingFeeRule($cid, $r['airport'], new \DateTimeImmutable($r['validFrom']), $r['price']))
                ->setAircraftId($r['aircraftId'])->setRateKind($r['rateKind'])->setWeekdays($r['weekdays'])
                ->setTimeRange(null, $r['timeTo'] ? new \DateTimeImmutable('1970-01-01 ' . $r['timeTo']) : null)
                ->setValidTo($r['validTo'] ? new \DateTimeImmutable($r['validTo']) : null)->setPriceBasis('netto')
                ->setRemark(self::DISCOUNT_REMARK)->touchBy($user));
        }
        $this->em->flush();
    }

    /** Anzahl der abgeleiteten Landegebühr-Regeln je Platz (für den Bericht). */
    private static function feeRuleSummary(array $rules): array
    {
        $out = [];
        foreach ($rules as $r) {
            $out[$r['airport']] = ($out[$r['airport']] ?? 0) + 1;
        }
        arsort($out);

        return $out;
    }

    /** Ersetzt die abgeleiteten Rabatt-Zeiträume (von Hand entstandene bleiben). */
    private function writeDiscounts(int $cid, array $discounts, string $user): void
    {
        $conn = $this->em->getConnection();
        $conn->executeStatement('DELETE FROM fres_account_discount WHERE clientid = ? AND remark = ?', [$cid, self::DISCOUNT_REMARK]);
        foreach ($discounts as $acc => $steps) {
            foreach ($steps as $s) {
                $this->em->persist((new AccountDiscount($cid, $acc, new \DateTimeImmutable($s['from']), new \DateTimeImmutable($s['to']), $s['pct']))
                    ->setRemark(self::DISCOUNT_REMARK)->touchBy($user));
            }
        }
        $this->em->flush();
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

    /**
     * Altsystem-Kundennummer => Konto-ID, ergänzt um zweite Nummern derselben Person (gleicher Name bzw. Kundenvorschlag).
     * Auch für die Belegübernahme genutzt.
     * @param array<string,int> $customerHints Kundennummer => Konto-ID aus dem Kundenvorschlag
     * @return array{0: array<string,int>, 1: int} Zuordnung und Anzahl ergänzter Nummern
     */
    public function customerMap(int $cid, FlightSource $src, array $customerHints): array
    {
        $customers = $this->customerIds($cid);
        $aliases   = self::aliasCustomers($customers, $src->customerNames());
        foreach ($customerHints as $knr => $acc) {
            if (!isset($customers[(string) $knr])) {
                $customers[(string) $knr] = (int) $acc;
                $aliases++;
            }
        }

        return [$customers, $aliases];
    }

    /**
     * Zweite Kundennummern derselben Person aus dem Kundenvorschlag (var/altsystem-import/kunden-<mandant>.json):
     * „alt" mit genau einem Kandidaten-Konto bzw. „archiv", dessen gelöschtes Konto schon eine andere Nummer hat.
     *
     * @return array<string, int> Kundennummer => Konto-ID
     */
    public static function customerHints(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $out = [];
        foreach (json_decode((string) file_get_contents($file), true)['customers'] ?? [] as $c) {
            if ($c['status'] === 'alt' && count($c['kandidaten'] ?? []) === 1 && is_int($c['kandidaten'][0])) {
                $out[(string) $c['knr']] = $c['kandidaten'][0];
            } elseif ($c['status'] === 'archiv' && !empty($c['accountId'])) {
                $out[(string) $c['knr']] = (int) $c['accountId'];
            }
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
              WHERE b.clientid = ? AND b.legacy_customer_number IS NOT NULL', [$cid]) as $r) {
            $out[trim((string) $r['k'])] = (int) $r['a'];
        }

        return $out;
    }

    /**
     * Ergänzt Kundennummern ohne Konto, deren Altsystem-Name genau einer schon zugeordneten Kundennummer gleicht
     * (zweite Kundennummer derselben Person). Liefert die Anzahl ergänzter Nummern.
     */
    private static function aliasCustomers(array &$customers, array $names): int
    {
        $byName = [];
        foreach ($names as $knr => $key) {
            if ($key !== '' && isset($customers[$knr])) {
                $byName[$key][$customers[$knr]] = true;
            }
        }
        $n = 0;
        foreach ($names as $knr => $key) {
            if ($key !== '' && !isset($customers[$knr]) && count($byName[$key] ?? []) === 1) {
                $customers[$knr] = (int) array_key_first($byName[$key]);
                $n++;
            }
        }

        return $n;
    }

    /**
     * Lehrer-Kürzel => Konto-ID: feste Vorgabe (--lehrer=KÜRZEL:KONTO), sonst Kundennummer des Lehrers, sonst Name
     * (siehe nameMatch; gleicher Vorname vor Vorname-Anfang, Fluglehrer bevorzugt, nur eindeutig).
     * Liefert die Zuordnung und eine Liste für den Bericht.
     *
     * @return array{0: array<string,int>, 1: list<array{code: string, name: string, how: string}>}
     */
    private function instructorIds(int $cid, array $legacy, array $customers, array $fixed): array
    {
        $accounts = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            "SELECT a.id, a.lastname, a.firstname, a.is_deleted, MAX(f.role = 'ROLE_FI') AS fi FROM FRes_accounts a
               LEFT JOIN FRes_user2Functions af ON af.userid = a.id LEFT JOIN FRes_function f ON f.id = af.functionid
              WHERE a.clientid = ? GROUP BY a.id, a.lastname, a.firstname, a.is_deleted", [$cid]) as $a) {
            $accounts[] = ['id' => (int) $a['id'], 'fi' => (bool) $a['fi'], 'del' => (bool) $a['is_deleted'], 'last' => self::norm((string) $a['lastname']), 'first' => self::norm((string) $a['firstname'])];
        }
        $map = [];
        $rep = [];
        foreach ($legacy as $code => $l) {
            $name = trim($l['lastname'] . ', ' . $l['firstname'], ', ') . ($l['deleted'] ?? false ? ' (in der Lehrerliste gelöscht)' : '');
            if (isset($fixed[$code]) && is_int($fixed[$code])) {
                $map[$code] = $fixed[$code];
                $rep[] = ['code' => $code, 'name' => $name, 'how' => "fest vorgegeben (Konto #{$fixed[$code]})"];
                continue;
            }
            if ($l['customer'] !== '' && isset($customers[$l['customer']])) {
                $map[$code] = $customers[$l['customer']];
                $rep[] = ['code' => $code, 'name' => $name, 'how' => 'über Kundennummer'];
                continue;
            }
            $last  = self::norm($l['lastname']);
            $first = self::norm($l['firstname']);
            $cands = [];
            foreach ($accounts as $a) {
                // aktive Konten vor gelöschten (frühere Lehrer haben oft nur noch ein gelöschtes Konto)
                $q = self::nameMatch($last, $first, $a['last'], $a['first']) * 2 + ($a['del'] ? 0 : 1);
                if ($q > 1) {
                    $cands[$q][] = $a;
                }
            }
            krsort($cands);
            $best  = $cands ? reset($cands) : [];
            $fi    = array_values(array_filter($best, static fn ($c) => $c['fi']));
            $pick  = count($fi) === 1 ? $fi[0] : (count($best) === 1 ? $best[0] : null);
            if ($pick) {
                $map[$code] = $pick['id'];
                $rep[] = ['code' => $code, 'name' => $name, 'how' => 'über den Namen' . ($pick['fi'] ? ' (Fluglehrer)' : '') . ($pick['del'] ? ' (gelöschtes Konto)' : '')];
            } else {
                $rep[] = ['code' => $code, 'name' => $name, 'how' => count($best) > 1 ? 'nicht eindeutig – ohne Lehrer übernommen' : 'kein Konto gefunden – ohne Lehrer übernommen'];
            }
        }

        // Vorgabe „Kürzel wie anderes Kürzel" (auch für Kürzel, die in der Lehrerliste fehlen, z. B. Tippfehler)
        foreach ($fixed as $code => $target) {
            if (is_string($target)) {
                if (isset($map[$target])) {
                    $map[$code] = $map[$target];
                }
                $rep[] = ['code' => $code, 'name' => "wie {$target}", 'how' => isset($map[$target]) ? 'fest vorgegeben' : "{$target} hat kein Konto – ohne Lehrer"];
            }
        }

        return [$map, $rep];
    }

    /**
     * Güte eines Namensvergleichs (0 = passt nicht): Nachname gleich, als eigenes Wort enthalten („González" in
     * „de San Jose Gonzalez") oder ein Buchstabe Unterschied („Vajsada"/„Vejsada"); Vorname gleich (2) oder einer
     * beginnt mit dem anderen (1, „Hans"/„Hans-Joachim").
     */
    private static function nameMatch(string $last, string $first, string $accLast, string $accFirst): int
    {
        if ($last === '' || $first === '' || $accLast === '' || $accFirst === '') {
            return 0;
        }
        $lastOk = $last === $accLast || str_contains(" {$accLast} ", " {$last} ")
            || (strlen($last) >= 6 && levenshtein($last, $accLast) <= 1);
        if (!$lastOk) {
            return 0;
        }

        return $first === $accFirst ? 2 : (str_starts_with($accFirst, $first) || str_starts_with($first, $accFirst) ? 1 : 0);
    }

    /** Vergleichsform eines Namens: klein, Akzente/Umlaute aufgelöst, Bindestriche als Leerzeichen, nur Buchstaben. */
    private static function norm(string $s): string
    {
        $s = strtr(mb_strtolower(trim($s)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $s = class_exists(\Transliterator::class) ? (string) \Transliterator::create('Latin-ASCII')->transliterate($s) : $s;

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z ]/', '', str_replace('-', ' ', $s))));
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
