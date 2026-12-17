<?php

namespace App\Tests\Integration;

use App\Backup\BackupRunner;
use App\Backup\BackupSettings;
use App\Billing\InvoiceArchive;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Datenbank-Backup (app:backup + Reiter "Backup") gegen die Test-DB, Ablage in var/backups-test. */
final class BackupCommandTest extends DatabaseTestCase
{
    private string $dir;
    private string $stateFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = static::getContainer()->getParameter('app.backup_dir');
        $this->clearDir();
        @mkdir($this->dir, 0700, true);
        $this->stateFile = static::getContainer()->getParameter('kernel.project_dir') . '/var/backup-tmp/state-test.json';
        @unlink($this->stateFile);
        $this->settings('daily');
    }

    protected function tearDown(): void
    {
        $this->clearDir();
        @unlink($this->stateFile);
        parent::tearDown();
    }

    private function clearDir(): void
    {
        if (is_dir($this->dir)) {
            chmod($this->dir, 0700);
            foreach (scandir($this->dir) as $f) {
                if ($f !== '.' && $f !== '..') {
                    unlink($this->dir . '/' . $f);
                }
            }
            rmdir($this->dir);
        }
    }

    private function settings(string $mode, bool $errors = true, string $mail = 'admin@example.com', bool $enabled = true, int $hour = 2, int $keep = 14, string $unit = 'd'): void
    {
        self::assertSame([], static::getContainer()->get(BackupSettings::class)
            ->save($enabled, (string) $hour, (string) $keep, $unit, $mail, $mode, $errors, 'test'));
    }

    private function state(array $state): void
    {
        @mkdir(dirname($this->stateFile), 0700, true);
        file_put_contents($this->stateFile, json_encode($state));
    }

    private function runBackup(array $args = ['--sofort' => true]): CommandTester
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:backup'));
        $tester->execute($args, ['capture_stderr_separately' => true]);

        return $tester;
    }

    private function backups(): array
    {
        return array_values(preg_grep('/^flyres-db-.*\.sql\.gz$/', scandir($this->dir)));
    }

    private function failNextRuns(): void
    {
        chmod($this->dir, 0500);   // Ordner nicht beschreibbar -> Backup schlaegt fehl
    }

    public function testBackupWritesGzipToServerFolderAndMailsReport(): void
    {
        $this->createTenant('Backupverein-XY');

        $tester = $this->runBackup();
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $files = $this->backups();
        self::assertCount(1, $files);
        $sql = (string) gzdecode((string) file_get_contents($this->dir . '/' . $files[0]));
        self::assertStringContainsString('CREATE TABLE `fres_password_reset`', $sql);
        self::assertStringContainsString('Backupverein-XY', $sql, 'Daten im Dump');
        self::assertSame([], glob($this->dir . '/.*.part') ?: [], 'keine Zwischendatei');

        $mail = self::getMailerMessage();
        self::assertEmailAddressContains($mail, 'To', 'admin@example.com');
        self::assertStringContainsString('FlyRes-Backup OK', (string) $mail->getSubject());
    }

    public function testWithoutSofortTheScheduleDecidesAndStaysSilent(): void
    {
        $this->settings('daily', true, 'admin@example.com', false);
        $tester = $this->runBackup([]);
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay(), 'nichts zu tun -> keine Ausgabe (Plesk bleibt still)');
        self::assertSame([], $this->backups());
        self::assertEmailCount(0);
    }

    public function testIsDueRules(): void
    {
        $at = fn (string $t) => new \DateTimeImmutable('2026-12-15 ' . $t);
        $ok = fn (string $t, string $trigger = 'plan') => ['at' => '2026-12-15 ' . $t, 'ok' => true, 'trigger' => $trigger];
        $err = fn (string $t) => ['at' => '2026-12-15 ' . $t, 'ok' => false];

        self::assertFalse(BackupRunner::isDue([], true, 2, $at('01:00')), 'vor der Uhrzeit');
        self::assertTrue(BackupRunner::isDue([], true, 2, $at('02:00')));
        self::assertTrue(BackupRunner::isDue([], true, 2, $at('14:00')), 'verpasst -> nachholen');
        self::assertFalse(BackupRunner::isDue([], false, 2, $at('02:00')), 'ausgeschaltet');
        self::assertFalse(BackupRunner::isDue([$ok('02:00')], true, 2, $at('03:00')), 'heute schon erledigt');
        self::assertTrue(BackupRunner::isDue([$ok('01:30', 'manuell')], true, 2, $at('02:00')), 'von Hand zaehlt nicht');
        self::assertTrue(BackupRunner::isDue([$err('02:00'), $err('03:00')], true, 2, $at('04:00')), 'erneut versuchen');
        self::assertFalse(BackupRunner::isDue([$err('02:00'), $err('03:00'), $err('04:00')], true, 2, $at('05:00')), 'hoechstens 3 Versuche');
        self::assertTrue(BackupRunner::isDue([['at' => '2026-12-14 02:00', 'ok' => true]], true, 2, $at('02:00')), 'gestern zaehlt nicht');
    }

    public function testReportDueRules(): void
    {
        $mon = new \DateTimeImmutable('2026-12-14 02:00');   // Montag
        $tue = new \DateTimeImmutable('2026-12-15 02:00');
        self::assertTrue(BackupRunner::reportDue('daily', '2026-12-14', $tue));
        self::assertFalse(BackupRunner::reportDue('daily', '2026-12-15', $tue), 'hoechstens einer pro Tag');
        self::assertTrue(BackupRunner::reportDue('weekly', null, $tue), 'erster Lauf ueberhaupt');
        self::assertTrue(BackupRunner::reportDue('weekly', '2026-12-08', $mon));
        self::assertFalse(BackupRunner::reportDue('weekly', '2026-12-14', $tue));
        self::assertTrue(BackupRunner::reportDue('weekly', '2026-12-08', $tue), 'Montag verpasst -> Dienstag nachholen');
        self::assertFalse(BackupRunner::reportDue('monthly', '2026-12-01', $tue));
        self::assertTrue(BackupRunner::reportDue('monthly', '2026-11-30', $tue));
        self::assertFalse(BackupRunner::reportDue('off', null, $tue));
    }

    public function testOldBackupsArePrunedByConfiguredDays(): void
    {
        $this->settings('daily', true, 'admin@example.com', true, 2, 5);
        for ($i = 1; $i <= 20; $i++) {
            touch($this->dir . '/flyres-db-' . date('Y-m-d', strtotime("-$i days")) . '_0200.sql.gz');
        }
        touch($this->dir . '/fremd.txt');

        self::assertSame(0, $this->runBackup()->getStatusCode());
        // dazu bleibt je älterem Monat das letzte Backup (Monats-Backups, 10 Jahre)
        $older = [];
        for ($i = 5; $i <= 20; $i++) {
            $older[] = 'flyres-db-' . date('Y-m-d', strtotime("-$i days")) . '_0200.sql.gz';
        }
        $months = array_unique(array_map(fn ($n) => substr($n, 10, 7), $older));
        $monthly = count(array_diff($months, [date('Y-m'), date('Y-m', strtotime('-4 days'))]));
        self::assertCount(5 + $monthly, $this->backups(), 'heute + 4 Tage + Monats-Backups älterer Monate');
        self::assertFileExists($this->dir . '/fremd.txt', 'fremde Dateien bleiben');
        self::assertFileExists($this->dir . '/flyres-db-' . date('Y-m-d', strtotime('-4 days')) . '_0200.sql.gz');
    }

    public function testFailureAlarmsOncePerDayThenRecovers(): void
    {
        $this->failNextRuns();
        $tester = $this->runBackup();
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('FEHLGESCHLAGEN', $tester->getErrorOutput());
        $mail = self::getMailerMessage();
        self::assertStringContainsString('FEHLGESCHLAGEN', (string) $mail->getSubject());
        self::assertStringContainsString('nicht schreiben', (string) $mail->getTextBody());
        self::assertSame([], glob($this->dir . '/.*.part') ?: []);

        // zweiter Fehlversuch am selben Tag: keine weitere Fehler-Mail
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        self::assertSame(1, $this->runBackup()->getStatusCode());
        self::assertEmailCount(0);

        // klappt wieder -> Entwarnung
        chmod($this->dir, 0700);
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->settings('weekly');
        self::assertSame(0, $this->runBackup()->getStatusCode());
        self::assertEmailCount(1);
        self::assertStringContainsString('wieder OK', (string) self::getMailerMessage()->getSubject());
    }

    /** Das Backup prüft das Rechnungsarchiv: in Ordnung → Zeile im Bericht; verändert/fehlend → Alarm-Mail und Fehlercode. */
    public function testArchiveCheckReportsAndAlarms(): void
    {
        $tenant = $this->createTenant('Archivverein');
        $dir = static::getContainer()->getParameter('kernel.cache_dir') . '/invoices';
        (new \Symfony\Component\Filesystem\Filesystem())->remove($dir);
        try {
            $this->archiveCheck($tenant);
        } finally {
            // Testdatei immer wegräumen, sonst stört sie die Archivprüfung in anderen Tests
            (new \Symfony\Component\Filesystem\Filesystem())->remove($dir);
        }
    }

    /** Ablauf von testArchiveCheckReportsAndAlarms (ohne Aufräumen). */
    private function archiveCheck(\App\Entity\FresClient $tenant): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'inv');
        file_put_contents($tmp, '%PDF-1.4 Testrechnung');
        $archive = static::getContainer()->get(InvoiceArchive::class);
        $f = $archive->store(InvoiceArchive::pathFor($tenant->getId(), new \DateTimeImmutable('2025-03-01'), 'R250001.pdf'), $tmp);
        unlink($tmp);
        $conn = static::getContainer()->get('doctrine.dbal.default_connection');
        $insert = fn (string $nr, string $sha) => $conn->insert('fres_invoice', ['clientid' => $tenant->getId(), 'number' => $nr, 'doc_type' => 'R',
            'invoice_date' => '2025-03-01', 'net_total' => '10.00', 'gross_total' => '11.90', 'pdf_path' => $f['path'],
            'pdf_sha256' => $sha, 'pdf_bytes' => $f['bytes'], 'created_at' => '2026-12-16 10:00:00']);
        $insert('250001', $f['sha256']);

        $tester = $this->runBackup();
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Rechnungsarchiv: 1 Dateien', $tester->getDisplay());
        self::assertStringContainsString('alle vollstaendig und unveraendert', $tester->getDisplay());

        // zweiter Beleg zeigt auf dieselbe Datei, aber mit anderer Prüfsumme -> „verändert"
        $insert('250002', str_repeat('0', 64));
        $this->clearDir();   // Dateiname je Sekunde: nur die Datei des zweiten Laufs zählen
        @mkdir($this->dir, 0700, true);
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $tester = $this->runBackup();
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Rechnungsarchiv FEHLER', $tester->getErrorOutput());
        self::assertStringContainsString('Beleg 250002, PDF: Inhalt verändert', $tester->getDisplay());
        self::assertCount(1, $this->backups(), 'Datenbank-Backup trotzdem geschrieben');
        $subjects = array_map(fn ($m) => (string) $m->getSubject(), self::getMailerMessages());
        self::assertContains('FlyRes-Rechnungsarchiv FEHLER – ' . date('d.m.Y'), $subjects);
    }

    public function testWeeklyModeIsQuietOnOkWhenReportWasSentThisWeek(): void
    {
        $this->settings('weekly');
        $this->state(['runs' => [['at' => date('Y-m-d') . ' 00:01', 'ok' => true, 'bytes' => 1, 'error' => null]], 'lastReport' => date('Y-m-d')]);

        self::assertSame(0, $this->runBackup()->getStatusCode());
        self::assertEmailCount(0);
        self::assertCount(2, json_decode((string) file_get_contents($this->stateFile), true)['runs'], 'Lauf vermerkt');
    }

    public function testErrorsCanBeLeftToTheReport(): void
    {
        $this->settings('monthly', false);
        $this->state(['runs' => [], 'lastReport' => date('Y-m-d')]);
        $this->failNextRuns();

        self::assertSame(1, $this->runBackup()->getStatusCode());
        self::assertEmailCount(0);
    }

    public function testReportOptionForcesSummaryWithMissedDays(): void
    {
        $this->settings('monthly');
        $this->state(['runs' => [
            ['at' => date('Y-m-d', strtotime('-3 days')) . ' 02:00', 'ok' => false, 'bytes' => 0, 'error' => 'Speicher voll'],
        ], 'lastReport' => date('Y-m-d', strtotime('-5 days'))]);

        $this->runBackup(['--sofort' => true, '--bericht' => true]);

        $body = (string) self::getMailerMessage()->getTextBody();
        self::assertStringContainsString('2 Laeufe, davon 1 OK und 1 fehlgeschlagen', $body);
        self::assertStringContainsString('an 4 von 5 Tagen entstand kein Backup', $body);
        self::assertStringContainsString('Speicher voll', $body);
    }

    public function testCurrentSettingsWinAndAreRememberedForWhenTheDatabaseIsDown(): void
    {
        $this->state(['runs' => [], 'lastReport' => date('Y-m-d'),
            'settings' => ['mail' => 'notfall@example.com', 'mode' => 'weekly', 'errors' => true]]);
        $this->settings('weekly', true, 'admin@example.com');
        $this->failNextRuns();

        self::assertSame(1, $this->runBackup()->getStatusCode());
        self::assertEmailAddressContains(self::getMailerMessage(), 'To', 'admin@example.com', 'aktuelle Einstellung gewinnt');
        $state = json_decode((string) file_get_contents($this->stateFile), true);
        self::assertSame('admin@example.com', $state['settings']['mail'], 'fuer den Notfall gemerkt');
        self::assertSame(2, $state['settings']['hour']);
    }

    public function testNoRecipientMeansNoMail(): void
    {
        $this->settings('daily', true, '');
        self::assertSame(0, $this->runBackup()->getStatusCode());
        self::assertEmailCount(0);
    }

    public function testBackupTabSaveRunAndDownloadAreGlobalAdminOnly(): void
    {
        $t = $this->createTenant('Einstellverein');
        $origin = ['HTTP_ORIGIN' => 'http://localhost'];
        $this->loginAs($this->createUser($t, 'sys2', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']));
        $this->client->request('POST', '/web/system/backup-einstellungen', ['report_mode' => 'off'], [], $origin);
        self::assertSame(403, $this->client->getResponse()->getStatusCode(), 'nur Global-Admin');
        $this->client->request('POST', '/web/system/backup/jetzt', [], [], $origin);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/web/system/backup');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->loginAs($this->createUser($t, 'global2', ['ROLE_PILOT', 'ROLE_GLOBAL_ADMIN']));
        $this->client->request('GET', '/web/system?tab=backup');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSelectorExists('input[name=report_mail][value="admin@example.com"]');
        self::assertSelectorExists('select[name=hour] option[value="2"][selected]');
        self::assertSelectorExists('input[name=keep][value="14"]');
        self::assertSelectorExists('select[name=keep_unit] option[value=d][selected]');
        self::assertSelectorExists('input[name=enabled][checked]');

        // speichern
        $this->client->request('POST', '/web/system/backup-einstellungen', ['enabled' => '1', 'hour' => '1', 'keep' => '2', 'keep_unit' => 'y',
            'report_mail' => ' chef@example.com ', 'report_mode' => 'monthly'], [], $origin);
        self::assertResponseRedirects('/web/system?tab=backup');
        $s = static::getContainer()->get(BackupSettings::class);
        self::assertSame([true, 1, [2, 'y'], 'chef@example.com', 'monthly', false],
            [$s->enabled(), $s->hour(), $s->keep(), $s->reportMail(), $s->reportMode(), $s->reportErrors()]);

        // ungueltig -> nichts gespeichert
        $this->client->request('POST', '/web/system/backup-einstellungen', ['hour' => '25', 'keep' => '400', 'keep_unit' => 'd',
            'report_mail' => 'kein-mail', 'report_mode' => 'weekly'], [], $origin);
        $this->client->followRedirect();
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('gültige E-Mail-Adresse', $page);
        self::assertStringContainsString('1 bis 365 Tage', $page);
        self::assertTrue($s->enabled(), 'bei Fehler nichts gespeichert');
        self::assertSame([2, 'y'], $s->keep());

        // "Backup jetzt erstellen": Datei entsteht, keine Mail, als "von Hand" vermerkt
        $this->client->request('POST', '/web/system/backup/jetzt', [], [], $origin);
        self::assertResponseRedirects('/web/system?tab=backup');
        self::assertEmailCount(0);
        $files = $this->backups();
        self::assertCount(1, $files);
        $this->client->followRedirect();
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Backup erstellt', $page);
        self::assertStringContainsString('Rechnungsarchiv: 0 Dateien', $page, 'Ergebnis der Archivprüfung wird angezeigt');
        self::assertStringContainsString($files[0], $page);
        self::assertStringContainsString('von Hand', $page);

        // herunterladen
        $this->client->request('GET', '/web/system/backup/datei/' . $files[0]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(file_get_contents($this->dir . '/' . $files[0]), $this->client->getInternalResponse()->getContent());
        $this->client->request('GET', '/web/system/backup/datei/flyres-db-2001-01-01_0200.sql.gz');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'gibt es nicht');
        $this->client->request('GET', '/web/system/backup/datei/..%2F..%2F.env');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'nur Backup-Namen');

        // Direkt-Export gibt es weiterhin
        $this->client->request('GET', '/web/system/backup');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Einstellverein', (string) $this->client->getInternalResponse()->getContent());

        // ein Sys-Admin eines Mandanten darf die Datei nicht laden
        $this->loginAs($this->createUser($t, 'sys3', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']));
        $this->client->request('GET', '/web/system/backup/datei/' . $files[0]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }
}
