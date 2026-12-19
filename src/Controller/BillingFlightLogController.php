<?php

namespace App\Controller;

use App\Billing\FlightChecks;
use App\Billing\FlightCost;
use App\Billing\FlightLog;
use App\Entity\Billing\Flight;
use App\Billing\MasterData;
use App\Security\Voter\BillingVoter;
use App\Service\OpenTabs;
use App\Service\AuditLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Flugbuch (Stufe 2b/2c): Arbeitsliste je Flugzeug und Monat, Monatsprüfung und Flugliste mit Filtern. Die Buchhaltung trägt die Bordbuch-Zeiten
 * (UTC) ein; Blockzeit, Lehrerminuten und Landegebühr rechnet FlyRes. Recht: BILLING. Speichern ist POST (CSRF-Schutz
 * über CsrfOriginSubscriber) und speichert alle Zeilen gemeinsam oder – bei Fehlern – gar nichts.
 */
final class BillingFlightLogController extends AbstractController
{
    /** Bekommt Arbeitsliste, Stammdaten, Audit-Log und Rechteprüfung. */
    public function __construct(
        private readonly FlightLog $log,
        private readonly MasterData $data,
        private readonly AuditLogger $audit,
        private readonly BillingVoter $voter,
        private readonly FlightChecks $checks,
        private readonly FlightCost $cost,
        private readonly OpenTabs $tabs,
    ) {
    }

    /** Zeigt die Arbeitsliste (GET ?flugzeug=<id>&monat=JJJJ-MM). */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);

        return $this->render_($request->query->all());
    }

    /** Speichert alle Zeilen der Arbeitsliste und die „kein Flug"-Vermerke (POST). */
    public function save(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $post  = $request->request->all();
        $cid   = $this->clientid();
        $plane = $this->data->findAircraft($cid, (int) ($post['flugzeug'] ?? 0));
        $month = (string) ($post['monat'] ?? '');
        if (!$plane) {
            return $this->redirectToRoute('modern_flightlog');
        }
        $rows = array_values(array_filter((array) ($post['rows'] ?? []), 'is_array'));
        $res  = $this->log->save($cid, $plane, $rows, (array) ($post['noflight'] ?? []), $this->username(), $this->userId(),
            \DateTimeImmutable::createFromFormat('!Y-m', $month) ?: null);

        if ($res['errors'] || $res['general']) {
            foreach ($res['errors'] as $i => $e) {
                $rows[$i]['err'] = $e;
            }
            $n = count($res['errors']);

            return $this->render_(['flugzeug' => $plane->getId(), 'monat' => $month], $rows, (array) ($post['noflight'] ?? []), array_merge(
                $n ? [sprintf('%d %s nicht in Ordnung – nichts gespeichert. Bitte prüfe die markierten Zeilen.', $n, $n === 1 ? 'Zeile ist' : 'Zeilen sind')] : [],
                $res['general'],
            ));
        }

        $this->audit->log('billing.flights.save', ['aircraft' => $plane->getId(), 'month' => $month,
            'saved' => $res['saved'], 'deleted' => $res['deleted'], 'no_flight' => $res['noFlight'], 'reopened' => $res['reopened']]);
        $this->addFlash('billing', sprintf('Gespeichert: %d %s%s%s.', $res['saved'], $res['saved'] === 1 ? 'Flug' : 'Flüge',
            $res['deleted'] ? sprintf(', %d gelöscht', $res['deleted']) : '',
            $res['noFlight'] ? sprintf(', %d × „kein Flug" geändert', $res['noFlight']) : ''));
        if ($res['reopened']) {
            $this->addFlash('billing', sprintf('%d geprüfte%s geändert – %s wieder auf „erfasst“ und %s neu geprüft werden.',
                $res['reopened'], $res['reopened'] === 1 ? 'r Flug wurde' : ' Flüge wurden', $res['reopened'] === 1 ? 'er steht' : 'sie stehen',
                $res['reopened'] === 1 ? 'muss' : 'müssen'));
        }

        return $this->redirectToRoute('modern_flightlog', ['flugzeug' => $plane->getId(), 'monat' => $month]);
    }

    /** Monat prüfen bzw. Prüfung aufheben (POST, Feld „aktion" = pruefen|aufheben). */
    public function check(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid   = $this->clientid();
        $plane = $this->data->findAircraft($cid, (int) $request->request->get('flugzeug'));
        $mon   = (string) $request->request->get('monat');
        $month = \DateTimeImmutable::createFromFormat('!Y-m', $mon);
        if (!$plane || !$month || !$this->voter->isEnabled($cid)) {
            return $this->redirectToRoute('modern_flightlog');
        }
        $back = $this->redirectToRoute('modern_flightlog', ['flugzeug' => $plane->getId(), 'monat' => $mon]);

        if ($request->request->get('aktion') === 'aufheben') {
            $n = $this->log->reopenMonth($cid, $plane, $month, $this->username());
            $this->audit->log('billing.flights.reopen', ['aircraft' => $plane->getId(), 'month' => $mon, 'flights' => $n]);
            $this->addFlash('billing', sprintf('Prüfung aufgehoben: %d %s wieder bearbeitbar.', $n, $n === 1 ? 'Flug ist' : 'Flüge sind'));

            return $back;
        }

        $res = $this->log->checkMonth($cid, $plane, $month, $this->username());
        if ($res['open'] > 0) {
            $this->addFlash('billing_error', sprintf('Noch %d %s offen – trag die Flüge ein oder markiere sie als „nicht geflogen“, dann kannst du den Monat prüfen.',
                $res['open'], $res['open'] === 1 ? 'Reservierung ist' : 'Reservierungen sind'));

            return $back;
        }
        $this->audit->log('billing.flights.check', ['aircraft' => $plane->getId(), 'month' => $mon] + $res);
        $this->addFlash('billing', sprintf('%s %s ist geprüft: %d %s%s%s.', $plane->getKennung(), BillingMonthController::monthName($month),
            $res['checked'], $res['checked'] === 1 ? 'Flug' : 'Flüge',
            $res['pendingFee'] ? sprintf(', %d ohne Landegebühr (kommt in Schritt 2)', $res['pendingFee']) : '',
            $res['hold'] ? sprintf(', %d zur Klärung zurückgehalten', $res['hold']) : ''));

        // zurück zur Monatsabrechnung, und zwar zum Schritt, der dran ist: solange Flugzeuge offen sind Schritt 1 –
        // dort sucht sich das Team das nächste Flugzeug aus
        return $this->redirectToRoute('modern_month', ['monat' => $mon]);
    }

    /** Flugliste mit Filtern (GET ?monat=&flugzeug=&status=&hinweise=1&q=): Übersicht je Flugzeug und alle Flüge des Monats. */
    public function flights(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid      = $this->clientid();
        $q        = $request->query;
        $month    = \DateTimeImmutable::createFromFormat('!Y-m', (string) $q->get('monat')) ?: new \DateTimeImmutable('first day of this month 00:00');
        $aircraft = $this->data->aircraft($cid);
        $planeId  = (int) $q->get('flugzeug');
        $status   = in_array($q->get('status'), Flight::STATUSES, true) ? (string) $q->get('status') : '';
        $onlyWarn = (bool) $q->get('hinweise');
        $search   = trim((string) $q->get('q'));
        $types    = $this->log->typesById($cid);
        $accounts = $this->log->accounts($cid);

        // eigener Reiter „Flugliste · Monat“, mit × schließbar wie Bordbücher und Plätze
        $listKey = BillingMonthController::tabKey('L', '', $month);
        $this->tabs->touch('monat', $listKey, 'Flugliste · ' . BillingMonthController::monthName($month), $this->generateUrl('modern_flights', ['monat' => $month->format('Y-m')]));

        $all = [];
        foreach ($aircraft as $a) {
            foreach ($this->log->monthFlights($cid, (int) $a->getId(), $month) as $f) {
                $all[] = $f;
            }
        }
        $warn  = $this->checks->warnings($cid, $all, FlightLog::typeKinds($types));
        $costs = $this->cost->forFlights($cid, $all, FlightLog::typeKinds($types));

        // Übersicht je Flugzeug (immer über alle Flüge des Monats)
        $open    = $this->log->openBookingsByAircraft($cid, $month);
        $summary = [];
        foreach ($aircraft as $a) {
            $summary[(int) $a->getId()] = ['plane' => $a, 'open' => $open[(int) $a->getId()] ?? 0, 'flights' => 0, 'block' => 0,
                Flight::STATUS_CAPTURED => 0, Flight::STATUS_CHECKED => 0, Flight::STATUS_BLOCKED => 0, Flight::STATUS_BILLED => 0, Flight::STATUS_NO_CHARGE => 0,
                'pendingFee' => 0, 'warn' => 0, 'gross' => 0.0];
        }
        foreach ($all as $f) {
            $sm = &$summary[$f->getAircraftId()];
            $sm['flights']++;
            $sm['block'] += $f->getBlockMinutes();
            $sm[$f->getStatus()]++;
            $sm['pendingFee'] += $f->getLandingFeeState() === Flight::FEE_PENDING ? 1 : 0;
            $sm['warn'] += isset($warn[(int) $f->getId()]) ? 1 : 0;
            $sm['gross'] += $f->getStatus() === Flight::STATUS_NO_CHARGE ? 0 : ($costs[(int) $f->getId()]['gross'] ?? 0);
            unset($sm);
        }
        $summary = array_filter($summary, static fn ($sm) => $sm['flights'] || $sm['open']);

        // Gefilterte Liste
        $needle = mb_strtolower($search);
        $list   = array_values(array_filter($all, static function (Flight $f) use ($planeId, $status, $onlyWarn, $warn, $needle, $accounts) {
            if (($planeId && $f->getAircraftId() !== $planeId) || ($status && $f->getStatus() !== $status) || ($onlyWarn && !isset($warn[(int) $f->getId()]))) {
                return false;
            }
            if ($needle === '') {
                return true;
            }
            $hay = mb_strtolower(($accounts[$f->getPilotAccountId()] ?? '') . ' ' . ($accounts[$f->getInstructorAccountId() ?? 0] ?? '')
                . ' ' . $f->getDepIcao() . ' ' . $f->getArrIcao() . ' ' . $f->getRemark());

            return str_contains($hay, $needle);
        }));
        usort($list, static fn (Flight $a, Flight $b) => $a->getTakeoffUtc() <=> $b->getTakeoffUtc());

        $planes = [];
        foreach ($aircraft as $a) {
            $planes[(int) $a->getId()] = $a->getKennung();
        }

        return $this->render('modern/billing/flights.html.twig', [
            'listKey' => $listKey, 'enabled' => $this->voter->isEnabled($cid), 'month' => $month, 'prev' => $month->modify('-1 month'), 'next' => $month->modify('+1 month'),
            'aircraft' => $aircraft, 'planes' => $planes, 'planeId' => $planeId, 'status' => $status, 'onlyWarn' => $onlyWarn, 'search' => $search, 'noChargeReasons' => Flight::NO_CHARGE_REASONS,
            'summary' => $summary, 'list' => $list, 'warn' => $warn, 'types' => $types, 'accounts' => $accounts,
            'costs' => $costs, 'costText' => array_map(FlightCost::describe(...), $costs),
            'sum' => self::sumCosts($list, $costs),
            'sumBlock' => array_sum(array_map(static fn (Flight $f) => $f->getBlockMinutes(), $list)),
        ]);
    }

    /** Summen der Kostenvorschau (Flugzeug inkl. Rabatt, Lehrer, Landegebühr, netto, brutto) über die gelisteten Flüge. */
    private static function sumCosts(array $list, array $costs): array
    {
        $sum = ['aircraft' => 0.0, 'instructor' => 0.0, 'fee' => 0.0, 'net' => 0.0, 'gross' => 0.0];
        foreach ($list as $f) {
            $c = $costs[(int) $f->getId()] ?? null;
            if (!$c || $f->getStatus() === Flight::STATUS_NO_CHARGE) {   // „ohne Rechnung" zählt nicht in die Summe
                continue;
            }
            $sum['aircraft']   += ($c['aircraft']['net'] ?? 0) + ($c['discount']['aircraft'] ?? 0);
            $sum['instructor'] += ($c['instructor']['net'] ?? 0) + ($c['discount']['instructor'] ?? 0);
            $sum['fee']        += $c['fee']['net'] ?? 0;
            $sum['net']        += $c['net'];
            $sum['gross']      += $c['gross'];
        }

        return $sum;
    }

    /**
     * Baut die Seite. Nach einem fehlgeschlagenen Speichern ersetzen die eingegebenen Zeilen ($posted) die geladenen,
     * damit nichts neu getippt werden muss.
     */
    private function render_(array $query, ?array $posted = null, array $postedNoFlight = [], array $errors = []): Response
    {
        $cid      = $this->clientid();
        $aircraft = $this->data->aircraft($cid);
        $plane    = $this->data->findAircraft($cid, (int) ($query['flugzeug'] ?? 0)) ?? ($aircraft[0] ?? null);
        $month    = \DateTimeImmutable::createFromFormat('!Y-m', (string) ($query['monat'] ?? '')) ?: new \DateTimeImmutable('first day of this month 00:00');
        $items    = $plane ? $this->log->month($cid, $plane, $month) : [];

        $flights = 0;
        $block   = 0;
        $open    = 0;
        $booked  = 0;
        $count   = ['erfasst' => 0, 'geprueft' => 0, 'gesperrt' => 0, 'abgerechnet' => 0, 'ohnerechnung' => 0, 'warn' => 0, 'pendingFee' => 0];
        foreach ($items as $it) {
            $booked += $it['booking'] ? 1 : 0;
            foreach ($it['rows'] as $r) {
                if (($r['id'] ?? '') !== '') {
                    $flights++;
                    $block += (int) ($r['block'] ?? 0);
                    $count[$r['status']] = ($count[$r['status']] ?? 0) + 1;
                    $count['warn'] += $r['warn'] ? 1 : 0;
                    $count['pendingFee'] += ($r['feeState'] ?? '') === Flight::FEE_PENDING ? 1 : 0;
                }
            }
            if ($it['booking'] && !$it['noFlight'] && !array_filter($it['rows'], static fn ($r) => ($r['id'] ?? '') !== '')) {
                $open++;
            }
        }

        // Nach einem fehlgeschlagenen Speichern die Eingaben zeigen (Zählung oben bleibt der gespeicherte Stand)
        if ($posted !== null) {
            $items = self::mergePosted($items, $posted, $postedNoFlight);
        }

        $accounts = $this->log->accounts($cid);
        $tabKey   = null;
        if ($plane) {   // Bordbuch als Reiter der Monatsabrechnung merken
            $tabKey = BillingMonthController::tabKey('F', (int) $plane->getId(), $month);
            $this->tabs->touch('monat', $tabKey, $plane->getKennung() . ' · ' . BillingMonthController::monthName($month),
                $this->generateUrl('modern_flightlog', ['flugzeug' => $plane->getId(), 'monat' => $month->format('Y-m')]));
        }

        return $this->render('modern/billing/flightlog.html.twig', [
            'tabKey'    => $tabKey,
            'enabled'   => $this->voter->isEnabled($cid),
            'aircraft'  => $aircraft,
            'plane'     => $plane,
            'month'     => $month,
            'prev'      => $month->modify('-1 month'),
            'next'      => $month->modify('+1 month'),
            'items'     => $items,
            'types'     => $types = $this->log->typesById($cid),
            'looseType' => FlightLog::defaultLooseType($types),
            'accounts'  => $accounts,
            'accountList' => array_map(static fn ($id, $n) => [(string) $id, $n], array_keys($accounts), $accounts),
            'instructors' => array_intersect_key($accounts, $this->data->instructors($cid)),
            'errors'    => $errors,
            'stats'     => ['flights' => $flights, 'block' => $block, 'open' => $open, 'bookings' => $booked, 'done' => $booked - $open] + $count,
            'emptyRow'  => FlightLog::emptyRow(),
        ]);
    }

    /** Setzt die eingegebenen Zeilen (mit Fehlertexten) an die Stelle der geladenen; nicht zuordenbare kommen ans Ende. */
    private static function mergePosted(array $items, array $posted, array $noFlight): array
    {
        $byBooking = [];
        $loose     = [];
        foreach ($posted as $r) {
            $r += FlightLog::emptyRow();
            $r['block'] = $r['fee'] = $r['feeState'] = null;
            if ($r['booking'] !== '') {
                $byBooking[$r['booking']][] = $r;
            } else {
                $loose[] = $r;
            }
        }
        $out = [];
        foreach ($items as $it) {
            if ($it['booking']) {
                $bid             = (string) $it['booking']['id'];
                $it['rows']      = $byBooking[$bid] ?? [];
                $it['noFlight']  = trim((string) ($noFlight[$bid] ?? '')) ?: null;
                if (!$it['rows'] && !$it['noFlight']) {
                    $it['rows'] = [$it['proto']];
                }
                unset($byBooking[$bid]);
                $out[] = $it;
            }
        }
        foreach ($loose as $r) {
            $out[] = ['booking' => null, 'noFlight' => null, 'rows' => [$r]];
        }

        return $out;
    }

    /** Liefert die Mandanten-ID des angemeldeten Nutzers. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }

    /** Liefert den Benutzernamen des angemeldeten Nutzers. */
    private function username(): string
    {
        return (string) $this->getUser()->getUsername();
    }

    /** Liefert die Konto-ID des angemeldeten Nutzers. */
    private function userId(): ?int
    {
        return (int) $this->getUser()->getId() ?: null;
    }
}
