<?php

namespace App\Tests\Integration\Billing;

use App\Billing\Customers;
use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\BillingConst;
use App\Entity\Billing\LandingFeeRule;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Prüft den SQL-Export der Abrechnungs-Stammdaten: Prüfungen, Konten-Zuordnung, nur eigener Mandant. */
final class BillingSqlExportTest extends DatabaseTestCase
{
    /** Bestehende Konten behalten die ID, neue Konten werden über den Benutzernamen verknüpft; fremder Mandant fehlt. */
    public function testExport(): void
    {
        $t     = $this->createTenant();
        $other = $this->createTenant('Anderer Verein');
        $plane = $this->createAircraft($t, 'D-EAAA');
        $pilot = $this->createUser($t, 'pilotin');
        $kunde = static::getContainer()->get(Customers::class)->createAccountWithoutLogin($t->getId(), '4711', null, 'Musterfirma', null);
        $this->em->persist((new AccountBilling($pilot->getId(), $t->getId()))->setCustomerNumber('1')->touchBy('test'));
        $this->em->persist((new AccountBilling($kunde->getId(), $t->getId()))->setCustomerNumber('4711')->setAccessType(BillingConst::ACCESS_NONE)->touchBy('test'));
        $this->em->persist((new LandingFeeRule($t->getId(), 'EDFV', new \DateTimeImmutable('2026-02-01'), '8.70'))->setAircraftId($plane->getId())->touchBy('test'));
        $this->em->persist((new LandingFeeRule($other->getId(), 'EDXX', new \DateTimeImmutable('2026-02-01'), '1.00'))->touchBy('test'));
        $this->em->flush();

        $file = sys_get_temp_dir() . '/flyres-export-test.sql';
        $cmd  = new CommandTester((new Application(static::$kernel))->find('app:abrechnung:sql-export'));
        $cmd->execute(['mandant' => (string) $t->getId(), '--ziel' => $file, '--neu-ab' => (string) $kunde->getId()]);
        $sql = (string) file_get_contents($file);
        unlink($file);

        self::assertStringContainsString('START TRANSACTION;', $sql);
        self::assertStringContainsString("STOP: Flugzeug D-EAAA (#{$plane->getId()}) fehlt", $sql);
        self::assertStringContainsString(sprintf("(%d,'pilotin')", $pilot->getId()), $sql);
        self::assertStringContainsString("username IN ('kunde-4711')", $sql);
        self::assertStringContainsString(sprintf("(SELECT id FROM fres_accounts WHERE clientid = %d AND username = 'kunde-4711')", $t->getId()), $sql);
        self::assertStringContainsString("'EDFV'", $sql);
        self::assertStringNotContainsString('EDXX', $sql);
        self::assertSame(1, substr_count($sql, 'INSERT INTO fres_accounts '));
        self::assertStringEndsWith(";\n", $sql);
    }
}
