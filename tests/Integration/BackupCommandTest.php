<?php

namespace App\Tests\Integration;

use App\Backup\BackupCrypto;
use App\Backup\BackupStorage;
use App\Tests\Backup\InMemoryBackupStorage;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Naechtliches Backup (app:backup) gegen die Test-DB, Ablage im Speicher statt Dropbox. */
final class BackupCommandTest extends DatabaseTestCase
{
    private array $keys;
    private string $auditFile;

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
    }

    protected function tearDown(): void
    {
        @unlink($this->auditFile);
        unset($_ENV['BACKUP_PUBLIC_KEY'], $_SERVER['BACKUP_PUBLIC_KEY'], $_ENV['BACKUP_REPORT_MAIL'], $_SERVER['BACKUP_REPORT_MAIL']);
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

    public function testMissingKeyIsReported(): void
    {
        unset($_ENV['BACKUP_PUBLIC_KEY'], $_SERVER['BACKUP_PUBLIC_KEY']);
        $tester = $this->runBackup();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('BACKUP_PUBLIC_KEY fehlt', $tester->getDisplay());
    }
}
