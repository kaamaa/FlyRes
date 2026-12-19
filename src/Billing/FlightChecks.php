<?php

namespace App\Billing;

use App\Entity\Billing\Flight;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hinweise zu gespeicherten Flügen (Stufe 2c): Dinge, die beim Abtippen auffallen sollten, das Speichern aber nicht
 * verhindern – sehr lange Flüge, Flüge außerhalb der Reservierung, Lücken in der Bordbuch-Kette (Startplatz ≠
 * Landeplatz davor), fehlende Flugzeug- oder Lehrerpreise und ein am Flugtag ungültiges Medical bei Flügen ohne Lehrer.
 */
final class FlightChecks
{
    /** Blockzeit, ab der ein Flug als ungewöhnlich lang gilt (Minuten). */
    public const LONG_BLOCK_MINUTES = 360;

    /** Spielraum um die Reservierung, bevor ein Flug als „außerhalb" gilt (Minuten). */
    public const BOOKING_SLACK_MINUTES = 60;

    /** Bekommt die Datenbank. */
    public function __construct(private readonly EntityManagerInterface $em, private readonly FlightCost $cost)
    {
    }

    /**
     * Liefert die Hinweise je Flug-ID. Die Flüge dürfen mehrere Flugzeuge umfassen; für die Kette wird je Flugzeug
     * auch der Flug vor dem ersten der Liste herangezogen.
     *
     * @param list<Flight>            $flights
     * @param array<int, string>      $typeKinds Flugart-ID => Preisart (school/charter/none)
     * @return array<int, list<string>>
     */
    public function warnings(int $cid, array $flights, array $typeKinds): array
    {
        $flights = array_values(array_filter($flights, static fn (Flight $f) => !$f->isDeleted()));
        if (!$flights) {
            return [];
        }
        usort($flights, static fn (Flight $a, Flight $b) => [$a->getAircraftId(), $a->getTakeoffUtc()] <=> [$b->getAircraftId(), $b->getTakeoffUtc()]);

        $bookings  = $this->bookingTimes($cid, array_values(array_unique(array_filter(array_map(static fn (Flight $f) => $f->getBookingId(), $flights)))));
        $costs     = $this->cost->forFlights($cid, $flights, $typeKinds);
        $medicals  = $this->medicals($cid, array_values(array_unique(array_map(static fn (Flight $f) => $f->getPilotAccountId(), $flights))));

        $out  = [];
        $prev = null;
        foreach ($flights as $f) {
            $w = [];
            if ($f->getBlockMinutes() > self::LONG_BLOCK_MINUTES) {
                $w[] = sprintf('Blockzeit %d:%02d h – über 6 Stunden, bitte prüfen.', intdiv($f->getBlockMinutes(), 60), $f->getBlockMinutes() % 60);
            }

            // Kette: Startplatz = Landeplatz des Flugs davor (gleiches Flugzeug)
            if (!$prev || $prev->getAircraftId() !== $f->getAircraftId()) {
                $prev = $this->previousFlight($cid, $f);
            }
            if ($prev && $prev->getArrIcao() !== $f->getDepIcao()) {
                $w[] = sprintf('Start in %s, der Flug davor (%s) landete in %s – fehlt ein Flug?', $f->getDepIcao(),
                    $prev->getTakeoffUtc()->format('d.m. H:i'), $prev->getArrIcao());
            }
            $prev = $f;

            // Außerhalb der Reservierung (mehr als BOOKING_SLACK_MINUTES davor/danach, Ortszeit)
            if ($f->getBookingId() && isset($bookings[$f->getBookingId()])) {
                [$bs, $be] = $bookings[$f->getBookingId()];
                $off = FlightTimes::toLocal($f->getOffblockUtc());
                $on  = FlightTimes::toLocal($f->getOnblockUtc());
                $slack = self::BOOKING_SLACK_MINUTES * 60;
                if ($off->getTimestamp() < $bs->getTimestamp() - $slack || $on->getTimestamp() > $be->getTimestamp() + $slack) {
                    $w[] = sprintf('Außerhalb der Reservierung: Flug %s–%s Ortszeit (Bordbuch in UTC, Ortszeit = UTC %s), reserviert %s %s–%s – richtige Reservierung, richtige Zeiten?',
                        $off->format('H:i'), $on->format('H:i'), $off->format('P') === '+02:00' ? '+2 Std.' : '+1 Std.', $bs->format('d.m.'), $bs->format('H:i'), $be->format('H:i'));
                }
            }

            // Preise am Flugtag (gleiche Regeln wie die Kostenvorschau)
            $inst = $f->getInstructorAccountId();
            foreach ($costs[(int) $f->getId()]['missing'] ?? [] as $m) {
                $w[] = $m;
            }

            // Medical nur bei Flügen ohne Lehrer, und nur wenn für den Piloten überhaupt eins eingetragen ist
            $med = $medicals[$f->getPilotAccountId()] ?? null;
            $day = $f->getFlightDate()->format('Y-m-d');
            if (!$inst && $med !== null && !$med['unlimited'] && ($med['until'] === null || $med['until'] < $day)) {
                $w[] = $med['until']
                    ? sprintf('Medical am Flugtag nicht gültig (lief bis %s).', (new \DateTimeImmutable($med['until']))->format('d.m.Y'))
                    : 'Medical ohne Gültigkeitsdatum eingetragen.';
            }

            if ($w && !in_array($f->getStatus(), [Flight::STATUS_BILLED, Flight::STATUS_NO_CHARGE], true)) {   // abgerechnete Flüge (auch aus dem Altsystem) brauchen keine Hinweise
                $out[(int) $f->getId()] = $w;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ intern

    /** Reservierungsbeginn/-ende (Ortszeit) je Reservierungs-ID. */
    private function bookingTimes(int $cid, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        $rows = $this->em->getConnection()->executeQuery('SELECT id, itemstart, itemstop FROM FRes_booking WHERE clientid = ? AND id IN (?)',
            [$cid, $ids], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER])->fetchAllAssociative();
        foreach ($rows as $r) {
            $out[(int) $r['id']] = [new \DateTimeImmutable($r['itemstart']), new \DateTimeImmutable($r['itemstop'])];
        }

        return $out;
    }

    /**
     * Bestes Medical je Pilot: unbegrenzt gültig oder das späteste Ablaufdatum. Piloten ohne eingetragenes Medical
     * fehlen in der Liste (dann gibt es keinen Hinweis).
     *
     * @return array<int, array{unlimited: bool, until: ?string}>
     */
    private function medicals(int $cid, array $pilots): array
    {
        if (!$pilots) {
            return [];
        }
        $rows = $this->em->getConnection()->executeQuery(
            "SELECT u.accountid, MAX(u.validunlimited) AS unl, MAX(u.validuntil) AS until
               FROM fres_userlicences u JOIN fres_licencetype t ON t.id = u.licenceid
              WHERE u.clientid = ? AND u.accountid IN (?) AND t.categoryname = 'Medical' AND u.status = '0' AND u.is_deleted = 0
              GROUP BY u.accountid",
            [$cid, $pilots], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER])->fetchAllAssociative();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['accountid']] = ['unlimited' => (bool) $r['unl'], 'until' => $r['until'] ? substr((string) $r['until'], 0, 10) : null];
        }

        return $out;
    }

    /** Letzter gespeicherter Flug desselben Flugzeugs vor diesem Flug (für die Kette), sonst null. */
    private function previousFlight(int $cid, Flight $f): ?Flight
    {
        return $this->em->createQueryBuilder()->select('p')->from(Flight::class, 'p')
            ->where('p.clientid = :c')->andWhere('p.aircraftId = :a')->andWhere('p.isDeleted = false')
            ->andWhere('p.takeoffUtc < :t')->orderBy('p.takeoffUtc', 'DESC')->setMaxResults(1)
            ->setParameter('c', $cid)->setParameter('a', $f->getAircraftId())
            ->setParameter('t', $f->getTakeoffUtc()->format('Y-m-d H:i:s'))
            ->getQuery()->getOneOrNullResult();
    }
}
