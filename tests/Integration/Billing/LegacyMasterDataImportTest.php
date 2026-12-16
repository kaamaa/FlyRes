<?php

namespace App\Tests\Integration\Billing;

use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\Article;
use App\Entity\Billing\ArticlePrice;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\TaxiRule;
use App\Legacy\MasterDataImporter;
use App\Tests\DatabaseTestCase;

/** Übernahme eines Altsystem-Vorschlags: legt alles an, ist wiederholbar und schützt vor falschem Mandanten. */
final class LegacyMasterDataImportTest extends DatabaseTestCase
{
    /** Liefert einen kleinen Vorschlag für ein Flugzeug. */
    private function proposal(int $aircraftId): array
    {
        return [
            'flightTypes' => [['code' => 'A', 'name' => 'Ausbildung', 'rateKind' => 'school', 'withInstructor' => true, 'noLandingFee' => false, 'sort' => 10]],
            'taxiRules' => [['validFrom' => '2021-02-01', 'before' => 3, 'after' => 2], ['validFrom' => '2026-11-01', 'before' => 5, 'after' => 2]],
            'aircraftRates' => [
                ['aircraftId' => $aircraftId, 'rateKind' => 'school', 'validFrom' => '2024-03-01', 'pricePerMin' => '2.70310', 'positionen' => 10],
                ['aircraftId' => $aircraftId, 'rateKind' => 'school', 'validFrom' => '2026-03-01', 'pricePerMin' => '2.91317', 'positionen' => 5],
            ],
            'aircraft' => [['aircraftId' => $aircraftId, 'mtowKg' => 730]],
            'instructorRates' => [['validFrom' => '2012-11-24', 'pricePerMin' => '0.00000']],
            'articles' => [['code' => 'MECH', 'name' => 'Mechaniker', 'unit' => 'Std.', 'group' => null, 'active' => true,
                'prices' => [['validFrom' => '2024-01-01', 'priceNet' => '45.00000', 'vat' => '19.00'], ['validFrom' => '2026-04-01', 'priceNet' => '49.00000', 'vat' => '19.00']]]],
            'landingFees' => [
                ['icao' => 'EDFZ', 'aircraftId' => null, 'rateKind' => null, 'weekdays' => '12345', 'price' => '5.76', 'validFrom' => '2026-01-01'],
                ['icao' => 'EDFZ', 'aircraftId' => $aircraftId, 'rateKind' => 'school', 'weekdays' => '67', 'price' => '8.00', 'validFrom' => '2026-01-01'],
            ],
        ];
    }

    /** Erster Lauf legt alles an, zweiter Lauf überspringt alles und ändert nichts. */
    public function testImportIsRepeatable(): void
    {
        $t  = $this->createTenant();
        $ac = $this->createAircraft($t, 'D-EREC');
        $importer = static::getContainer()->get(MasterDataImporter::class);

        $first = $importer->import($t->getId(), $this->proposal($ac->getId()), 'altsystem-import');
        self::assertSame([1, 0], $first['Flugarten']);
        self::assertSame([2, 0], $first['Rollzeit']);
        self::assertSame([2, 0], $first['Flugzeugpreise']);
        self::assertSame([1, 0], $first['MTOW']);
        self::assertSame([1, 0], $first['Lehrerpreise']);
        self::assertSame([1, 0], $first['Artikel']);
        self::assertSame([2, 0], $first['Artikelpreise']);
        self::assertSame([2, 0], $first['Landegebühren']);

        $this->em->clear();
        $second = $importer->import($t->getId(), $this->proposal($ac->getId()), 'altsystem-import');
        foreach ($second as $area => [$new]) {
            self::assertSame(0, $new, "{$area} darf beim zweiten Lauf nichts neu anlegen");
        }

        $cid = ['clientid' => $t->getId()];
        self::assertCount(1, $this->em->getRepository(FlightType::class)->findBy($cid));
        self::assertCount(2, $this->em->getRepository(TaxiRule::class)->findBy($cid));
        self::assertCount(2, $this->em->getRepository(AircraftRate::class)->findBy($cid));
        self::assertCount(1, $this->em->getRepository(InstructorRate::class)->findBy($cid));
        self::assertCount(2, $this->em->getRepository(ArticlePrice::class)->findBy($cid));
        self::assertCount(2, $this->em->getRepository(LandingFeeRule::class)->findBy($cid));
        $rate = $this->em->getRepository(AircraftRate::class)->findOneBy($cid + ['pricePerMin' => '2.91317']);
        self::assertSame('aus dem Altsystem übernommen (5 Rechnungspositionen)', $rate->getRemark());
        self::assertSame('altsystem-import', $rate->getCreatedBy());
        self::assertSame(730, $this->em->find($ac::class, $ac->getId())->getMtowKg());
    }

    /** Vorhandene Artikel und MTOW bleiben unverändert. */
    public function testExistingDataIsNotOverwritten(): void
    {
        $t  = $this->createTenant();
        $ac = $this->createAircraft($t, 'D-EREC');
        $ac->setMtowKg(750);
        $this->em->persist((new Article($t->getId(), 'MECH', 'Mechanikerstunde'))->touchBy('martin'));
        $this->em->flush();

        $stats = static::getContainer()->get(MasterDataImporter::class)->import($t->getId(), $this->proposal($ac->getId()), 'altsystem-import');
        self::assertSame([0, 1], $stats['Artikel']);
        self::assertSame([0, 1], $stats['MTOW']);
        $this->em->clear();
        self::assertSame('Mechanikerstunde', $this->em->getRepository(Article::class)->findOneBy(['clientid' => $t->getId()])->getName());
        self::assertSame(750, $this->em->find($ac::class, $ac->getId())->getMtowKg());
    }

    /** Ein Vorschlag mit Flugzeugen eines anderen Mandanten wird komplett abgelehnt. */
    public function testRejectsAircraftOfOtherTenant(): void
    {
        $t     = $this->createTenant();
        $other = $this->createTenant('Anderer Verein');
        $ac    = $this->createAircraft($other, 'D-EFRE');

        try {
            static::getContainer()->get(MasterDataImporter::class)->import($t->getId(), $this->proposal($ac->getId()), 'altsystem-import');
            self::fail('Fremdes Flugzeug wurde nicht erkannt.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('gehört nicht zu Mandant', $e->getMessage());
        }
        self::assertCount(0, $this->em->getRepository(FlightType::class)->findBy(['clientid' => $t->getId()]));
    }
}
