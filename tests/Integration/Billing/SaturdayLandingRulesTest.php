<?php

namespace App\Tests\Integration\Billing;

use App\Billing\LandingFeeCalculator;
use App\Entity\Billing\LandingFeeRule;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Befehl app:abrechnung:samstagsregeln: Samstag bis 13 Uhr zum Werktagspreis, nur wo günstiger, wiederholbar. */
final class SaturdayLandingRulesTest extends DatabaseTestCase
{
    /** Legt eine Regel für den Platz an. */
    private function rule(int $cid, string $days, string $price, string $kind): void
    {
        $r = new LandingFeeRule($cid, 'EDFV', new \DateTimeImmutable('2026-01-01'), $price);
        $r->setRateKind($kind)->setWeekdays($days)->touchBy('test');
        $this->em->persist($r);
    }

    /** Schule bekommt die Samstagsregel, Charter (nur school angegeben) nicht; zweiter Lauf legt nichts an. */
    public function testCreatesSaturdayRule(): void
    {
        $t     = $this->createTenant();
        $plane = $this->createAircraft($t);
        $cid   = $t->getId();
        $this->rule($cid, '12345', '6.56', 'school');
        $this->rule($cid, '67', '9.67', 'school');
        $this->rule($cid, '12345', '8.00', 'charter');
        $this->rule($cid, '67', '9.00', 'charter');
        $this->em->flush();

        $cmd = new CommandTester((new Application(static::$kernel))->find('app:abrechnung:samstagsregeln'));
        $args = ['mandant' => (string) $cid, '--platz' => ['EDFV:13:school'], '--stichtag' => '2026-06-17', '--uebernehmen' => true];
        $cmd->execute($args);
        self::assertStringContainsString('1 Samstagsregel(n) angelegt', $cmd->getDisplay());
        $cmd->execute($args);
        self::assertStringContainsString('0 neue Regel(n)', $cmd->getDisplay());

        $this->em->clear();
        $rules = $this->em->getRepository(LandingFeeRule::class)->findBy(['clientid' => $cid]);
        $price = static fn (string $at, string $kind) => LandingFeeCalculator::calculate($rules, new \DateTimeImmutable($at), $kind, $plane->getId(), null, null)['net'];
        self::assertSame('6.56', $price('2026-06-20 10:00', 'school'), 'Samstag vormittags Schule = werktags');
        self::assertSame('9.67', $price('2026-06-20 13:00', 'school'), 'ab 13 Uhr Wochenende');
        self::assertSame('9.67', $price('2026-06-21 10:00', 'school'), 'Sonntag Wochenende');
        self::assertSame('9.00', $price('2026-06-20 10:00', 'charter'), 'Charter unverändert');
        self::assertSame('6.56', $price('2026-06-17 10:00', 'school'));
    }
}
