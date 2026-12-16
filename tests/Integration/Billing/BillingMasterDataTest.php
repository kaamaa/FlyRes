<?php

namespace App\Tests\Integration\Billing;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\Article;
use App\Entity\Billing\ArticlePrice;
use App\Entity\Billing\BillingConst;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\PriceGroup;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresAircraft;
use App\Entity\FresAccounts;
use App\Tests\DatabaseTestCase;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Stammdaten der Abrechnung: alle Tabellen lassen sich fuellen und wieder lesen, Fremdschluessel und
 * Eindeutigkeit greifen, die verlaengerten Felder am Konto nehmen lange Werte auf.
 */
final class BillingMasterDataTest extends DatabaseTestCase
{
    /** Alle Stammdaten speichern und unverändert wieder lesen. */
    public function testAllMasterDataRoundTrip(): void
    {
        $t        = $this->createTenant();
        $cid      = $t->getId();
        $aircraft = $this->createAircraft($t, 'D-EREC');
        $fi       = $this->createUser($t, 'lehrer', ['ROLE_FI']);
        $pilot    = $this->createUser($t, 'pilot');
        $day      = new \DateTimeImmutable('2026-04-01');

        $settings = (new ClientBilling($cid))->setEnabled(true)->setSenderName('Testverein e. V.')->setIban('de12 3456 7890 1234 5678 90');
        $group    = new PriceGroup($cid, 'Fluglehrer');
        $type     = (new FlightType($cid, 'a', 'Ausbildung'))->setRateKind(BillingConst::RATE_SCHOOL)->setWithInstructor(true)->setFlightPurposeId(2);
        $this->persistAll($settings, $group, $type);

        $rate       = new AircraftRate($cid, $aircraft->getId(), null, BillingConst::RATE_CHARTER, $day, '2.13000');
        $groupRate  = new AircraftRate($cid, $aircraft->getId(), $group, BillingConst::RATE_CHARTER, $day, '1.26050');
        $instructor = new InstructorRate($cid, null, $day, '0.63000');
        $ownFi      = new InstructorRate($cid, $fi->getId(), $day, '0.70000');
        $taxi       = new TaxiRule($cid, new \DateTimeImmutable('2022-01-01'), 3, 2);
        $fee        = (new LandingFeeRule($cid, 'edfz', $day, '12.50'))->setAircraftId($aircraft->getId())->setRateKind(BillingConst::RATE_SCHOOL)->setWeekdays('5132');
        $article    = (new Article($cid, 'MECH', 'Mechanikerstunde'))->setUnit('Std.')->setGroupName('Werkstatt');
        $this->persistAll($rate, $groupRate, $instructor, $ownFi, $taxi, $fee, $article);

        $price    = new ArticlePrice($article, null, $day, '49.00000');
        $customer = (new AccountBilling($pilot->getId(), $cid))->setCustomerNumber('1001')->setPriceGroup($group)->setAccessType(BillingConst::ACCESS_PORTAL);
        $this->persistAll($price, $customer);

        $this->em->clear();

        $s = $this->em->find(ClientBilling::class, $cid);
        self::assertTrue($s->isEnabled());
        self::assertSame('DE12345678901234567890', $s->getIban());
        self::assertNotNull($s->getCreatedAt());
        self::assertSame('test', $s->getCreatedBy());

        $ft = $this->em->getRepository(FlightType::class)->findOneBy(['clientid' => $cid]);
        self::assertSame('A', $ft->getCode());

        $rates = $this->em->getRepository(AircraftRate::class)->findBy(['aircraftId' => $aircraft->getId()], ['pricePerMin' => 'ASC']);
        self::assertCount(2, $rates);
        self::assertSame('1.26050', $rates[0]->getPricePerMin());
        self::assertSame('Fluglehrer', $rates[0]->getPriceGroup()?->getName());
        self::assertNull($rates[1]->getPriceGroup());
        self::assertSame(BillingConst::BASIS_BLOCK, $rates[1]->getBillingBasis());

        $f = $this->em->getRepository(LandingFeeRule::class)->findOneBy(['clientid' => $cid]);
        self::assertSame('EDFZ', $f->getAirportIcao());
        self::assertSame('1235', $f->getWeekdays());
        self::assertSame(BillingConst::PRICE_NET, $f->getPriceBasis());

        $p = $this->em->getRepository(ArticlePrice::class)->findOneBy(['clientid' => $cid]);
        self::assertSame('MECH', $p->getArticle()->getCode());

        $c = $this->em->find(AccountBilling::class, $pilot->getId());
        self::assertSame(BillingConst::ACCESS_PORTAL, $c->getAccessType());
        self::assertSame('Fluglehrer', $c->getPriceGroup()?->getName());
    }

    /** Beim Ändern werden Zeitpunkt und Bearbeiter gesetzt, die Anlage bleibt. */
    public function testAuditFieldsOnUpdate(): void
    {
        $t = $this->createTenant();
        $g = new PriceGroup($t->getId(), 'Standard');
        $this->persistAll($g);
        self::assertNull($g->getUpdatedAt());

        $g->setSort(5)->touchBy('zweiter');
        $this->em->flush();
        self::assertNotNull($g->getUpdatedAt());
        self::assertSame('zweiter', $g->getUpdatedBy());
        self::assertSame('test', $g->getCreatedBy());
    }

    /** Kundennummer ist je Mandant eindeutig, in verschiedenen Mandanten erlaubt. */
    public function testCustomerNumberUniquePerTenant(): void
    {
        $a = $this->createTenant('A');
        $b = $this->createTenant('B');
        $this->persistAll(
            (new AccountBilling($this->createUser($a, 'eins')->getId(), $a->getId()))->setCustomerNumber('1001'),
            (new AccountBilling($this->createUser($b, 'zwei')->getId(), $b->getId()))->setCustomerNumber('1001'),
        );

        $this->expectException(UniqueConstraintViolationException::class);
        $this->persistAll((new AccountBilling($this->createUser($a, 'drei')->getId(), $a->getId()))->setCustomerNumber('1001'));
    }

    /** Preis für ein nicht vorhandenes Flugzeug wird von der Datenbank abgelehnt. */
    public function testRateNeedsExistingAircraft(): void
    {
        $t = $this->createTenant();
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->persistAll(new AircraftRate($t->getId(), 999999, null, BillingConst::RATE_CHARTER, new \DateTimeImmutable(), '1.00000'));
    }

    /** Konto nimmt die verlängerten Namen und Mail-Adressen auf. */
    public function testLongerAccountFields(): void
    {
        $t = $this->createTenant();
        $u = $this->createUser($t, 'lang');
        $u->setFirstname(str_repeat('V', 60));
        $u->setLastname(str_repeat('N', 80));
        $u->setEmail(str_repeat('m', 240) . '@example.com');
        $this->em->flush();
        $this->em->clear();

        $r = $this->em->find(FresAccounts::class, $u->getId());
        self::assertSame(80, mb_strlen($r->getLastname()));
        self::assertSame(252, mb_strlen($r->getEmail()));
    }

    /** MTOW und Lärmschutzklasse am Flugzeug werden gespeichert. */
    public function testAircraftWeightAndNoiseClass(): void
    {
        $t = $this->createTenant();
        $a = $this->createAircraft($t);
        $a->setMtowKg(1111)->setNoiseClass('Kap. 10');
        $this->em->flush();
        $this->em->clear();

        $r = $this->em->find(FresAircraft::class, $a->getId());
        self::assertSame(1111, $r->getMtowKg());
        self::assertSame('Kap. 10', $r->getNoiseClass());
    }

    /** Speichert mehrere Entities auf einmal (Bearbeiter "test"). */
    private function persistAll(object ...$entities): void
    {
        foreach ($entities as $e) {
            if (method_exists($e, 'touchBy')) {
                $e->touchBy('test');
            }
            $this->em->persist($e);
        }
        $this->em->flush();
    }
}
