<?php

namespace App\Billing;

use App\Entities\Planes;
use App\Entities\SoftDelete;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\PriceGroup;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresAccounts;
use App\Entity\FresAircraft;
use App\Entity\FresFlightpurpose;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NoResultException;

/**
 * Lesezugriff auf die Stammdaten der Abrechnung, immer auf einen Mandanten beschraenkt.
 * Alle find*-Methoden liefern nur Eintraege des uebergebenen Mandanten (sonst null).
 */
final class MasterData
{
    /** Bekommt den Datenbankzugriff. */
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** Liefert die Abrechnungs-Einstellungen des Mandanten; gibt es noch keine, eine neue (nicht gespeicherte). */
    public function settings(int $clientid): ClientBilling
    {
        return $this->em->find(ClientBilling::class, $clientid) ?? new ClientBilling($clientid);
    }

    /** @return list<PriceGroup> alle Preisgruppen des Mandanten, sortiert nach Sortierung und Name */
    public function priceGroups(int $clientid, bool $onlyActive = false): array
    {
        $crit = ['clientid' => $clientid] + ($onlyActive ? ['active' => true] : []);

        return $this->em->getRepository(PriceGroup::class)->findBy($crit, ['sort' => 'ASC', 'name' => 'ASC']);
    }

    /** Liefert eine Preisgruppe des Mandanten oder null. */
    public function findPriceGroup(int $clientid, int $id): ?PriceGroup
    {
        return $this->em->getRepository(PriceGroup::class)->findOneBy(['id' => $id, 'clientid' => $clientid]);
    }

    /** @return list<FlightType> alle Flugarten des Mandanten, sortiert */
    public function flightTypes(int $clientid): array
    {
        return $this->em->getRepository(FlightType::class)->findBy(['clientid' => $clientid], ['sort' => 'ASC', 'code' => 'ASC']);
    }

    /** Liefert eine Flugart des Mandanten oder null. */
    public function findFlightType(int $clientid, int $id): ?FlightType
    {
        return $this->em->getRepository(FlightType::class)->findOneBy(['id' => $id, 'clientid' => $clientid]);
    }

    /** Liefert, ob das Kuerzel einer Flugart im Mandanten schon vergeben ist (ausser fuer $exceptId). */
    public function flightTypeCodeTaken(int $clientid, string $code, ?int $exceptId): bool
    {
        $t = $this->em->getRepository(FlightType::class)->findOneBy(['clientid' => $clientid, 'code' => strtoupper($code)]);

        return $t !== null && $t->getId() !== $exceptId;
    }

    /** Liefert, ob der Name einer Preisgruppe im Mandanten schon vergeben ist (ausser fuer $exceptId). */
    public function priceGroupNameTaken(int $clientid, string $name, ?int $exceptId): bool
    {
        $g = $this->em->getRepository(PriceGroup::class)->findOneBy(['clientid' => $clientid, 'name' => $name]);

        return $g !== null && $g->getId() !== $exceptId;
    }

    /** @return array<int, string> Flugzwecke der Reservierung: ID => Name (gibt es mandantenuebergreifend) */
    public function flightPurposes(): array
    {
        $out = [];
        foreach ($this->em->getRepository(FresFlightpurpose::class)->findBy([], ['flightpurpose' => 'ASC']) as $p) {
            $out[$p->getId()] = (string) $p->getFlightpurpose();
        }

        return $out;
    }

    /** @return list<FresAircraft> aktive Flugzeuge des Mandanten, sortiert nach Kennung */
    public function aircraft(int $clientid): array
    {
        $list = Planes::GetAllPlanesAsObject($this->em, $clientid);
        usort($list, static fn ($a, $b) => strcmp((string) $a->getKennung(), (string) $b->getKennung()));

        return $list;
    }

    /** Liefert ein Flugzeug des Mandanten (auch inaktiv, nicht geloescht) oder null. */
    public function findAircraft(int $clientid, int $id): ?FresAircraft
    {
        if ($id <= 0) {
            return null;
        }
        try {
            return Planes::GetPlaneObject($this->em, $clientid, $id, true);
        } catch (NoResultException) {
            return null;   // anderer Mandant, geloescht oder nicht vorhanden
        }
    }

    /** @return list<AircraftRate> alle Flugzeugpreise des Mandanten */
    public function aircraftRates(int $clientid): array
    {
        return $this->em->getRepository(AircraftRate::class)->findBy(['clientid' => $clientid]);
    }

    /** Liefert einen Flugzeugpreis des Mandanten oder null. */
    public function findAircraftRate(int $clientid, int $id): ?AircraftRate
    {
        return $this->em->getRepository(AircraftRate::class)->findOneBy(['id' => $id, 'clientid' => $clientid]);
    }

    /** Liefert, ob es fuer Flugzeug, Preisart, Preisgruppe und Datum schon einen Preis gibt. */
    public function aircraftRateExists(int $clientid, int $aircraftId, string $kind, ?PriceGroup $group, \DateTimeImmutable $from): bool
    {
        return $this->em->getRepository(AircraftRate::class)->findOneBy([
            'clientid' => $clientid, 'aircraftId' => $aircraftId, 'rateKind' => $kind,
            'priceGroup' => $group, 'validFrom' => $from,
        ]) !== null;
    }

    /** @return array<int, string> Fluglehrer des Mandanten: Konto-ID => "Vorname Name" */
    public function instructors(int $clientid): array
    {
        $out = [];
        $qb  = $this->em->createQueryBuilder()
            ->select('a')->from(FresAccounts::class, 'a')->innerJoin('a.function', 'f')
            ->where('a.clientid = :c')->andWhere("f.role = 'ROLE_FI'")->andWhere(SoftDelete::notDeleted('a'))
            ->orderBy('a.lastname')->addOrderBy('a.firstname')->setParameter('c', $clientid);
        foreach ($qb->getQuery()->getResult() as $a) {
            $out[$a->getId()] = trim($a->getFirstname() . ' ' . $a->getLastname());
        }

        return $out;
    }

    /** @return list<InstructorRate> alle Lehrerpreise des Mandanten */
    public function instructorRates(int $clientid): array
    {
        return $this->em->getRepository(InstructorRate::class)->findBy(['clientid' => $clientid]);
    }

    /** Liefert einen Lehrerpreis des Mandanten oder null. */
    public function findInstructorRate(int $clientid, int $id): ?InstructorRate
    {
        return $this->em->getRepository(InstructorRate::class)->findOneBy(['id' => $id, 'clientid' => $clientid]);
    }

    /** Liefert, ob es fuer Lehrer (null = alle) und Datum schon einen Lehrerpreis gibt. */
    public function instructorRateExists(int $clientid, ?int $instructorId, \DateTimeImmutable $from): bool
    {
        return $this->em->getRepository(InstructorRate::class)->findOneBy([
            'clientid' => $clientid, 'instructorAccountId' => $instructorId, 'validFrom' => $from,
        ]) !== null;
    }

    /** @return list<TaxiRule> alle Rollzeit-Regeln des Mandanten */
    public function taxiRules(int $clientid): array
    {
        return $this->em->getRepository(TaxiRule::class)->findBy(['clientid' => $clientid]);
    }

    /** Liefert eine Rollzeit-Regel des Mandanten oder null. */
    public function findTaxiRule(int $clientid, int $id): ?TaxiRule
    {
        return $this->em->getRepository(TaxiRule::class)->findOneBy(['id' => $id, 'clientid' => $clientid]);
    }

    /** Liefert, ob es fuer Datum, Platz und Flugzeug schon eine Rollzeit-Regel gibt. */
    public function taxiRuleExists(int $clientid, \DateTimeImmutable $from, ?string $icao, ?int $aircraftId): bool
    {
        return $this->em->getRepository(TaxiRule::class)->findOneBy([
            'clientid' => $clientid, 'validFrom' => $from, 'airportIcao' => $icao, 'aircraftId' => $aircraftId,
        ]) !== null;
    }
}
