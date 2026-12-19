<?php

namespace App\Billing;

use App\Entities\Planes;
use App\Entities\SoftDelete;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\Article;
use App\Entity\Billing\ArticlePrice;
use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\BillingAirfield;
use App\Entity\Billing\LandingFeeRule;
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

    /**
     * Wie viele Kunden zu jeder Preisgruppe gehören: fest eingetragene, bei „Fluglehrer“ zusätzlich alle als Fluglehrer
     * markierten (nicht gesperrten) Nutzer ohne eigene Gruppe – so rechnet auch FlightCost.
     * @return array<int, int> Gruppen-ID => Anzahl
     */
    public function priceGroupSizes(int $clientid): array
    {
        $conn = $this->em->getConnection();
        $out  = array_map('intval', $conn->fetchAllKeyValue(
            'SELECT price_group_id, COUNT(*) FROM fres_account_billing WHERE clientid = ? AND price_group_id IS NOT NULL GROUP BY price_group_id', [$clientid]));
        $fi = $conn->fetchOne('SELECT id FROM fres_price_group WHERE clientid = ? AND name = ? AND active = 1 ORDER BY id LIMIT 1', [$clientid, PriceGroup::INSTRUCTORS]);
        if ($fi !== false) {
            $out[(int) $fi] = ($out[(int) $fi] ?? 0) + (int) $conn->fetchOne(
                "SELECT COUNT(DISTINCT a.id) FROM FRes_accounts a JOIN FRes_user2Functions uf ON uf.userid = a.id JOIN FRes_function f ON f.id = uf.functionid
                   LEFT JOIN fres_account_billing b ON b.account_id = a.id
                  WHERE a.clientid = ? AND f.role = 'ROLE_FI' AND a.islocked = 0 AND b.price_group_id IS NULL", [$clientid]);
        }

        return $out;
    }

    /** Preisgruppe, die für einen Kunden gilt: eingetragene, sonst „Fluglehrer“, wenn er als Fluglehrer markiert ist (null = keine). */
    public function effectivePriceGroup(int $clientid, int $accountId): ?PriceGroup
    {
        $own = $this->em->getRepository(AccountBilling::class)->findOneBy(['clientid' => $clientid, 'accountId' => $accountId])?->getPriceGroup();
        if ($own) {
            return $own;
        }
        $isFi = (bool) $this->em->getConnection()->fetchOne(
            "SELECT 1 FROM FRes_user2Functions uf JOIN FRes_function f ON f.id = uf.functionid WHERE uf.userid = ? AND f.role = 'ROLE_FI' LIMIT 1", [$accountId]);

        return $isFi ? $this->em->getRepository(PriceGroup::class)->findOneBy(['clientid' => $clientid, 'name' => PriceGroup::INSTRUCTORS, 'active' => true]) : null;
    }

    /**
     * Beendet einen Gruppenpreis (z. B. Fluglehrer) zum Tag $to einschließlich; danach gilt für die Gruppe wieder der Preis für alle.
     * Preise für alle lassen sich nicht beenden (dafür einen neuen Preis anlegen). Liefert Fehlermeldungen (leer = beendet).
     */
    public function endAircraftRate(AircraftRate $rate, ?\DateTimeImmutable $to, string $kennung, ?string $user): array
    {
        if (!$rate->getPriceGroup()) {
            return ['Den Preis für alle kannst du nicht beenden – lege stattdessen einen neuen Preis ab dem gewünschten Tag an.'];
        }
        if (!$to) {
            return ['Bitte gib an, bis wann der Preis gilt.'];
        }
        if ($to < $rate->getValidFrom()) {
            return ['Das Ende darf nicht vor dem Beginn (' . $rate->getValidFrom()->format('d.m.Y') . ') liegen.'];
        }
        // schon abgerechnete Flüge zu diesem Preis dürfen nicht nachträglich herausfallen
        $used = $this->em->getConnection()->fetchOne(
            "SELECT MAX(l.service_date) FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id
              WHERE i.clientid = ? AND i.status <> 'entwurf' AND i.source = 'flyres' AND l.aircraft = ? AND l.service_date >= ?
                AND l.special_rate_id IS NULL AND COALESCE(l.rule_price, l.unit_price) = ?",
            [$rate->getClientid(), $kennung, $rate->getValidFrom()->format('Y-m-d'), $rate->getPricePerMin()]);
        if ($used && $to->format('Y-m-d') < $used) {
            return ['Ein Flug vom ' . (new \DateTimeImmutable($used))->format('d.m.Y') . ' ist schon zu diesem Preis abgerechnet – das Ende muss danach liegen.'];
        }
        $rate->setValidTo($to)->touchBy($user);
        $this->em->flush();

        return [];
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

    /** @return list<string> Kennungen der inaktiven (nicht geloeschten) Flugzeuge des Mandanten */
    public function inactiveAircraftKennungen(int $clientid): array
    {
        return $this->em->createQuery('SELECT b.kennung FROM App\Entity\FresAircraft b WHERE b.clientid = :c AND '
                . SoftDelete::notDeleted('b') . ' AND b.status = :s ORDER BY b.kennung')
            ->setParameters(['c' => $clientid, 's' => Planes::const_inactive])->getSingleColumnResult();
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

    /** Liefert, ob es fuer Lehrer (null = alle), Schüler (null = alle) und Datum schon einen Lehrerpreis gibt. */
    public function instructorRateExists(int $clientid, ?int $instructorId, \DateTimeImmutable $from, ?int $pilotId = null): bool
    {
        return $this->em->getRepository(InstructorRate::class)->findOneBy([
            'clientid' => $clientid, 'instructorAccountId' => $instructorId, 'pilotAccountId' => $pilotId, 'validFrom' => $from,
        ]) !== null;
    }

    /** @return array<int, string> Mögliche Schüler (aktive Konten des Mandanten): Konto-ID => "Name, Vorname" */
    public function students(int $clientid): array
    {
        $out = [];
        $qb  = $this->em->createQueryBuilder()->select('a')->from(FresAccounts::class, 'a')
            ->where('a.clientid = :c')->andWhere(SoftDelete::notDeleted('a'))
            ->orderBy('a.lastname')->addOrderBy('a.firstname')->setParameter('c', $clientid);
        foreach ($qb->getQuery()->getResult() as $a) {
            $out[$a->getId()] = trim($a->getLastname() . ($a->getFirstname() ? ', ' . $a->getFirstname() : ''));
        }

        return $out;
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

    /** @return list<LandingFeeRule> Landegebuehr-Regeln des Mandanten, optional nur fuer einen Platz; sortiert nach Platz und Datum */
    public function landingFeeRules(int $clientid, ?string $icao = null): array
    {
        $crit = ['clientid' => $clientid] + ($icao ? ['airportIcao' => strtoupper($icao)] : []);

        return $this->em->getRepository(LandingFeeRule::class)->findBy($crit, ['airportIcao' => 'ASC', 'validFrom' => 'DESC', 'id' => 'ASC']);
    }

    /** @return list<string> alle Plaetze (ICAO), fuer die der Mandant Landegebuehr-Regeln hat */
    public function landingFeeAirports(int $clientid): array
    {
        return $this->em->createQueryBuilder()
            ->select('DISTINCT r.airportIcao')->from(LandingFeeRule::class, 'r')
            ->where('r.clientid = :c')->setParameter('c', $clientid)
            ->orderBy('r.airportIcao')->getQuery()->getSingleColumnResult();
    }

    /** @return array<string, BillingAirfield> Plätze mit Merker „schickt Rechnung" (ICAO => Platz), nach ICAO sortiert */
    public function billingAirfields(int $clientid): array
    {
        $out = [];
        foreach ($this->em->getRepository(BillingAirfield::class)->findBy(['clientid' => $clientid], ['icao' => 'ASC']) as $a) {
            $out[$a->getIcao()] = $a;
        }

        return $out;
    }

    /**
     * ICAO-Kennungen der Plätze, die eine Rechnung schicken – nur dort berechnet FlyRes Landegebühren.
     * Null, wenn der Mandant keinen Platz eingetragen hat (dann gelten allein die Gebührenregeln).
     * @return list<string>|null
     */
    public function invoicingAirfields(int $clientid): ?array
    {
        $all = $this->billingAirfields($clientid);
        if (!$all) {
            return null;
        }

        return array_values(array_map(static fn (BillingAirfield $a) => $a->getIcao(), array_filter($all, static fn (BillingAirfield $a) => $a->isSendsInvoice())));
    }

    /** Setzt den Merker „schickt Rechnung" für einen Platz (legt ihn bei Bedarf an). */
    public function setAirfieldInvoicing(int $clientid, string $icao, bool $on, string $user): void
    {
        $icao = strtoupper(trim($icao));
        $a = $this->billingAirfields($clientid)[$icao] ?? null;
        if (!$a) {
            $a = new BillingAirfield($clientid, $icao);
            $this->em->persist($a);
        }
        $a->setSendsInvoice($on)->touchBy($user);
        $this->em->flush();
    }

    /** Liefert eine Landegebuehr-Regel des Mandanten oder null. */
    public function findLandingFeeRule(int $clientid, int $id): ?LandingFeeRule
    {
        return $this->em->getRepository(LandingFeeRule::class)->findOneBy(['id' => $id, 'clientid' => $clientid]);
    }

    /** @return list<Article> Artikel des Mandanten, optional gefiltert nach Gruppe, Suchtext (Kuerzel/Name) und aktiv/inaktiv (null = alle) */
    public function articles(int $clientid, ?string $group = null, ?string $search = null, ?bool $active = null): array
    {
        $qb = $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a')
            ->where('a.clientid = :c')->setParameter('c', $clientid)
            ->orderBy('a.groupName')->addOrderBy('a.code');
        if ($group !== null && $group !== '') {
            $qb->andWhere('a.groupName = :g')->setParameter('g', $group);
        }
        if ($search !== null && $search !== '') {
            $qb->andWhere('a.code LIKE :q OR a.name LIKE :q')->setParameter('q', '%' . addcslashes($search, '%_') . '%');
        }
        if ($active !== null) {
            $qb->andWhere('a.active = :act')->setParameter('act', $active);
        }

        return $qb->getQuery()->getResult();
    }

    /** @return list<string> alle Artikelgruppen des Mandanten (alphabetisch) */
    public function articleGroups(int $clientid): array
    {
        return $this->em->createQueryBuilder()
            ->select('DISTINCT a.groupName')->from(Article::class, 'a')
            ->where('a.clientid = :c')->andWhere('a.groupName IS NOT NULL')->setParameter('c', $clientid)
            ->orderBy('a.groupName')->getQuery()->getSingleColumnResult();
    }

    /** Liefert einen Artikel des Mandanten oder null. */
    public function findArticle(int $clientid, int $id): ?Article
    {
        return $this->em->getRepository(Article::class)->findOneBy(['id' => $id, 'clientid' => $clientid]);
    }

    /** Liefert, ob das Artikel-Kuerzel im Mandanten schon vergeben ist (ausser fuer $exceptId). */
    public function articleCodeTaken(int $clientid, string $code, ?int $exceptId): bool
    {
        $a = $this->em->getRepository(Article::class)->findOneBy(['clientid' => $clientid, 'code' => $code]);

        return $a !== null && $a->getId() !== $exceptId;
    }

    /** @return list<ArticlePrice> alle Artikelpreise des Mandanten (fuer die Liste), optional nur eines Artikels */
    public function articlePrices(int $clientid, ?Article $article = null): array
    {
        return $this->em->getRepository(ArticlePrice::class)->findBy(['clientid' => $clientid] + ($article ? ['article' => $article] : []));
    }

    /** Liefert einen Artikelpreis des Mandanten oder null. */
    public function findArticlePrice(int $clientid, int $id): ?ArticlePrice
    {
        return $this->em->getRepository(ArticlePrice::class)->findOneBy(['id' => $id, 'clientid' => $clientid]);
    }

    /** Liefert, ob es fuer Artikel, Preisgruppe und Datum schon einen Preis gibt. */
    public function articlePriceExists(Article $article, ?PriceGroup $group, \DateTimeImmutable $from): bool
    {
        return $this->em->getRepository(ArticlePrice::class)->findOneBy([
            'article' => $article, 'priceGroup' => $group, 'validFrom' => $from,
        ]) !== null;
    }
}
