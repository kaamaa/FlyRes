<?php

namespace App\Billing;

use App\Entities\SoftDelete;
use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\AccountDiscount;
use App\Entity\Billing\BillingConst;
use App\Entity\FresAccounts;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Kunden der Abrechnung: Konten des Mandanten mit ihren Kundendaten (fres_account_billing).
 * Liefert die Liste für den Reiter "Kunden", sucht einzelne Kunden, vergibt Kundennummern und
 * legt Konten ohne Login (Zugangsart "keiner") an – auch für den Altsystem-Import.
 */
final class Customers
{
    /** Filter der Liste: Schlüssel => Bezeichnung. */
    public const FILTERS = [
        ''                         => 'Alle Kunden',
        BillingConst::ACCESS_PILOT  => 'Mit Login',
        BillingConst::ACCESS_NONE   => 'Ohne Login',
        'ohne'                     => 'Rechnungsdaten fehlen',
        'doppelt'                  => 'Doppelte Mailadressen (klären)',
    ];

    /** Bekommt die Datenbank. */
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Liefert die nicht gelöschten Konten des Mandanten mit Kundendaten, sortiert nach Name.
     *
     * @param string $q      Suche in Name, Kundennummer, Mail, Ort, Firma
     * @param string $filter Schlüssel aus FILTERS
     * @return list<array>
     */
    public function list(int $clientid, string $q = '', string $filter = ''): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('a.id, a.firstname, a.lastname, a.email, a.username, a.islocked, b.customerNumber, b.accessType, b.company, b.city, b.discountPct, b.legacyCustomerNumber, g.name AS priceGroup')
            ->from(FresAccounts::class, 'a')
            ->leftJoin(AccountBilling::class, 'b', 'WITH', 'b.accountId = a.id')
            ->leftJoin('b.priceGroup', 'g')
            ->where('a.clientid = :cid')->andWhere(SoftDelete::notDeleted('a'))
            ->setParameter('cid', $clientid)
            ->orderBy('a.lastname')->addOrderBy('a.firstname');
        if ($filter === 'ohne') {
            $qb->andWhere('b.accountId IS NULL');
        } elseif ($filter === 'doppelt') {
            $dup = $this->em->getConnection()->fetchFirstColumn(
                "SELECT LOWER(TRIM(email)) FROM FRes_accounts WHERE clientid = ? AND (is_deleted = 0 OR is_deleted IS NULL)
                    AND TRIM(COALESCE(email, '')) <> '' GROUP BY LOWER(TRIM(email)) HAVING COUNT(*) > 1", [$clientid]);
            $qb->andWhere('LOWER(TRIM(a.email)) IN (:dup)')->setParameter('dup', $dup ?: ['-'])
               ->orderBy('a.email')->addOrderBy('a.lastname');
        } elseif (in_array($filter, BillingConst::ACCESS_TYPES, true)) {
            $qb->andWhere('b.accessType = :at')->setParameter('at', $filter);
        }
        $q = trim($q);
        if ($q !== '') {
            $qb->andWhere("CONCAT(COALESCE(a.firstname, ''), ' ', COALESCE(a.lastname, '')) LIKE :q OR a.lastname LIKE :q OR b.customerNumber = :qx "
                . 'OR a.email LIKE :q OR b.city LIKE :q OR b.company LIKE :q')
               ->setParameter('q', '%' . $q . '%')->setParameter('qx', $q);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Liefert Konto und Kundendaten eines nicht gelöschten Kontos des Mandanten (oder null).
     *
     * @return array{0: FresAccounts, 1: ?AccountBilling}|null
     */
    public function find(int $clientid, int $accountId): ?array
    {
        $a = $this->em->getRepository(FresAccounts::class)->findOneBy(['id' => $accountId, 'clientid' => $clientid, 'isDeleted' => false]);

        return $a ? [$a, $this->em->find(AccountBilling::class, $accountId)] : null;
    }

    /** Liefert die nächste freie Kundennummer (höchste rein numerische + 1). */
    public function nextCustomerNumber(int $clientid): string
    {
        $max = (int) $this->em->getConnection()->fetchOne(
            "SELECT MAX(CAST(customer_number AS UNSIGNED)) FROM fres_account_billing WHERE clientid = ? AND customer_number REGEXP '^[0-9]+$'",
            [$clientid],
        );

        return (string) ($max + 1);
    }

    /** Liefert, ob die Kundennummer beim Mandanten schon an ein anderes Konto vergeben ist. */
    public function numberTaken(int $clientid, string $number, ?int $exceptAccountId = null): bool
    {
        $id = $this->em->getConnection()->fetchOne(
            'SELECT account_id FROM fres_account_billing WHERE clientid = ? AND customer_number = ?',
            [$clientid, $number],
        );

        return $id !== false && (int) $id !== $exceptAccountId;
    }

    /**
     * Legt ein Konto ohne Login an: gesperrt, ohne Passwort, ohne Rolle, ohne Mails. Der Benutzername
     * ist "kunde-<Nummer>" (bei Kollision mit Zufallsanhang) und wird nie zum Anmelden benutzt.
     */
    public function createAccountWithoutLogin(int $clientid, string $number, ?string $firstname, string $lastname, ?string $email): FresAccounts
    {
        $login = 'kunde-' . $number;
        if ($this->em->getRepository(FresAccounts::class)->findOneBy(['clientid' => $clientid, 'username' => $login])) {
            $login .= '-' . substr(bin2hex(random_bytes(3)), 0, 4);
        }
        $a = new FresAccounts();
        $a->setClientid($clientid);
        $a->setFirstname($firstname);
        $a->setLastname($lastname);
        $a->setUsername($login);
        $a->setEmail($email);
        $a->setPassword(null);
        $a->setStatus(0);
        self::applyNoLogin($a);
        $a->setFiparallelbookings(false);
        $a->setFiallwaysavailable(0);
        $a->setFibookableifonrequest(false);
        $this->em->persist($a);
        $this->em->flush();   // ID für die Kundendaten

        return $a;
    }

    /** Setzt ein Konto auf "ohne Login": gesperrt und ohne Mails (Rollen und Passwort bleiben, falls vorhanden). */
    public static function applyNoLogin(FresAccounts $a): void
    {
        $a->setIslocked(true);
        $a->setGetbookingmails(0);
        $a->setGetlicencemails(0);
        $a->setGeticsattachment(0);
    }

    /**
     * Rabatt-Geschichte vor einer Rabattänderung: Der bisherige Rabatt gilt bis gestern (ab dem Ende des letzten früheren
     * Zeitraums), der neue ab heute. Wurde heute schon geändert, gab es den Zwischenstand an keinem Flugtag – dann kein Eintrag.
     */
    public function keepOldDiscount(int $cid, AccountBilling $billing, string $by): void
    {
        $yesterday = new \DateTimeImmutable('yesterday');
        $last = $this->em->getRepository(AccountDiscount::class)->findOneBy(['clientid' => $cid, 'accountId' => $billing->getAccountId()], ['validTo' => 'DESC']);
        if ($last && $last->getValidTo() >= $yesterday) {
            return;
        }
        $this->em->persist((new AccountDiscount($cid, $billing->getAccountId(), $last?->getValidTo()->modify('+1 day'), $yesterday, $billing->getDiscountPct()))
            ->setRemark('bis zur Änderung am ' . (new \DateTimeImmutable())->format('d.m.Y'))->touchBy($by));
    }

    /**
     * Frühere Rabatte eines Kontos (neueste zuerst).
     * @return list<AccountDiscount>
     */
    public function discountHistory(int $cid, int $accountId): array
    {
        return $this->em->getRepository(AccountDiscount::class)->findBy(['clientid' => $cid, 'accountId' => $accountId], ['validTo' => 'DESC']);
    }
}
