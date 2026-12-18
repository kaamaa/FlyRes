<?php

namespace App\Billing;

use App\Entities\SoftDelete;
use App\Entity\Billing\Flight;
use App\Entity\Billing\FlightType;
use App\Entity\FresAccounts;
use App\Entity\FresAircraft;
use App\Entity\FresBooking;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Flugbuch-Arbeitsliste (Stufe 2b, docs/stufe2-flugbuch-plan.md): lädt je Flugzeug und Monat die vergangenen
 * Reservierungen mit ihren Flügen und die Flüge ohne Reservierung als Zeilen, prüft eingegebene Zeilen und
 * speichert sie gemeinsam (alles oder nichts). Zeiten sind UTC aus dem Bordbuch.
 */
final class FlightLog
{
    /** Bekommt Datenbank und Stammdaten-Zugriff. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MasterData $data,
        private readonly FlightChecks $checks,
        private readonly FlightCost $cost,
    ) {
    }

    /**
     * Liefert die Einträge eines Monats in Bordbuch-Reihenfolge: je Reservierung (mit ihren Flügen) bzw. je Flug
     * ohne Reservierung ein Eintrag ['booking' => array|null, 'noFlight' => ?string, 'rows' => list<array>].
     */
    public function month(int $cid, FresAircraft $plane, \DateTimeImmutable $month): array
    {
        [$from, $to] = self::monthRange($month);
        $home     = $this->homeIcao($cid);
        $types    = $this->typesById($cid);
        $bookings = $this->bookings($cid, (int) $plane->getId(), $from, $to);
        $flights  = $this->flights($cid, (int) $plane->getId(), $from, $to, array_keys($bookings));

        $warn      = $this->checks->warnings($cid, $flights, self::typeKinds($types));
        $costs     = $this->cost->forFlights($cid, $flights, self::typeKinds($types));
        $byBooking = [];
        $items     = [];
        foreach ($flights as $f) {
            if ($f->getBookingId() && isset($bookings[$f->getBookingId()])) {
                $byBooking[$f->getBookingId()][] = $f;
            } else {
                $items[] = ['sort' => $f->getTakeoffUtc()->getTimestamp(), 'booking' => null, 'noFlight' => null, 'rows' => [self::rowFromFlight($f, $warn, $costs)]];
            }
        }
        foreach ($bookings as $id => $b) {
            $rows  = array_map(static fn (Flight $f) => self::rowFromFlight($f, $warn, $costs), $byBooking[$id] ?? []);
            $proto = $this->rowFromBooking($b, $home, $types);
            if (!$rows && !$b['noFlight']) {
                $rows[] = $proto;
            }
            $items[] = ['sort' => $b['start']->getTimestamp(), 'booking' => $b, 'noFlight' => $b['noFlight'], 'rows' => $rows, 'proto' => $proto];
        }
        usort($items, static fn ($a, $b) => $a['sort'] <=> $b['sort']);

        // Startplatz neuer Zeilen = Landeplatz des Flugs davor (Bordbuch-Kette)
        $last = $home;
        foreach ($items as &$it) {
            foreach ($it['rows'] as &$r) {
                if ($r['id'] === '' && $r['times'] === '') {
                    $r['dep'] = $last;
                    $r['arr'] = $home ?: $last;
                }
                $last = $r['arr'] ?: $last;
            }
            unset($r);
        }
        unset($it);

        return $items;
    }

    /**
     * Prüft und speichert die Zeilen der Arbeitsliste und die „kein Flug"-Vermerke. Neue Zeilen ohne Start und
     * Landung werden übergangen. Bei Fehlern wird nichts gespeichert.
     *
     * @param list<array<string,string>> $rows     Zeilen wie aus dem Formular
     * @param array<int|string,string>   $noFlight Reservierungs-ID => Grund ('' = offen)
     * @return array{errors: array<int,string>, general: list<string>, saved: int, deleted: int, noFlight: int, reopened: int}
     */
    public function save(int $cid, FresAircraft $plane, array $rows, array $noFlight, string $username, ?int $userId, ?\DateTimeImmutable $month = null): array
    {
        $aid      = (int) $plane->getId();
        $types    = $this->typesById($cid);
        $accounts = $this->accounts($cid);
        $rules    = $this->data->taxiRules($cid);
        $errors   = [];
        $general  = [];
        $plan     = [];          // [index, Flight|null, Daten]
        $deletes  = [];
        $withFlights = [];
        $reopened = 0;

        foreach ($rows as $i => $r) {
            $id  = (int) ($r['id'] ?? 0);
            $old = null;
            if ($id > 0) {
                $old = $this->em->getRepository(Flight::class)->findOneBy(['id' => $id, 'clientid' => $cid, 'aircraftId' => $aid]);
                if (!$old || $old->isDeleted()) {
                    $errors[$i] = 'Dieser Flug existiert nicht mehr – bitte lade die Seite neu.';
                    continue;
                }
                if (!$old->isOpenForCapture()) {
                    continue;   // abgerechnete Flüge und Flüge in einem Rechnungsentwurf stehen nur zur Ansicht da
                }
                if (!empty($r['delete'])) {
                    $deletes[] = $old;
                    $reopened += $old->getStatus() === Flight::STATUS_CHECKED ? 1 : 0;
                    continue;
                }
            }
            $r = self::withTimes($r);
            if (!$old && $r['takeoff'] === '' && $r['landing'] === '') {
                continue;       // vorbelegte, aber nicht ausgefüllte Zeile
            }

            $err = $this->checkRow($cid, $aid, $r, $types, $accounts, $rules, $month);
            if (is_string($err)) {
                $errors[$i] = $err;
                continue;
            }
            // geprüfter Flug: unverändert bleibt er geprüft; geändert geht nur er zurück auf „erfasst" (neu prüfen)
            if ($old && $old->getStatus() === Flight::STATUS_CHECKED) {
                if (!self::differs($old, $err)) {
                    continue;
                }
                $reopened++;
            }
            $plan[] = [$i, $old, $err];
            if ($err['booking']) {
                $withFlights[$err['booking']] = true;
            }
        }

        // Überschneidungen mit anderen Flügen desselben Flugzeugs (Tippfehler im Bordbuch)
        $keepIds = array_filter(array_map(static fn ($p) => $p[1]?->getId(), $plan));
        $skipIds = array_merge($keepIds, array_map(static fn (Flight $f) => $f->getId(), $deletes));
        foreach ($plan as [$i, , $d]) {
            foreach ($plan as [$j, , $e]) {
                if ($i < $j && $d['times']->takeoffUtc < $e['times']->landingUtc && $e['times']->takeoffUtc < $d['times']->landingUtc) {
                    $errors[$j] ??= sprintf('Überschneidet sich mit dem Flug %s–%s UTC.', $d['times']->takeoffUtc->format('H:i'), $d['times']->landingUtc->format('H:i'));
                }
            }
            $clash = $this->overlapping($cid, $aid, $d['times']->takeoffUtc, $d['times']->landingUtc, $skipIds);
            if ($clash) {
                $errors[$i] ??= sprintf('Überschneidet sich mit dem gespeicherten Flug am %s, %s–%s UTC.', $clash->getFlightDate()->format('d.m.Y'),
                    $clash->getTakeoffUtc()->format('H:i'), $clash->getLandingUtc()->format('H:i'));
            }
        }

        // Weiterflug ohne Abstellen (wie im Altsystem): derselbe Pilot startet mit demselben Flugzeug spätestens 5 Minuten
        // nach der Landung am selben Platz → keine Rollzeit vor dem Start, nur die Minuten nach der Landung (Martin 2026-12-17)
        foreach ($plan as $k => [, , $d]) {
            if ($this->isContinuation($cid, $aid, $d, $plan, $skipIds)) {
                $t = $d['times'];
                $plan[$k][2]['times'] = FlightTimes::calculate($t->takeoffUtc, $t->landingUtc, $rules, $d['dep'], $aid, true, $d['instructor'] !== null);
            }
        }

        // „Kein Flug" an Reservierungen
        $noFlightChanges = [];
        foreach ($noFlight as $bid => $reason) {
            $bid    = (int) $bid;
            $reason = trim((string) $reason);
            $b      = $this->em->getRepository(FresBooking::class)->findOneBy(['id' => $bid, 'clientid' => $cid, 'aircraftid' => $aid]);
            if (!$b) {
                continue;
            }
            $hasFlights = isset($withFlights[$bid]) || $this->hasFlights($cid, $bid, $skipIds);
            if ($reason !== '' && $hasFlights) {
                $general[] = sprintf('Die Reservierung vom %s hat Flüge – „kein Flug" geht nur ohne Flüge.', $b->getItemstart()->format('d.m.Y H:i'));
                continue;
            }
            $state = $reason === '' ? null : FresBooking::CAPTURE_NO_FLIGHT;
            if ($b->getCaptureState() !== $state || ($state && $b->getCaptureNote() !== $reason)) {
                $noFlightChanges[] = [$b, $state, $reason === '' ? null : mb_substr($reason, 0, 255)];
            }
        }

        if ($errors || $general) {
            ksort($errors);

            return ['errors' => $errors, 'general' => $general, 'saved' => 0, 'deleted' => 0, 'noFlight' => 0, 'reopened' => 0];
        }

        $saved = 0;
        foreach ($plan as [, $old, $d]) {
            $f = $old ?? new Flight($cid, $aid, $d['type']->getId(), $d['pilot'], $d['dep'], $d['arr']);
            $f->setFlightTypeId($d['type']->getId())->setPilotAccountId($d['pilot'])
              ->setDepIcao($d['dep'])->setArrIcao($d['arr'])->setBookingId($d['booking'])
              ->setInvoiceAccountId($d['invoice'])->setInstructorAccountId($d['instructor'])
              ->setLandings($d['landings'])->setRemark($d['remark'])->applyTimes($d['times'])
              ->setStatus($d['hold'] ? Flight::STATUS_BLOCKED : Flight::STATUS_CAPTURED);
            if ($d['noCharge']) {
                $f->setNoCharge($d['noCharge']);
            }
            $this->applyLandingFee($cid, $plane, $f, $d['type']);
            $f->touchBy($username);
            $this->em->persist($f);
            $saved++;
        }
        foreach ($deletes as $f) {
            $f->markDeleted($userId);
            $f->touchBy($username);
        }
        foreach ($noFlightChanges as [$b, $state, $note]) {
            $b->setCapture($state, $note);
        }
        $this->em->flush();

        return ['errors' => [], 'general' => [], 'saved' => $saved, 'deleted' => count($deletes), 'noFlight' => count($noFlightChanges), 'reopened' => $reopened];
    }

    /** Prüft, ob die Formularwerte einer Zeile vom gespeicherten Flug abweichen (Zeiten, Plätze, Personen, Flugart, Bemerkung …). */
    private static function differs(Flight $f, array $d): bool
    {
        return [$d['type']->getId(), $d['pilot'], $d['instructor'], $d['invoice'], $d['dep'], $d['arr'], $d['landings'], $d['booking'],
                $d['times']->takeoffUtc->format('Y-m-d H:i'), $d['times']->landingUtc->format('Y-m-d H:i'), $d['remark'], $d['hold'], $d['noCharge']]
            !== [$f->getFlightTypeId(), $f->getPilotAccountId(), $f->getInstructorAccountId(), $f->getInvoiceAccountId(), $f->getDepIcao(), $f->getArrIcao(),
                $f->getLandings(), $f->getBookingId(), $f->getTakeoffUtc()->format('Y-m-d H:i'), $f->getLandingUtc()->format('Y-m-d H:i'),
                (string) $f->getRemark(), $f->getStatus() === Flight::STATUS_BLOCKED, $f->getNoChargeReason()];
    }

    /** Liefert die Konten des Mandanten (nicht gelöscht) als ID => „Nachname, Vorname" für die Auswahllisten. */
    public function accounts(int $cid): array
    {
        $out = [];
        $qb  = $this->em->createQueryBuilder()->select('a')->from(FresAccounts::class, 'a')
            ->where('a.clientid = :c')->andWhere(SoftDelete::notDeleted('a'))
            ->orderBy('a.lastname')->addOrderBy('a.firstname')->setParameter('c', $cid);
        foreach ($qb->getQuery()->getResult() as $a) {
            $out[(int) $a->getId()] = trim($a->getLastname() . ', ' . $a->getFirstname(), ', ');
        }

        return $out;
    }

    /** Liefert die Flugarten des Mandanten als ID => FlightType. */
    public function typesById(int $cid): array
    {
        $out = [];
        foreach ($this->data->flightTypes($cid) as $t) {
            $out[$t->getId()] = $t;
        }

        return $out;
    }

    /**
     * Teilt die Eingabe im Zeitfeld in Start und Landung: „0910 0958", „09:10-09:58", „0910/0958", „09100958",
     * „910 958". Liefert null, wenn es nicht genau zwei Uhrzeiten sind.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function splitTimes(string $in): ?array
    {
        $in = trim($in);
        if (preg_match('/^(\d{4})(\d{4})$/', $in, $m)) {
            return [$m[1], $m[2]];
        }
        $parts = preg_split('/[\s\-–\/,;]+/u', $in, -1, PREG_SPLIT_NO_EMPTY);

        return count($parts) === 2 ? [$parts[0], $parts[1]] : null;
    }

    /** Übernimmt das Zeitfeld („times") in takeoff/landing; ohne Zeitfeld bleiben die Einzelfelder. */
    private static function withTimes(array $r): array
    {
        if (!array_key_exists('times', $r)) {
            return $r + ['takeoff' => '', 'landing' => ''];
        }
        $t = trim((string) $r['times']);
        if ($t === '') {
            return ['takeoff' => '', 'landing' => ''] + $r;
        }
        [$r['takeoff'], $r['landing']] = self::splitTimes($t) ?? [$t, ''];

        return $r;
    }

    /** Flugart für einen Flug ohne Reservierung: erste aktive Charter-Flugart ohne Lehrer, sonst erste aktive ohne Lehrer. */
    public static function defaultLooseType(array $types): string
    {
        $fallback = '';
        foreach ($types as $t) {
            if (!$t->isActive() || $t->isWithInstructor()) {
                continue;
            }
            if ($t->getRateKind() === 'charter') {
                return (string) $t->getId();
            }
            $fallback = $fallback ?: (string) $t->getId();
        }

        return $fallback;
    }

    /** Liefert ersten und letzten Tag (exklusiv) eines Monats. */
    public static function monthRange(\DateTimeImmutable $month): array
    {
        $from = $month->modify('first day of this month')->setTime(0, 0);

        return [$from, $from->modify('+1 month')];
    }

    /** Leere Zeile für „+ Flug ohne Reservierung" bzw. „+ Abschnitt" (Vorlage für das Formular). */
    public static function emptyRow(string $dep = '', string $date = ''): array
    {
        return ['id' => '', 'booking' => '', 'date' => $date, 'times' => '', 'takeoff' => '', 'landing' => '', 'dep' => $dep, 'arr' => $dep,
                'landings' => '1', 'type' => '', 'pilot' => '', 'instructor' => '', 'invoice' => '', 'continued' => '',
                'remark' => '', 'delete' => '', 'block' => null, 'fee' => null, 'feeState' => null, 'locked' => false,
                'status' => '', 'hold' => '', 'noCharge' => '', 'warn' => [], 'cost' => null, 'costText' => ''];
    }

    /** Liefert Flugart-ID => Preisart (school/charter/none) für die Preisprüfung. */
    public static function typeKinds(array $types): array
    {
        return array_map(static fn (FlightType $t) => $t->getRateKind(), $types);
    }

    /**
     * Monat prüfen: setzt alle erfassten Flüge des Flugzeugs im Monat auf „geprüft" – außer solchen mit ausstehender
     * Landegebühr (die bleiben erfasst) und denen zur Klärung. Geht nur, wenn keine Reservierung mehr offen ist.
     *
     * @return array{open: int, checked: int, pendingFee: int, hold: int}
     */
    public function checkMonth(int $cid, FresAircraft $plane, \DateTimeImmutable $month, string $username): array
    {
        $res = ['open' => $this->openBookings($cid, $plane, $month), 'checked' => 0, 'pendingFee' => 0, 'hold' => 0];
        if ($res['open'] > 0) {
            return $res;
        }
        foreach ($this->monthFlights($cid, (int) $plane->getId(), $month) as $f) {
            if ($f->getStatus() === Flight::STATUS_BLOCKED) {
                $res['hold']++;
            } elseif ($f->getStatus() === Flight::STATUS_CAPTURED && $f->getLandingFeeState() === Flight::FEE_PENDING) {
                $res['pendingFee']++;
            } elseif ($f->getStatus() === Flight::STATUS_CAPTURED) {
                $f->setStatus(Flight::STATUS_CHECKED)->touchBy($username);
                $res['checked']++;
            }
        }
        $this->em->flush();

        return $res;
    }

    /**
     * Prüfung aufheben: setzt die geprüften (noch nicht abgerechneten) Flüge des Monats zurück auf „erfasst".
     * Flüge in einem Rechnungsentwurf bleiben geprüft – erst den Entwurf löschen.
     */
    public function reopenMonth(int $cid, FresAircraft $plane, \DateTimeImmutable $month, string $username): int
    {
        $n = 0;
        foreach ($this->monthFlights($cid, (int) $plane->getId(), $month) as $f) {
            if ($f->getStatus() === Flight::STATUS_CHECKED && $f->getInvoiceId() === null) {
                $f->setStatus(Flight::STATUS_CAPTURED)->touchBy($username);
                $n++;
            }
        }
        $this->em->flush();

        return $n;
    }

    /** Anzahl der Reservierungen des Monats ohne Flug und ohne „kein Flug"-Vermerk. */
    public function openBookings(int $cid, FresAircraft $plane, \DateTimeImmutable $month): int
    {
        return (int) ($this->openBookingsByAircraft($cid, $month)[(int) $plane->getId()] ?? 0);
    }

    /** Offene Reservierungen (ohne Flug, ohne „kein Flug") des Monats je Flugzeug-ID. */
    public function openBookingsByAircraft(int $cid, \DateTimeImmutable $month): array
    {
        [$from, $to] = self::monthRange($month);
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT b.aircraftID AS a, COUNT(*) AS n FROM FRes_booking b
              WHERE b.clientid = ? AND b.status = '0' AND b.itemstart >= ? AND b.itemstart < ? AND b.itemstart <= ?
                AND (b.capture_state IS NULL OR b.capture_state = '')
                AND NOT EXISTS (SELECT 1 FROM fres_flight f WHERE f.booking_id = b.id AND f.is_deleted = 0)
              GROUP BY b.aircraftID",
            [$cid, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), (new \DateTimeImmutable())->format('Y-m-d H:i:s')],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['a']] = (int) $r['n'];
        }

        return $out;
    }

    /** Gespeicherte Flüge des Flugzeugs mit Flugtag im Monat (ohne gelöschte). */
    public function monthFlights(int $cid, int $aid, \DateTimeImmutable $month): array
    {
        [$from, $to] = self::monthRange($month);

        return $this->em->createQueryBuilder()->select('f')->from(Flight::class, 'f')
            ->where('f.clientid = :c')->andWhere('f.aircraftId = :a')->andWhere('f.isDeleted = false')
            ->andWhere('f.flightDate >= :from')->andWhere('f.flightDate < :to')->orderBy('f.takeoffUtc')
            ->setParameter('c', $cid)->setParameter('a', $aid)
            ->setParameter('from', $from->format('Y-m-d'))->setParameter('to', $to->format('Y-m-d'))
            ->getQuery()->getResult();
    }

    // ------------------------------------------------------------------ intern

    /**
     * Prüft eine Zeile; liefert eine Fehlermeldung oder die geprüften Werte (Flugart, Konten, Plätze, Zeiten).
     *
     * @return string|array<string,mixed>
     */
    private function checkRow(int $cid, int $aid, array $r, array $types, array $accounts, array $rules, ?\DateTimeImmutable $month = null): string|array
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($r['date'] ?? ''), new \DateTimeZone('UTC'));
        if (!$day) {
            return 'Bitte gib das Datum an.';
        }
        if ($day > new \DateTimeImmutable('today', new \DateTimeZone('UTC'))) {
            return sprintf('Das Datum %s liegt in der Zukunft.', $day->format('d.m.Y'));
        }
        if ($month && $day->format('Y-m') !== $month->format('Y-m')) {
            return sprintf('Das Datum %s liegt nicht im angezeigten Monat %s – bitte prüfen oder oben den Monat wechseln.', $day->format('d.m.Y'), $month->format('m/Y'));
        }
        $takeoff = FlightTimes::parseUtc($day, (string) ($r['takeoff'] ?? ''));
        $landing = FlightTimes::parseUtc($day, (string) ($r['landing'] ?? ''));
        if (!$takeoff || !$landing) {
            return 'Bitte gib Start und Landung als Uhrzeiten (UTC) an, z. B. „0905 0950".';
        }
        if ($landing <= $takeoff) {
            $landing = $landing->modify('+1 day');     // über Mitternacht UTC
        }
        if ($landing == $takeoff || ($landing->getTimestamp() - $takeoff->getTimestamp()) > 12 * 3600) {
            return 'Start und Landung passen nicht zusammen – liegt die Landung vor dem Start? (Flüge über 12 Stunden nimmt FlyRes nicht an.)';
        }
        $dep = strtoupper(trim((string) ($r['dep'] ?? '')));
        $arr = strtoupper(trim((string) ($r['arr'] ?? '')));
        if (!preg_match('/^[A-Z0-9]{4}$/', $dep) || !preg_match('/^[A-Z0-9]{4}$/', $arr)) {
            return 'Start- und Landeplatz bitte als ICAO-Kennung mit 4 Zeichen (z. B. EDFV).';
        }
        $type = $types[(int) ($r['type'] ?? 0)] ?? null;
        if (!$type) {
            return 'Bitte wähle die Flugart.';
        }
        $pilot = (int) ($r['pilot'] ?? 0);
        if (!isset($accounts[$pilot])) {
            return 'Bitte wähle den Piloten.';
        }
        $instructor = (int) ($r['instructor'] ?? 0) ?: null;
        $invoice    = (int) ($r['invoice'] ?? 0) ?: null;   // „Rechnung an" ist in der Seite nicht mehr vorgesehen (Pilot zahlt selbst)
        if (($instructor && !isset($accounts[$instructor])) || ($invoice && !isset($accounts[$invoice]))) {
            return 'Lehrer oder „Rechnung an" ist unbekannt.';
        }
        $noCharge = (string) ($r['noCharge'] ?? '');
        if ($noCharge !== '' && !isset(Flight::NO_CHARGE_REASONS[$noCharge])) {
            return 'Unbekannter Grund für „ohne Rechnung".';
        }
        if ($noCharge !== '' && !empty($r['hold'])) {
            return 'Ein Flug ist entweder zur Klärung oder ohne Rechnung – bitte nur eins wählen.';
        }
        if ($noCharge === 'sonstiges' && trim((string) ($r['remark'] ?? '')) === '') {
            return 'Bitte schreib in die Bemerkung, warum der Flug ohne Rechnung bleibt.';
        }
        if (!empty($r['hold']) && trim((string) ($r['remark'] ?? '')) === '') {
            return 'Bitte schreib in die Bemerkung, was geklärt werden muss.';
        }
        if ($type->isWithInstructor() && !$instructor) {
            return sprintf('Die Flugart „%s" ist mit Lehrer – bitte wähle den Lehrer.', $type->getName());
        }
        $landings = trim((string) ($r['landings'] ?? '1'));
        if (!preg_match('/^\d{1,2}$/', $landings)) {
            return 'Landungen bitte als Zahl (0–99).';
        }
        $booking = (int) ($r['booking'] ?? 0) ?: null;
        if ($booking && !$this->em->getRepository(FresBooking::class)->findOneBy(['id' => $booking, 'clientid' => $cid, 'aircraftid' => $aid])) {
            return 'Die Reservierung gehört nicht zu diesem Flugzeug.';
        }

        // zunächst volle Rollzeit; ob es ein Weiterflug ist, entscheidet save() mit Blick auf die anderen Flüge
        $times = FlightTimes::calculate($takeoff, $landing, $rules, $dep, $aid, false, $instructor !== null);

        return ['type' => $type, 'pilot' => $pilot, 'instructor' => $instructor, 'invoice' => $invoice, 'dep' => $dep, 'arr' => $arr,
                'landings' => (int) $landings, 'booking' => $booking, 'times' => $times,
                'remark' => mb_substr(trim((string) ($r['remark'] ?? '')), 0, 255), 'hold' => !empty($r['hold']),
                'noCharge' => $noCharge !== '' ? $noCharge : null];
    }

    /** Höchstens so viele Minuten zwischen Landung und erneutem Start gelten als Weiterflug ohne Abstellen. */
    public const CONTINUE_MAX_MINUTES = 5;

    /**
     * Prüft, ob ein Flug direkt an einen vorherigen anschließt: gleicher Pilot, gleiches Flugzeug, Start am Landeplatz
     * des Vorflugs, höchstens 5 Minuten nach dessen Landung. Vorflug aus derselben Eingabe oder bereits gespeichert.
     * @param list<array{0: int, 1: ?Flight, 2: array}> $plan
     * @param list<int|null> $skipIds Flüge, die gerade geändert oder gelöscht werden (gespeicherter Stand zählt nicht)
     */
    private function isContinuation(int $cid, int $aid, array $d, array $plan, array $skipIds): bool
    {
        $takeoff  = $d['times']->takeoffUtc;
        $earliest = $takeoff->modify('-' . self::CONTINUE_MAX_MINUTES . ' minutes');
        foreach ($plan as [, , $e]) {
            $l = $e['times']->landingUtc;
            if ($e !== $d && $e['pilot'] === $d['pilot'] && $e['arr'] === $d['dep'] && $l >= $earliest && $l <= $takeoff) {
                return true;
            }
        }
        $qb = $this->em->createQueryBuilder()->select('COUNT(f.id)')->from(Flight::class, 'f')
            ->where('f.clientid = :c AND f.aircraftId = :a AND f.pilotAccountId = :p AND f.arrIcao = :dep')
            ->andWhere('f.landingUtc BETWEEN :from AND :to')->andWhere(SoftDelete::notDeleted('f'))
            ->setParameter('c', $cid)->setParameter('a', $aid)->setParameter('p', $d['pilot'])->setParameter('dep', $d['dep'])
            ->setParameter('from', $earliest)->setParameter('to', $takeoff);
        $skip = array_values(array_filter($skipIds));
        if ($skip) {
            $qb->andWhere('f.id NOT IN (:skip)')->setParameter('skip', $skip);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * Landegebühr netto je Landung laut Regel (ohne Rücksicht auf einen von Hand gesetzten Wert) – für den Vergleich
     * in der Rechnungskontrolle. Null = keine passende Regel bzw. Flug ohne Landegebühr.
     */
    public function ruleFeePerLanding(int $cid, Flight $f, ?FlightType $type = null): ?string
    {
        $type ??= $this->typesById($cid)[$f->getFlightTypeId()] ?? null;
        $plane = $this->em->find(FresAircraft::class, $f->getAircraftId());
        if (!$type || !$plane || $type->isNoLandingFee() || $f->getLandings() === 0 || !$this->invoicing($cid, $f->getArrIcao())) {
            return null;
        }
        $res = LandingFeeCalculator::calculate($this->data->landingFeeRules($cid, $f->getArrIcao()), FlightTimes::toLocal($f->getLandingUtc()),
            $type->getRateKind(), (int) $plane->getId(), $plane->getMtowKg(), $plane->getNoiseClass());

        return $res['rule'] ? number_format((float) $res['netExact'], 5, '.', '') : null;
    }

    /** Rechnet die Landegebühr (Regel am Landeplatz zur Ortszeit der Landung × Landungen); manuelle bleiben. */
    private function applyLandingFee(int $cid, FresAircraft $plane, Flight $f, FlightType $type): void
    {
        if ($f->getLandingFeeState() === Flight::FEE_MANUAL) {
            return;
        }
        if ($type->isNoLandingFee() || $f->getLandings() === 0 || !$this->invoicing($cid, $f->getArrIcao())) {
            $f->setLandingFee(null, Flight::FEE_NONE);   // auch: Platz schickt keine Rechnung – der Pilot zahlt vor Ort

            return;
        }
        $res = LandingFeeCalculator::calculate(
            $this->data->landingFeeRules($cid, $f->getArrIcao()),
            FlightTimes::toLocal($f->getLandingUtc()),
            $type->getRateKind(), (int) $plane->getId(), $plane->getMtowKg(), $plane->getNoiseClass(),
        );
        if (!$res['rule']) {
            $f->setLandingFee(null, Flight::FEE_PENDING);

            return;
        }
        $total = number_format((float) $res['netExact'] * $f->getLandings(), 5, '.', '');
        $f->setLandingFee($total, Flight::FEE_RULE, $res['rule']->getId());
    }

    /** Reservierungen des Flugzeugs im Monat (aktiv, schon begonnen) als ID => Daten. */
    private function bookings(int $cid, int $aid, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $now  = new \DateTimeImmutable();
        $sql  = "SELECT b.id, b.itemstart, b.itemstop, COALESCE(b.owner_user_id, b.createdByUserID) AS pilot, b.flightinstructor,
                        b.flightPurposeID, b.description, b.capture_state, b.capture_note, f.kennung AS icao
                 FROM FRes_booking b LEFT JOIN FRes_airfield f ON f.id = b.airfieldID
                 WHERE b.clientid = ? AND b.aircraftID = ? AND b.status = '0' AND b.itemstart >= ? AND b.itemstart < ? AND b.itemstart <= ?
                 ORDER BY b.itemstart";
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative($sql, [$cid, $aid, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')]) as $r) {
            $out[(int) $r['id']] = [
                'id' => (int) $r['id'], 'start' => new \DateTimeImmutable($r['itemstart']), 'end' => new \DateTimeImmutable($r['itemstop']),
                'pilot' => (int) $r['pilot'], 'instructor' => (int) $r['flightinstructor'], 'purpose' => (int) $r['flightPurposeID'],
                'description' => $r['description'], 'icao' => $r['icao'] ? strtoupper($r['icao']) : null,
                'noFlight' => $r['capture_state'] === FresBooking::CAPTURE_NO_FLIGHT ? ($r['capture_note'] ?: 'Sonstiges') : null,
            ];
        }

        return $out;
    }

    /** Flüge des Flugzeugs im Monat (nach Flugtag) und die Flüge der genannten Reservierungen, ohne gelöschte. */
    private function flights(int $cid, int $aid, \DateTimeImmutable $from, \DateTimeImmutable $to, array $bookingIds): array
    {
        $qb = $this->em->createQueryBuilder()->select('f')->from(Flight::class, 'f')
            ->where('f.clientid = :c')->andWhere('f.aircraftId = :a')->andWhere('f.isDeleted = false')
            ->andWhere($bookingIds ? '(f.flightDate >= :from AND f.flightDate < :to) OR f.bookingId IN (:b)' : 'f.flightDate >= :from AND f.flightDate < :to')
            ->orderBy('f.takeoffUtc')
            ->setParameter('c', $cid)->setParameter('a', $aid)->setParameter('from', $from->format('Y-m-d'))->setParameter('to', $to->format('Y-m-d'));
        if ($bookingIds) {
            $qb->setParameter('b', $bookingIds);
        }

        return $qb->getQuery()->getResult();
    }

    /** Erster gespeicherter Flug des Flugzeugs, der sich mit dem Zeitraum überschneidet (außer den genannten IDs). */
    private function overlapping(int $cid, int $aid, \DateTimeImmutable $takeoff, \DateTimeImmutable $landing, array $skipIds): ?Flight
    {
        $qb = $this->em->createQueryBuilder()->select('f')->from(Flight::class, 'f')
            ->where('f.clientid = :c')->andWhere('f.aircraftId = :a')->andWhere('f.isDeleted = false')
            ->andWhere('f.takeoffUtc < :l')->andWhere('f.landingUtc > :t')
            ->setParameter('c', $cid)->setParameter('a', $aid)
            ->setParameter('t', $takeoff->format('Y-m-d H:i:s'))->setParameter('l', $landing->format('Y-m-d H:i:s'))
            ->setMaxResults(1);
        if ($skipIds) {
            $qb->andWhere('f.id NOT IN (:s)')->setParameter('s', array_values($skipIds));
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /** Liefert, ob eine Reservierung gespeicherte Flüge hat (außer den genannten IDs). */
    private function hasFlights(int $cid, int $bookingId, array $skipIds): bool
    {
        $qb = $this->em->createQueryBuilder()->select('COUNT(f.id)')->from(Flight::class, 'f')
            ->where('f.clientid = :c')->andWhere('f.bookingId = :b')->andWhere('f.isDeleted = false')
            ->setParameter('c', $cid)->setParameter('b', $bookingId);
        if ($skipIds) {
            $qb->andWhere('f.id NOT IN (:s)')->setParameter('s', array_values($skipIds));
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /** @var array<int, list<string>|null> Plätze mit Rechnung je Mandant (Zwischenspeicher) */
    private array $invoicingCache = [];

    /** Liefert, ob am Platz Landegebühren berechnet werden (Platz schickt Rechnung; ohne Liste: immer). */
    public function invoicing(int $cid, string $icao): bool
    {
        if (!array_key_exists($cid, $this->invoicingCache)) {
            $this->invoicingCache[$cid] = $this->data->invoicingAirfields($cid);
        }
        $list = $this->invoicingCache[$cid];

        return $list === null || in_array(strtoupper($icao), $list, true);
    }

    /** Heimatplatz = häufigster Flugplatz der Reservierungen des Mandanten (Vorbelegung von Start/Landung). */
    public function homeIcao(int $cid): string
    {
        $icao = $this->em->getConnection()->fetchOne(
            "SELECT f.kennung FROM FRes_booking b JOIN FRes_airfield f ON f.id = b.airfieldID
             WHERE b.clientid = ? AND b.itemstart >= ? GROUP BY f.kennung ORDER BY COUNT(*) DESC LIMIT 1",
            [$cid, (new \DateTimeImmutable('-1 year'))->format('Y-m-d')],
        );

        return $icao ? strtoupper((string) $icao) : '';
    }

    /** Vorbelegte Zeile aus einer Reservierung (Pilot, Lehrer, Flugart aus dem Flugzweck, Tag, Plätze). */
    private function rowFromBooking(array $b, string $home, array $types): array
    {
        $type = null;
        foreach ($types as $t) {
            if ($t->isActive() && $b['purpose'] && $t->getFlightPurposeId() === $b['purpose']) {
                $type = $t;
                break;
            }
        }
        if (!$type) {   // Flugzweck nicht zugeordnet: mit Lehrer → erste Flugart mit Lehrer, sonst erste ohne
            foreach ($types as $t) {
                if ($t->isActive() && $t->isWithInstructor() === ($b['instructor'] > 0)) {
                    $type = $t;
                    break;
                }
            }
        }
        $row = self::emptyRow($home ?: (string) $b['icao'], $b['start']->format('Y-m-d'));
        $row['booking']    = (string) $b['id'];
        $row['pilot']      = $b['pilot'] ? (string) $b['pilot'] : '';
        $row['instructor'] = $b['instructor'] ? (string) $b['instructor'] : '';
        $row['type']       = $type ? (string) $type->getId() : '';

        return $row;
    }

    /** Zeile aus einem gespeicherten Flug (Formularwerte als Text, dazu Blockminuten, Landegebühr, Status und Hinweise). */
    private static function rowFromFlight(Flight $f, array $warn = [], array $costs = []): array
    {
        return ['id' => (string) $f->getId(), 'booking' => (string) ($f->getBookingId() ?? ''),
                'date' => $f->getTakeoffUtc()->format('Y-m-d'),
                'times' => $f->getTakeoffUtc()->format('H:i') . ' ' . $f->getLandingUtc()->format('H:i'),
                'takeoff' => $f->getTakeoffUtc()->format('H:i'),
                'landing' => $f->getLandingUtc()->format('H:i'), 'dep' => $f->getDepIcao(), 'arr' => $f->getArrIcao(),
                'landings' => (string) $f->getLandings(), 'type' => (string) $f->getFlightTypeId(),
                'pilot' => (string) $f->getPilotAccountId(), 'instructor' => (string) ($f->getInstructorAccountId() ?? ''),
                'invoice' => (string) ($f->getInvoiceAccountId() ?? ''), 'continued' => $f->isContinued() ? '1' : '',
                'remark' => (string) $f->getRemark(), 'delete' => '', 'block' => $f->getBlockMinutes(),
                'fee' => $f->getLandingFee(), 'feeState' => $f->getLandingFeeState(), 'locked' => !$f->isOpenForCapture(),
                'status' => $f->getStatus(), 'hold' => $f->getStatus() === Flight::STATUS_BLOCKED ? '1' : '',
                'noCharge' => (string) $f->getNoChargeReason(),
                'warn' => $warn[(int) $f->getId()] ?? [],
                'cost' => $costs[(int) $f->getId()] ?? null,
                'costText' => isset($costs[(int) $f->getId()]) ? FlightCost::describe($costs[(int) $f->getId()]) : ''];
    }
}
