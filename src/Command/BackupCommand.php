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
 * 4. Meldung an BACKUP_REPORT_MAIL, einstellbar in .env:
 *      BACKUP_REPORT        = daily | weekly | monthly | off   (Standard: daily)
 *                             Bericht ueber alle Laeufe seit dem letzten Bericht;
 *                             weekly = erster Lauf der Woche (Mo), monthly = erster Lauf des Monats
 *      BACKUP_REPORT_ERRORS = 1 | 0  (Standard: 1) – bei einem Fehler SOFORT eine Mail,
 *                             und eine Entwarnung, sobald es wieder klappt
 *    Jeder Lauf wird in einer kleinen Statusdatei vermerkt (var/backup-tmp/state-<env>.json).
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
        #[Autowire('%env(default:backup_report_default:BACKUP_REPORT)%')] private readonly string $reportMode,
        #[Autowire('%env(bool:default:backup_report_errors_default:BACKUP_REPORT_ERRORS)%')] private readonly bool $reportErrors,
        #[Autowire('%mail_from%')] private readonly string $mailFrom,
        #[Autowire('%kernel.logs_dir%')] private readonly string $logsDir,
        #[Autowire('%kernel.project_dir%/var/backup-tmp')] private readonly string $tmpDir,
        #[Autowire('%kernel.project_dir%/var/backup-tmp/state-%kernel.environment%.json')] private readonly string $stateFile,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('no-mail', null, InputOption::VALUE_NONE, 'Keine Mail (zum Ausprobieren von Hand)')
            ->addOption('bericht', null, InputOption::VALUE_NONE, 'Bericht jetzt schicken, egal ob er faellig ist');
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
            $this->notify($input, $output, true, (int) filesize($enc), null, $report);

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $this->audit->log('backup.run', ['ok' => false, 'error' => $msg], 'app:backup');
            $output->writeln('<error>Backup FEHLGESCHLAGEN: ' . $msg . '</error>');
            $this->notify($input, $output, false, 0, $msg, $report);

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

    /**
     * Vermerkt den Lauf und entscheidet, welche Mail rausgeht:
     *  - Fehler + BACKUP_REPORT_ERRORS  -> sofort Fehler-Mail
     *  - wieder OK nach Fehler + _ERRORS -> Entwarnung
     *  - Bericht faellig (daily/weekly/monthly) -> Bericht ueber alle Laeufe seit dem letzten Bericht
     * Treffen mehrere zusammen, geht EINE Mail raus.
     */
    private function notify(InputInterface $input, OutputInterface $output, bool $ok, int $bytes, ?string $error, array $details): void
    {
        $state   = $this->loadState();
        $prevOk  = $state['runs'] ? (bool) end($state['runs'])['ok'] : true;
        $state['runs'][] = ['at' => date('Y-m-d H:i'), 'ok' => $ok, 'bytes' => $bytes, 'error' => $error];
        $state['runs']   = array_slice($state['runs'], -100);

        $mode      = in_array($this->reportMode, ['daily', 'weekly', 'monthly', 'off'], true) ? $this->reportMode : 'daily';
        $reportDue = $input->getOption('bericht') || self::reportDue($mode, $state['lastReport'] ?? null, new \DateTimeImmutable());
        $alarm     = !$ok && $this->reportErrors;
        $recovered = $ok && !$prevOk && $this->reportErrors;

        $parts = [];
        if (!$ok) {
            $parts[] = "Das Backup heute Nacht ist NICHT durchgelaufen.\n\nFehler: " . $error
                . ($details ? "\n\nBis dahin erledigt:\n" . implode("\n", $details) : '')
                . "\n\nHinweise zur Fehlersuche: docs/backup.md (Abschnitt Fehlersuche)";
        } elseif ($recovered) {
            $parts[] = "Entwarnung: Das Backup laeuft wieder.\n\n" . implode("\n", $details);
        } elseif ($reportDue) {
            $parts[] = "Letzter Lauf:\n" . implode("\n", $details);
        }
        if ($reportDue) {
            $parts[] = self::summary($state['runs'], $state['lastReport'] ?? null);
        }

        if ($alarm || $recovered || $reportDue) {
            $label   = ['daily' => 'Tagesbericht', 'weekly' => 'Wochenbericht', 'monthly' => 'Monatsbericht', 'off' => 'Bericht'][$mode];
            $subject = match (true) {
                !$ok       => 'FlyRes-Backup FEHLGESCHLAGEN – ' . date('d.m.Y'),
                $recovered => 'FlyRes-Backup wieder OK – ' . date('d.m.Y'),
                default    => 'FlyRes-Backup OK – ' . $label . ' ' . date('d.m.Y'),
            };
            $sent = $this->mail($input, $subject, implode("\n\n----------------------------------------\n\n", $parts)
                . "\n\n(Einstellung: Bericht " . $mode . ', Fehler sofort melden: ' . ($this->reportErrors ? 'ja' : 'nein') . ')');
            $output->writeln($sent ? 'Mail verschickt: ' . $subject : 'Mail faellig, aber nicht verschickt (--no-mail oder keine BACKUP_REPORT_MAIL): ' . $subject);
            if ($sent && $reportDue) {
                $state['lastReport'] = date('Y-m-d');   // nicht verschickt -> beim naechsten Lauf nachholen
            }
        }
        $this->saveState($state);
    }

    /** Ist der Bericht faellig? weekly = erster Lauf einer neuen Kalenderwoche, monthly = eines neuen Monats. */
    public static function reportDue(string $mode, ?string $lastReport, \DateTimeImmutable $now): bool
    {
        if ($mode === 'off') {
            return false;
        }
        if ($lastReport === null || $mode === 'daily') {
            return true;
        }
        $last = new \DateTimeImmutable($lastReport);

        return $mode === 'weekly' ? $last->format('o-W') !== $now->format('o-W') : $last->format('Y-m') !== $now->format('Y-m');
    }

    /** Zusammenfassung aller Laeufe seit dem letzten Bericht, inkl. Naechte ganz ohne Lauf. */
    public static function summary(array $runs, ?string $lastReport): string
    {
        $from   = $lastReport ? (new \DateTimeImmutable($lastReport))->modify('+1 day') : null;
        $period = array_values(array_filter($runs, fn ($r) => $from === null || substr($r['at'], 0, 10) >= $from->format('Y-m-d')));
        $okRuns = array_filter($period, fn ($r) => $r['ok']);
        $failed = array_filter($period, fn ($r) => !$r['ok']);

        $lines = [sprintf('Seit %s: %d Laeufe, davon %d OK und %d fehlgeschlagen.',
            $from ? $from->format('d.m.Y') : 'Beginn der Aufzeichnung', count($period), count($okRuns), count($failed))];

        if ($from !== null) {
            $days   = (int) $from->diff(new \DateTimeImmutable('today'))->days + 1;
            $ranOn  = count(array_unique(array_map(fn ($r) => substr($r['at'], 0, 10), $period)));
            if ($ranOn < $days) {
                $lines[] = sprintf('ACHTUNG: an %d von %d Tagen lief gar kein Backup – geplante Aufgabe in Plesk pruefen.', $days - $ranOn, $days);
            }
        }
        foreach ($failed as $r) {
            $lines[] = '  Fehler ' . $r['at'] . ': ' . $r['error'];
        }
        if ($okRuns) {
            $last    = end($okRuns);
            $lines[] = 'Letztes erfolgreiches Backup: ' . $last['at'] . ' (' . self::mb($last['bytes']) . ')';
        }

        return "Zusammenfassung:\n" . implode("\n", $lines);
    }

    private function loadState(): array
    {
        $data = is_file($this->stateFile) ? json_decode((string) file_get_contents($this->stateFile), true) : null;

        return is_array($data) ? $data + ['runs' => []] : ['runs' => []];
    }

    private function saveState(array $state): void
    {
        if (!is_dir(dirname($this->stateFile))) {
            @mkdir(dirname($this->stateFile), 0700, true);
        }
        @file_put_contents($this->stateFile, json_encode($state, JSON_PRETTY_PRINT));
    }

    private function mail(InputInterface $input, string $subject, string $text): bool
    {
        if ($input->getOption('no-mail') || !$this->reportMail) {
            return false;
        }
        try {
            $this->mailer->send((new Email())->from($this->mailFrom)->to($this->reportMail)->subject($subject)->text($text));

            return true;
        } catch (\Throwable $e) {
            error_log('FlyRes: Backup-Mail fehlgeschlagen: ' . $e->getMessage());

            return false;
        }
    }

    private static function mb(int|float $bytes): string
    {
        return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }
}
