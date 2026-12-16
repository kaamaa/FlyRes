<?php

namespace App\Tests\Integration\Billing;

use App\Billing\LandingFeeCalculator;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\LandingFeeRule;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Befehl app:abrechnung:landegebuehren-laden: Regeln nach Lärmklasse, alte Altsystem-Regeln beenden bzw. als ersetzt markieren, Handregeln bleiben. */
final class LandingFeeLoadTest extends DatabaseTestCase
{
    /** Legt eine bestehende Regel an. */
    private function rule(int $cid, int $acId, string $from, string $price, string $remark): LandingFeeRule
    {
        $r = (new LandingFeeRule($cid, 'EDFV', new \DateTimeImmutable($from), $price))->setAircraftId($acId)->setRemark($remark)->touchBy('test');
        $this->em->persist($r);

        return $r;
    }

    /** Lädt eine Mini-Ordnung und prüft Ergebnis, Vorrang und Wiederholbarkeit. */
    public function testLoad(): void
    {
        $t   = $this->createTenant();
        $cid = $t->getId();
        $a   = $this->createAircraft($t, 'D-EAAA');
        $b   = $this->createAircraft($t, 'D-MBBB');
        $a->setNoiseClass('erhöht');
        $b->setNoiseClass('UL');
        $this->em->persist((new ClientBilling($cid))->setEnabled(true)->setNoiseClasses('UL, erhöht')->touchBy('test'));
        $old   = $this->rule($cid, $a->getId(), '2025-01-01', '5.00', 'aus dem Altsystem übernommen');
        $same  = $this->rule($cid, $b->getId(), '2026-02-01', '5.00', 'Samstag bis 13 Uhr wie werktags (Entgeltordnung)');
        $hand  = $this->rule($cid, $b->getId(), '2025-01-01', '1.00', 'Sonderpreis');
        $this->em->flush();
        [$oldId, $sameId, $handId] = [$old->getId(), $same->getId(), $hand->getId()];

        $file = sys_get_temp_dir() . '/ldg_' . uniqid() . '.json';
        file_put_contents($file, json_encode(['plaetze' => [[
            'icao' => 'EDFV', 'gueltig_ab' => '2026-02-01', 'basis' => 'netto', 'mwst' => '19.00', 'quelle' => 'Test',
            'regeln' => [
                ['klasse' => 'erhöht', 'art' => null, 'tage' => '12345', 'preis' => '8.70'],
                ['klasse' => 'erhöht', 'art' => null, 'tage' => '67', 'preis' => '10.15'],
                ['klasse' => 'erhöht', 'art' => 'school', 'tage' => '6', 'bis' => '13:00', 'preis' => '6.89'],
                ['flugzeug' => 'D-MBBB', 'art' => null, 'tage' => '1234567', 'preis' => '7.00'],
            ],
        ]]]));

        $cmd  = new CommandTester((new Application(static::$kernel))->find('app:abrechnung:landegebuehren-laden'));
        $args = ['mandant' => (string) $cid, 'datei' => $file, '--uebernehmen' => true];
        $cmd->execute($args);
        self::assertStringContainsString('4 Regeln angelegt, 1 alte beendet, 1 alte ersetzt', $cmd->getDisplay());
        $cmd->execute($args);
        self::assertStringContainsString('0 Regeln angelegt', $cmd->getDisplay());

        // geänderte Fassung: Flugzeug-Ausnahme entfällt -> wird als ersetzt markiert, Rest bleibt
        $def = json_decode((string) file_get_contents($file), true);
        array_pop($def['plaetze'][0]['regeln']);
        file_put_contents($file, json_encode($def));
        $cmd->execute($args);
        self::assertStringContainsString('0 Regeln angelegt, 0 alte beendet, 1 alte ersetzt', $cmd->getDisplay());
        self::assertSame(3, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM fres_landing_fee_rule WHERE clientid = ? AND remark LIKE 'Entgeltordnung:%' AND superseded_at IS NULL", [$cid]));
        $def['plaetze'][0]['regeln'][] = ['flugzeug' => 'D-MBBB', 'art' => null, 'tage' => '1234567', 'preis' => '7.00'];
        file_put_contents($file, json_encode($def));
        $cmd->execute($args);

        $conn = $this->em->getConnection();
        self::assertSame('2026-01-31', $conn->fetchOne('SELECT valid_to FROM fres_landing_fee_rule WHERE id = ?', [$oldId]), 'Altsystem-Regel endet am Vortag');
        self::assertNotNull($conn->fetchOne('SELECT superseded_at FROM fres_landing_fee_rule WHERE id = ?', [$sameId]), 'gleichzeitig beginnende Altregel bleibt, ist aber ersetzt');
        self::assertStringStartsWith('Entgeltordnung EDFV ab 01.02.2026', (string) $conn->fetchOne('SELECT superseded_note FROM fres_landing_fee_rule WHERE id = ?', [$sameId]));
        self::assertNull($conn->fetchOne('SELECT valid_to FROM fres_landing_fee_rule WHERE id = ?', [$handId]), 'Handregel unverändert');

        $this->em->clear();
        $rules = $this->em->getRepository(LandingFeeRule::class)->findBy(['clientid' => $cid]);
        $p = static fn (string $at, string $kind, int $ac, ?string $nc) => LandingFeeCalculator::calculate($rules, new \DateTimeImmutable($at), $kind, $ac, null, $nc)['net'];
        self::assertSame('8.70', $p('2026-06-17 10:00', 'charter', $a->getId(), 'erhöht'));
        self::assertSame('6.89', $p('2026-06-20 10:00', 'school', $a->getId(), 'erhöht'), 'Sa vormittags Schule');
        self::assertSame('10.15', $p('2026-06-20 13:00', 'school', $a->getId(), 'erhöht'), 'Sa ab 13 Uhr Wochenende');
        self::assertSame('10.15', $p('2026-06-20 10:00', 'charter', $a->getId(), 'erhöht'));
        self::assertSame('5.00', $p('2026-01-15 10:00', 'charter', $a->getId(), 'erhöht'), 'vor der Ordnung alter Preis');
        self::assertSame('7.00', $p('2026-06-17 10:00', 'school', $b->getId(), 'UL'), 'Flugzeug-Ausnahme');
        unlink($file);
    }

    /** Gewichtsklassen (mtow_von/mtow_bis) werden übernommen und vom Rechner nach MTOW unterschieden. */
    public function testWeightBands(): void
    {
        $t   = $this->createTenant();
        $cid = $t->getId();
        $light = $this->createAircraft($t, 'D-ELLL')->setNoiseClass('normal')->setMtowKg(600);
        $heavy = $this->createAircraft($t, 'D-EHHH')->setNoiseClass('normal')->setMtowKg(750);
        $this->em->persist((new ClientBilling($cid))->setEnabled(true)->setNoiseClasses('normal')->touchBy('test'));
        $this->em->flush();

        $file = sys_get_temp_dir() . '/ldg_' . uniqid() . '.json';
        file_put_contents($file, json_encode(['plaetze' => [[
            'icao' => 'EDRP', 'gueltig_ab' => '2024-01-01', 'basis' => 'brutto', 'mwst' => '19.00', 'quelle' => 'Test',
            'regeln' => [
                ['klasse' => 'normal', 'tage' => '1234567', 'mtow_bis' => 600, 'preis' => '6.50'],
                ['klasse' => 'normal', 'tage' => '1234567', 'mtow_von' => 601, 'mtow_bis' => 1000, 'preis' => '10.50'],
            ],
        ]]]));
        $cmd  = new CommandTester((new Application(static::$kernel))->find('app:abrechnung:landegebuehren-laden'));
        $args = ['mandant' => (string) $cid, 'datei' => $file, '--uebernehmen' => true];
        $cmd->execute($args);
        self::assertStringContainsString('2 Regeln angelegt', $cmd->getDisplay());
        $cmd->execute($args);
        self::assertStringContainsString('0 Regeln angelegt', $cmd->getDisplay(), 'gleiche Gewichtsklasse = schon da');
        unlink($file);

        $this->em->clear();
        $rules = $this->em->getRepository(LandingFeeRule::class)->findBy(['clientid' => $cid]);
        $g = static fn (int $id, int $kg) => LandingFeeCalculator::calculate($rules, new \DateTimeImmutable('2026-06-17 10:00'), 'charter', $id, $kg, 'normal')['gross'];
        self::assertSame('6.50', $g($light->getId(), 600));
        self::assertSame('10.50', $g($heavy->getId(), 750));
    }

    /** Unbekannte Lärmklasse oder unbekanntes Flugzeug: Abbruch ohne Änderung. */
    public function testRejectsUnknown(): void
    {
        $t = $this->createTenant();
        $this->em->persist((new ClientBilling($t->getId()))->setNoiseClasses('UL')->touchBy('test'));
        $this->em->flush();
        $file = sys_get_temp_dir() . '/ldg_' . uniqid() . '.json';
        file_put_contents($file, json_encode(['plaetze' => [['icao' => 'EDFV', 'gueltig_ab' => '2026-02-01', 'quelle' => 'T', 'regeln' => [
            ['klasse' => 'laut', 'tage' => '1', 'preis' => '1'], ['flugzeug' => 'D-XXXX', 'tage' => '1', 'preis' => '1'],
        ]]]]));
        $cmd = new CommandTester((new Application(static::$kernel))->find('app:abrechnung:landegebuehren-laden'));
        self::assertSame(1, $cmd->execute(['mandant' => (string) $t->getId(), 'datei' => $file, '--uebernehmen' => true]));
        self::assertStringContainsString('nicht in der Liste', $cmd->getDisplay());
        self::assertStringContainsString('D-XXXX', $cmd->getDisplay());
        self::assertCount(0, $this->em->getRepository(LandingFeeRule::class)->findBy(['clientid' => $t->getId()]));
        unlink($file);
    }
}
