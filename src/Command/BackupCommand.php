<?php

namespace App\Command;

use App\Backup\BackupCrypto;
use App\Backup\BackupStorage;
use App\Backup\RetentionPolicy;
use App\Backup\SqlDumper;
use App\Service\AuditLogger;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Naechtliches Backup (Plesk "Geplante Aufgaben", taeglich ca. 3 Uhr):
 *   php bin/console app:backup --env=prod
 *
 * 1. Datenbank komplett exportieren (SqlDumper), komprimieren, verschluesseln, nach /db hochladen.
 * 2. Audit-Logs (var/log/audit-YYYY-MM-DD.log) abgeschlossener Tage, die noch fehlen, nach /audit.
 * 3. Alte Datenbank-Backups nach RetentionPolicy loeschen (Audit-Logs bleiben alle).
 * 4. Kontrollmail an BACKUP_REPORT_MAIL – taeglich, bei Fehlern mit Fehlertext.
 * Auf dem Server bleibt nichts liegen: Zwischendateien werden immer geloescht.
 * Details und Wiederherstellung: docs/backup.md
 */
#[AsCommand(name: 'app:backup', description: 'Datenbank + Audit-Log verschluesselt nach Dropbox sichern, Kontrollmail schicken')]
final class BackupCommand extends Command
{
    public function __construct(
        private readonly Connection $conn,
        private readonly BackupStorage $storage,
        private readonly MailerInterface $mailer,
        private readonly AuditLogger $audit,
        #[Autowire('%env(default::BACKUP_PUBLIC_KEY)%')] private readonly ?string $publicKey,
        #[Autowire('%env(default::BACKUP_REPORT_MAIL)%')] private readonly ?string $reportMail,
        #[Autowire('%mail_from%')] private readonly string $mailFrom,
        #[Autowire('%kernel.logs_dir%')] private readonly string $logsDir,
        #[Autowire('%kernel.project_dir%/var/backup-tmp')] private readonly string $tmpDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('no-mail', null, InputOption::VALUE_NONE, 'Keine Kontrollmail (zum Ausprobieren von Hand)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $started = microtime(true);
        $report  = [];
        $files   = [];
        $lock    = null;

        try {
            foreach (['sodium', 'zlib', 'curl'] as $ext) {
                if (!extension_loaded($ext)) {
                    throw new \RuntimeException("PHP-Erweiterung \"$ext\" fehlt auf dem Server.");
                }
            }
            if (!$this->publicKey) {
                throw new \RuntimeException('BACKUP_PUBLIC_KEY fehlt in .env (docs/backup.md).');
            }
            if (!is_dir($this->tmpDir) && !mkdir($this->tmpDir, 0700, true) && !is_dir($this->tmpDir)) {
                throw new \RuntimeException('Arbeitsordner ' . $this->tmpDir . ' laesst sich nicht anlegen.');
            }
            $lock = fopen($this->tmpDir . '/backup.lock', 'c');
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Ein anderes Backup laeuft gerade noch.');
            }

            // 1. Datenbank
            $stamp = date('Y-m-d_Hi');
            $name  = 'flyres-db-' . $stamp . '.sql.gz.enc';
            $gz    = $files[] = $this->tmpDir . '/db-' . $stamp . '.sql.gz';
            $enc   = $files[] = $this->tmpDir . '/' . $name;
            $raw   = 0;
            $out   = gzopen($gz, 'wb6');
            $stats = SqlDumper::dump($this->conn, static function (string $s) use ($out, &$raw) { $raw += strlen($s); gzwrite($out, $s); });
            gzclose($out);
            BackupCrypto::encryptFile($gz, $enc, $this->publicKey);
            $this->storage->upload($enc, '/db/' . $name);
            $report[] = sprintf('Datenbank: %d Tabellen, %s Zeilen, %s -> %s verschluesselt',
                $stats['tables'], number_format($stats['rows'], 0, ',', '.'), self::mb($raw), self::mb(filesize($enc)));
            $report[] = 'Datei: /db/' . $name;

            // 2. Audit-Logs abgeschlossener Tage, die in Dropbox noch fehlen
            $have = array_flip($this->storage->listNames('/audit'));
            $today = date('Y-m-d');
            $sent  = 0;
            foreach (glob($this->logsDir . '/audit-*.log') ?: [] as $log) {
                if (!preg_match('/audit-(\d{4}-\d{2}-\d{2})\.log$/', $log, $m) || $m[1] >= $today) {
                    continue;   // heutiger Tag ist noch nicht abgeschlossen -> naechste Nacht
                }
                $target = 'audit-' . $m[1] . '.log.gz.enc';
                if (isset($have[$target])) {
                    continue;
                }
                $agz  = $files[] = $this->tmpDir . '/audit-' . $m[1] . '.log.gz';
                $aenc = $files[] = $this->tmpDir . '/' . $target;
                file_put_contents($agz, gzencode((string) file_get_contents($log), 6));
                BackupCrypto::encryptFile($agz, $aenc, $this->publicKey);
                $this->storage->upload($aenc, '/audit/' . $target);
                $sent++;
            }
            $report[] = sprintf('Audit-Log: %d neue Tagesdatei(en) gesichert, %d waren schon da', $sent, count($have));

            // 3. Aufraeumen nach Grossvater-Vater-Sohn
            $names  = $this->storage->listNames('/db');
            $delete = RetentionPolicy::toDelete($names);
            foreach ($delete as $old) {
                $this->storage->delete('/db/' . $old);
            }
            $report[] = sprintf('Aufbewahrung: %d Datenbank-Backups vorhanden, %d alte geloescht', count($names) - count($delete), count($delete));
            $report[] = sprintf('Dauer: %.1f s · Ziel: %s', microtime(true) - $started, $this->storage->describe());

            $this->audit->log('backup.run', ['ok' => true, 'file' => $name, 'bytes' => filesize($enc)], 'app:backup');
            $output->writeln($report);
            $this->mail($input, 'FlyRes-Backup OK – ' . date('d.m.Y') . ' (' . self::mb(filesize($enc)) . ')',
                "Das naechtliche Backup ist durchgelaufen.\n\n" . implode("\n", $report));

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $this->audit->log('backup.run', ['ok' => false, 'error' => $msg], 'app:backup');
            $output->writeln('<error>Backup FEHLGESCHLAGEN: ' . $msg . '</error>');
            $this->mail($input, 'FlyRes-Backup FEHLGESCHLAGEN – ' . date('d.m.Y'),
                "Das naechtliche Backup ist NICHT durchgelaufen.\n\nFehler: " . $msg
                . ($report ? "\n\nBis dahin erledigt:\n" . implode("\n", $report) : '')
                . "\n\nHinweise zur Fehlersuche: docs/backup.md");

            return Command::FAILURE;
        } finally {
            foreach ($files as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function mail(InputInterface $input, string $subject, string $text): void
    {
        if ($input->getOption('no-mail') || !$this->reportMail) {
            return;
        }
        try {
            $this->mailer->send((new Email())->from($this->mailFrom)->to($this->reportMail)->subject($subject)->text($text));
        } catch (\Throwable $e) {
            error_log('FlyRes: Backup-Kontrollmail fehlgeschlagen: ' . $e->getMessage());
        }
    }

    private static function mb(int|float $bytes): string
    {
        return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }
}
