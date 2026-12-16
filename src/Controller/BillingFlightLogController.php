<?php

namespace App\Controller;

use App\Billing\FlightLog;
use App\Billing\MasterData;
use App\Security\Voter\BillingVoter;
use App\Service\AuditLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Flugbuch (Stufe 2b): Arbeitsliste je Flugzeug und Monat. Die Buchhaltung trägt die Bordbuch-Zeiten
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
            'saved' => $res['saved'], 'deleted' => $res['deleted'], 'no_flight' => $res['noFlight']]);
        $this->addFlash('billing', sprintf('Gespeichert: %d %s%s%s.', $res['saved'], $res['saved'] === 1 ? 'Flug' : 'Flüge',
            $res['deleted'] ? sprintf(', %d gelöscht', $res['deleted']) : '',
            $res['noFlight'] ? sprintf(', %d × „kein Flug" geändert', $res['noFlight']) : ''));

        return $this->redirectToRoute('modern_flightlog', ['flugzeug' => $plane->getId(), 'monat' => $month]);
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
        foreach ($items as $it) {
            $booked += $it['booking'] ? 1 : 0;
            foreach ($it['rows'] as $r) {
                if (($r['id'] ?? '') !== '') {
                    $flights++;
                    $block += (int) ($r['block'] ?? 0);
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

        return $this->render('modern/billing/flightlog.html.twig', [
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
            'reasons'   => FlightLog::NO_FLIGHT_REASONS,
            'errors'    => $errors,
            'stats'     => ['flights' => $flights, 'block' => $block, 'open' => $open, 'bookings' => $booked, 'done' => $booked - $open],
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
