<?php

namespace App\Command;

use App\Backup\BackupCrypto;
use App\Backup\BackupLog;
use App\Backup\BackupSettings;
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
 * 1. Datenbank komplett exportieren (SqlDumper), komprimieren, nach /db hochladen – verschluesselt,
 *    falls im System-Bereich ein Schluessel erzeugt wurde (optional, ab Werk aus wie bei Plesk).
 * 2. Audit-Logs (var/log/audit-YYYY-MM-DD.log) abgeschlossener Tage, die noch fehlen, nach /audit.
 * 3. Alte Datenbank-Backups nach RetentionPolicy loeschen (Audit-Logs bleiben alle).
 * 4. Meldung per Mail, einstellbar im System-Bereich, Reiter "Backup" (BackupSettings):
 *      Empfaenger; Bericht taeglich | woechentlich | monatlich | aus (Standard: taeglich)
 *        = Bericht ueber alle Laeufe seit dem letzten Bericht;
 *          woechentlich = erster Lauf der Woche (Mo), monatlich = erster Lauf des Monats
 *      Fehler sofort melden (Standard: ja) – bei einem Fehler SOFORT eine Mail,
 *        und eine Entwarnung, sobald es wieder klappt
 *    Jeder Lauf wird vermerkt (BackupLog, var/backup-tmp/state-<env>.json).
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
        private readonly BackupSettings $settings,
        private readonly BackupLog $log,
        #[Autowire('%mail_from%')] private readonly string $mailFrom,
        #[Autowire('%kernel.logs_dir%')] private readonly string $logsDir,
        #[Autowire('%kernel.project_dir%/var/backup-tmp')] private readonly string $tmpDir,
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
            // Verschluesselung ist optional: nur wenn im System-Bereich ein Schluessel erzeugt wurde
            $publicKey = $this->settings->publicKey();
            $encrypt   = $publicKey !== '';
            foreach ($encrypt ? ['sodium', 'zlib', 'curl'] : ['zlib', 'curl'] as $ext) {
                if (!extension_loaded($ext)) {
                    throw new \RuntimeException("PHP-Erweiterung \"$ext\" fehlt auf dem Server.");
                }
            }
            $suffix = $encrypt ? '.enc' : '';
            if (!is_dir($this->tmpDir) && !mkdir($this->tmpDir, 0700, true) && !is_dir($this->tmpDir)) {
                throw new \RuntimeException('Arbeitsordner ' . $this->tmpDir . ' laesst sich nicht anlegen.');
            }
            $lock = fopen($this->tmpDir . '/backup.lock', 'c');
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Ein anderes Backup laeuft gerade noch.');
            }

            // 1. Datenbank
            $stamp = date('Y-m-d_Hi');
            $name  = 'flyres-db-' . $stamp . '.sql.gz' . $suffix;
            $gz    = $files[] = $this->tmpDir . '/db-' . $stamp . '.sql.gz';
            $enc   = $encrypt ? ($files[] = $this->tmpDir . '/' . $name) : $gz;
            $raw   = 0;
            $out   = gzopen($gz, 'wb6');
            $stats = SqlDumper::dump($this->conn, static function (string $s) use ($out, &$raw) { $raw += strlen($s); gzwrite($out, $s); });
            gzclose($out);
            if ($encrypt) {
                BackupCrypto::encryptFile($gz, $enc, $publicKey);
            }
            $this->storage->upload($enc, '/db/' . $name);
            $report[] = sprintf('Datenbank: %d Tabellen, %s Zeilen, %s -> %s %s',
                $stats['tables'], number_format($stats['rows'], 0, ',', '.'), self::mb($raw), self::mb(filesize($enc)),
                $encrypt ? 'verschluesselt' : 'komprimiert (unverschluesselt)');
            $report[] = 'Datei: /db/' . $name;

            // 2. Audit-Logs abgeschlossener Tage, die in Dropbox noch fehlen
            $have = array_flip($this->storage->listNames('/audit'));
            $today = date('Y-m-d');
            $sent  = 0;
            foreach (glob($this->logsDir . '/audit-*.log') ?: [] as $log) {
                if (!preg_match('/audit-(\d{4}-\d{2}-\d{2})\.log$/', $log, $m) || $m[1] >= $today) {
                    continue;   // heutiger Tag ist noch nicht abgeschlossen -> naechste Nacht
                }
                $base   = 'audit-' . $m[1] . '.log.gz';
                $target = $base . $suffix;
                if (isset($have[$base]) || isset($have[$base . '.enc'])) {
                    continue;
                }
                $agz  = $files[] = $this->tmpDir . '/' . $base;
                $aenc = $encrypt ? ($files[] = $this->tmpDir . '/' . $target) : $agz;
                file_put_contents($agz, gzencode((string) file_get_contents($log), 6));
                if ($encrypt) {
                    BackupCrypto::encryptFile($agz, $aenc, $publicKey);
                }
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
            // auf den Fehlerkanal, damit Plesk ("Benachrichtigen: Nur Fehler") ebenfalls meldet
            $err = $output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $err->writeln('<error>Backup FEHLGESCHLAGEN: ' . $msg . '</error>');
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
     *  - Fehler + "Fehler sofort melden"         -> sofort Fehler-Mail
     *  - wieder OK nach Fehler + "sofort melden" -> Entwarnung
     *  - Bericht faellig (daily/weekly/monthly) -> Bericht ueber alle Laeufe seit dem letzten Bericht
     * Treffen mehrere zusammen, geht EINE Mail raus.
     */
    private function notify(InputInterface $input, OutputInterface $output, bool $ok, int $bytes, ?string $error, array $details): void
    {
        $state   = $this->log->load();
        $prevOk  = $state['runs'] ? (bool) end($state['runs'])['ok'] : true;
        $state['runs'][] = ['at' => date('Y-m-d H:i'), 'ok' => $ok, 'bytes' => $bytes, 'error' => $error];
        $state['runs']   = array_slice($state['runs'], -100);

        try {
            $state['settings'] = [
                'mail'   => $this->settings->reportMail(),
                'mode'   => $this->settings->reportMode(),
                'errors' => $this->settings->reportErrors(),
            ];
        } catch (\Throwable) {
            // Datenbank nicht erreichbar: mit den zuletzt gelesenen Einstellungen trotzdem melden
            $state['settings'] ??= ['mail' => '', 'mode' => 'daily', 'errors' => true];
        }
        ['mail' => $reportMail, 'mode' => $mode, 'errors' => $reportErrors] = $state['settings'];
        $mode = isset(BackupSettings::REPORT_MODES[$mode]) ? $mode : 'daily';
        $reportDue = $input->getOption('bericht') || self::reportDue($mode, $state['lastReport'] ?? null, new \DateTimeImmutable());
        $alarm     = !$ok && $reportErrors;
        $recovered = $ok && !$prevOk && $reportErrors;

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
            $sent = $this->mail($input, $reportMail, $subject, implode("\n\n----------------------------------------\n\n", $parts)
                . "\n\n(Einstellung im System-Bereich, Reiter Backup: Bericht " . BackupSettings::REPORT_MODES[$mode]
                . ', Fehler sofort melden: ' . ($reportErrors ? 'ja' : 'nein') . ')');
            $output->writeln($sent ? 'Mail verschickt: ' . $subject : 'Mail faellig, aber nicht verschickt (--no-mail oder kein Empfaenger eingetragen): ' . $subject);
            if ($sent && $reportDue) {
                $state['lastReport'] = date('Y-m-d');   // nicht verschickt -> beim naechsten Lauf nachholen
            }
        }
        $this->log->save($state);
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

    private function mail(InputInterface $input, string $to, string $subject, string $text): bool
    {
        if ($input->getOption('no-mail') || $to === '') {
            return false;
        }
        try {
            $this->mailer->send((new Email())->from($this->mailFrom)->to($to)->subject($subject)->text($text));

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
