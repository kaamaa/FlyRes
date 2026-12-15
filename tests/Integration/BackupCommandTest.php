<?php

namespace App\Tests\Integration;

use App\Backup\BackupCrypto;
use App\Backup\BackupStorage;
use App\Command\BackupCommand;
use App\Tests\Backup\InMemoryBackupStorage;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Naechtliches Backup (app:backup) gegen die Test-DB, Ablage im Speicher statt Dropbox. */
final class BackupCommandTest extends DatabaseTestCase
{
    private array $keys;
    private string $auditFile;
    private string $stateFile;
    private const ENV = ['BACKUP_PUBLIC_KEY', 'BACKUP_REPORT_MAIL', 'BACKUP_REPORT', 'BACKUP_REPORT_ERRORS'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->keys = BackupCrypto::keypair();
        foreach (['BACKUP_PUBLIC_KEY' => $this->keys['public'], 'BACKUP_REPORT_MAIL' => 'admin@example.com'] as $k => $v) {
            $_ENV[$k] = $_SERVER[$k] = $v;
        }
        // Abgeschlossener Audit-Tag (weit in der Vergangenheit, damit nichts Echtes kollidiert)
        $logs = static::getContainer()->getParameter('kernel.logs_dir');
        $this->auditFile = $logs . '/audit-2001-02-03.log';
        file_put_contents($this->auditFile, "{\"message\":\"login.success\"}\n");
        $this->stateFile = static::getContainer()->getParameter('kernel.project_dir') . '/var/backup-tmp/state-test.json';
        @unlink($this->stateFile);
    }

    private function env(array $values): void
    {
        foreach ($values as $k => $v) {
            $_ENV[$k] = $_SERVER[$k] = $v;
        }
    }

    private function state(array $state): void
    {
        @mkdir(dirname($this->stateFile), 0700, true);
        file_put_contents($this->stateFile, json_encode($state));
    }

    protected function tearDown(): void
    {
        @unlink($this->auditFile);
        @unlink($this->stateFile);
        foreach (self::ENV as $k) {
            unset($_ENV[$k], $_SERVER[$k]);
        }
        parent::tearDown();
    }

    private function runBackup(): CommandTester
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:backup'));
        $tester->execute([]);

        return $tester;
    }

    private function storage(): InMemoryBackupStorage
    {
        return static::getContainer()->get(BackupStorage::class);
    }

    private function decrypt(string $content): string
    {
        $enc = tempnam(sys_get_temp_dir(), 'frbk');
        $out = tempnam(sys_get_temp_dir(), 'frbk');
        file_put_contents($enc, $content);
        BackupCrypto::decryptFile($enc, $out, $this->keys['secret']);
        $plain = (string) gzdecode((string) file_get_contents($out));
        unlink($enc);
        unlink($out);

        return $plain;
    }

    public function testBackupUploadsEncryptedDumpAndAuditAndMailsReport(): void
    {
        $this->createTenant('Backupverein-XY');

        $tester = $this->runBackup();
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $files = $this->storage()->files;
        $db = array_values(array_filter(array_keys($files), fn ($p) => str_starts_with($p, '/db/flyres-db-')));
        self::assertCount(1, $db);
        self::assertStringNotContainsString('Backupverein-XY', $files[$db[0]], 'verschluesselt');
        $sql = $this->decrypt($files[$db[0]]);
        self::assertStringContainsString('CREATE TABLE `fres_password_reset`', $sql);
        self::assertStringContainsString('Backupverein-XY', $sql, 'Daten im Dump');

        self::assertArrayHasKey('/audit/audit-2001-02-03.log.gz.enc', $files);
        self::assertStringContainsString('login.success', $this->decrypt($files['/audit/audit-2001-02-03.log.gz.enc']));

        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', 'admin@example.com');
        self::assertStringContainsString('FlyRes-Backup OK', (string) $mail->getSubject());

        $tmp = static::getContainer()->getParameter('kernel.project_dir') . '/var/backup-tmp';
        self::assertSame([], glob($tmp . '/*.gz*') ?: [], 'keine Zwischendateien auf dem Server');
    }

    public function testAuditFileIsNotUploadedTwiceAndOldBackupsArePruned(): void
    {
        $storage = $this->storage();
        $storage->files['/audit/audit-2001-02-03.log.gz.enc'] = 'schon da';
        for ($i = 20; $i < 60; $i++) {   // 40 alte Tagesstaende ohne Luecke
            $storage->files['/db/flyres-db-' . date('Y-m-d', strtotime("-$i days")) . '_0300.sql.gz.enc'] = 'alt';
        }

        self::assertSame(0, $this->runBackup()->getStatusCode());
        self::assertSame('schon da', $storage->files['/audit/audit-2001-02-03.log.gz.enc']);
        self::assertLessThan(41, count($storage->listNames('/db')), 'alte Staende aufgeraeumt');
    }

    public function testFailureSendsAlarmMailAndCleansUp(): void
    {
        $this->storage()->failWith = 'Dropbox-Fehler 401: expired_access_token';

        $tester = $this->runBackup();
        self::assertSame(1, $tester->getStatusCode());
        $mail = self::getMailerMessage();
        self::assertStringContainsString('FEHLGESCHLAGEN', (string) $mail->getSubject());
        self::assertStringContainsString('expired_access_token', (string) $mail->getTextBody());

        $tmp = static::getContainer()->getParameter('kernel.project_dir') . '/var/backup-tmp';
        self::assertSame([], glob($tmp . '/*.gz*') ?: []);
    }

    public function testDownloadInSystemAreaStillWorksAndIsGlobalAdminOnly(): void
    {
        $t = $this->createTenant('Downloadverein');
        $this->loginAs($this->createUser($t, 'sys', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']));
        $this->client->request('GET', '/web/system/backup');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->loginAs($this->createUser($t, 'global', ['ROLE_PILOT', 'ROLE_GLOBAL_ADMIN']));
        $this->client->request('GET', '/web/system/backup');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $sql = $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('CREATE TABLE', $sql);
        self::assertStringContainsString('Downloadverein', $sql);
    }

    public function testWeeklyModeIsQuietOnOkWhenReportWasSentThisWeek(): void
    {
        $this->env(['BACKUP_REPORT' => 'weekly']);
        $this->state(['runs' => [['at' => date('Y-m-d') . ' 00:01', 'ok' => true, 'bytes' => 1, 'error' => null]], 'lastReport' => date('Y-m-d')]);

        self::assertSame(0, $this->runBackup()->getStatusCode());
        self::assertEmailCount(0);
        self::assertCount(2, json_decode((string) file_get_contents($this->stateFile), true)['runs'], 'Lauf vermerkt');
    }

    public function testWeeklyModeStillAlarmsImmediatelyOnErrorAndSendsRecovery(): void
    {
        $this->env(['BACKUP_REPORT' => 'weekly']);
        $this->state(['runs' => [], 'lastReport' => date('Y-m-d')]);
        $this->storage()->failWith = 'Dropbox-Fehler 507';

        self::assertSame(1, $this->runBackup()->getStatusCode());
        self::assertEmailCount(1);
        self::assertStringContainsString('FEHLGESCHLAGEN', (string) self::getMailerMessage()->getSubject());

        // naechster Lauf klappt wieder -> Entwarnung, obwohl kein Wochenbericht faellig ist
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->env(['BACKUP_PUBLIC_KEY' => $this->keys['public'], 'BACKUP_REPORT_MAIL' => 'admin@example.com', 'BACKUP_REPORT' => 'weekly']);
        self::assertSame(0, $this->runBackup()->getStatusCode());
        self::assertEmailCount(1);
        self::assertStringContainsString('wieder OK', (string) self::getMailerMessage()->getSubject());
    }

    public function testErrorsCanBeLeftToTheReport(): void
    {
        $this->env(['BACKUP_REPORT' => 'monthly', 'BACKUP_REPORT_ERRORS' => '0']);
        $this->state(['runs' => [], 'lastReport' => date('Y-m-d')]);
        $this->storage()->failWith = 'Dropbox-Fehler 507';

        self::assertSame(1, $this->runBackup()->getStatusCode());
        self::assertEmailCount(0);
    }

    public function testReportOptionForcesSummaryWithMissedNights(): void
    {
        $this->env(['BACKUP_REPORT' => 'monthly']);
        $this->state(['runs' => [
            ['at' => date('Y-m-d', strtotime('-3 days')) . ' 03:00', 'ok' => false, 'bytes' => 0, 'error' => 'Dropbox-Fehler 507'],
        ], 'lastReport' => date('Y-m-d', strtotime('-5 days'))]);

        $tester = new CommandTester((new Application(static::$kernel))->find('app:backup'));
        $tester->execute(['--bericht' => true]);

        $body = (string) self::getMailerMessage()->getTextBody();
        self::assertStringContainsString('2 Laeufe, davon 1 OK und 1 fehlgeschlagen', $body);
        self::assertStringContainsString('an 3 von 5 Tagen lief gar kein Backup', $body);
        self::assertStringContainsString('Dropbox-Fehler 507', $body);
    }

    public function testReportDueRules(): void
    {
        $mon = new \DateTimeImmutable('2026-12-14 03:00');   // Montag
        $tue = new \DateTimeImmutable('2026-12-15 03:00');
        self::assertTrue(BackupCommand::reportDue('daily', '2026-12-14', $tue));
        self::assertTrue(BackupCommand::reportDue('weekly', null, $tue), 'erster Lauf ueberhaupt');
        self::assertTrue(BackupCommand::reportDue('weekly', '2026-12-08', $mon));
        self::assertFalse(BackupCommand::reportDue('weekly', '2026-12-14', $tue));
        self::assertTrue(BackupCommand::reportDue('weekly', '2026-12-08', $tue), 'Montag verpasst -> Dienstag nachholen');
        self::assertFalse(BackupCommand::reportDue('monthly', '2026-12-01', $tue));
        self::assertTrue(BackupCommand::reportDue('monthly', '2026-11-30', $tue));
        self::assertFalse(BackupCommand::reportDue('off', null, $tue));
    }

    public function testMissingKeyIsReported(): void
    {
        unset($_ENV['BACKUP_PUBLIC_KEY'], $_SERVER['BACKUP_PUBLIC_KEY']);
        $tester = $this->runBackup();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('BACKUP_PUBLIC_KEY fehlt', $tester->getDisplay());
    }
}
