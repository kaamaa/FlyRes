<?php

namespace App\Billing;

use App\Entities\Planes;
use App\Entities\SoftDelete;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\Article;
use App\Entity\Billing\ArticlePrice;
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
     * Übersicht je Preisgruppe: Kunden der Gruppe und ihre eigenen Preise (heute gültig und künftige) für Flugzeuge und
     * Artikel, jeweils mit dem heute gültigen Standardpreis zum Vergleich. Schlüssel = Gruppen-ID.
     * @return array<int, array{customers: list<array>, aircraft: list<array>, articles: list<array>}>
     */
    public function priceGroupOverview(int $clientid, \DateTimeImmutable $today): array
    {
        $conn = $this->em->getConnection();
        $d = $today->format('Y-m-d');
        $out = [];
        foreach ($conn->fetchAllAssociative(
            'SELECT b.price_group_id AS g, a.id, a.firstname, a.lastname, b.customer_number FROM fres_account_billing b
               JOIN FRes_accounts a ON a.id = b.account_id
              WHERE b.clientid = ? AND b.price_group_id IS NOT NULL AND (a.is_deleted = 0 OR a.is_deleted IS NULL)
              ORDER BY a.lastname, a.firstname', [$clientid]) as $r) {
            $out[(int) $r['g']]['customers'][] = $r;
        }

        // Preise: je Gruppe/Ziel/Art der heute gültige und alle künftigen; Standard = heute gültiger Preis ohne Gruppe
        $pick = static function (array $rows, string $key) use ($d): array {
            $cur = $fut = [];
            foreach ($rows as $r) {
                $k = $r['g'] . '|' . $r[$key];
                if ($r['valid_from'] <= $d) {
                    if (!isset($cur[$k]) || $r['valid_from'] > $cur[$k]['valid_from']) {
                        $cur[$k] = $r;
                    }
                } else {
                    $fut[] = $r + ['future' => true];
                }
            }

            return [$cur, $fut];
        };
        $rates = $conn->fetchAllAssociative(
            "SELECT COALESCE(r.price_group_id, 0) AS g, r.aircraft_id, r.rate_kind, r.valid_from, r.price_per_min, r.vat_rate, r.billing_basis,
                    p.kennung, CONCAT(r.aircraft_id, '/', r.rate_kind) AS k
               FROM fres_aircraft_rate r JOIN FRes_aircraft p ON p.id = r.aircraft_id WHERE r.clientid = ? ORDER BY p.kennung, r.valid_from", [$clientid]);
        [$cur, $fut] = $pick($rates, 'k');
        foreach (array_merge(array_values($cur), $fut) as $r) {
            if ((int) $r['g'] === 0) {
                continue;
            }
            $std = $cur['0|' . $r['k']] ?? null;
            $h = static fn (?array $x) => $x ? round((float) $x['price_per_min'] * 60 * (1 + (float) $x['vat_rate'] / 100), 2) : null;
            $out[(int) $r['g']]['aircraft'][] = ['aircraft' => $r['kennung'], 'kind' => $r['rate_kind'], 'from' => $r['valid_from'],
                'future' => $r['future'] ?? false, 'perHour' => $h($r), 'stdPerHour' => $h($std), 'basis' => $r['billing_basis']];
        }
        $prices = $conn->fetchAllAssociative(
            'SELECT COALESCE(p.price_group_id, 0) AS g, p.article_id, p.valid_from, p.price_net, p.vat_rate, a.name, a.unit
               FROM fres_article_price p JOIN fres_article a ON a.id = p.article_id WHERE p.clientid = ? ORDER BY a.name, p.valid_from', [$clientid]);
        [$cur, $fut] = $pick($prices, 'article_id');
        foreach (array_merge(array_values($cur), $fut) as $r) {
            if ((int) $r['g'] === 0) {
                continue;
            }
            $std = $cur['0|' . $r['article_id']] ?? null;
            $b = static fn (?array $x) => $x ? round((float) $x['price_net'] * (1 + (float) $x['vat_rate'] / 100), 2) : null;
            $out[(int) $r['g']]['articles'][] = ['id' => (int) $r['article_id'], 'name' => $r['name'], 'unit' => $r['unit'], 'from' => $r['valid_from'],
                'future' => $r['future'] ?? false, 'gross' => $b($r), 'stdGross' => $b($std)];
        }

        return $out;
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
