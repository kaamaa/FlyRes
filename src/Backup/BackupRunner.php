<?php

namespace App\Backup;

use App\Billing\InvoiceArchiveCheck;
use App\Service\AuditLogger;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Das Datenbank-Backup selbst – genutzt vom Zeitplan (app:backup, stuendlich aus Plesk) und vom
 * Button "Backup jetzt erstellen" im System-Bereich.
 *
 * 1. Ganze Datenbank exportieren (SqlDumper), komprimieren, als flyres-db-YYYY-MM-DD_HHMMSS.sql.gz in den
 *    Backup-Ordner auf dem Server legen (var/backups). Erst unter einem Zwischennamen schreiben und
 *    pruefen, dann in einem Schritt umbenennen – die Plesk-Sicherung sieht so nie eine halbe Datei.
 * 2. Aeltere Backups nach RetentionPolicy loeschen (Zeitraum im System-Bereich; das letzte Backup jedes
 *    Monats bleibt 10 Jahre).
 * 3. Rechnungsarchiv pruefen (InvoiceArchiveCheck): jede Belegdatei vorhanden, Pruefsumme stimmt.
 *    Ein Fehler dort laesst das Backup gelingen, meldet sich aber sofort per Mail (eigener Betreff).
 * 4. Lauf vermerken (BackupLog) und je nach Einstellung Mail schicken (nur bei Laeufen nach Zeitplan).
 * Nach Dropbox bringt die Dateien die Plesk-Datensicherung, die den FlyRes-Ordner ohnehin mitsichert.
 */
final class BackupRunner
{
    public const TRIGGER_PLAN = 'plan';
    public const TRIGGER_MANUAL = 'manuell';
    /** Schlaegt das Backup nach Zeitplan fehl, wird es in den Folgestunden so oft versucht. */
    public const MAX_TRIES_PER_DAY = 3;

    public function __construct(
        private readonly Connection $conn,
        private readonly MailerInterface $mailer,
        private readonly AuditLogger $audit,
        private readonly BackupSettings $settings,
        private readonly BackupLog $log,
        private readonly InvoiceArchiveCheck $archiveCheck,
        #[Autowire('%mail_from%')] private readonly string $mailFrom,
        #[Autowire('%app.backup_dir%')] private readonly string $dir,
        #[Autowire('%kernel.project_dir%/var/backup-tmp')] private readonly string $lockDir,
    ) {
    }

    /** Liefert den Backup-Ordner. */
    public function dir(): string
    {
        return $this->dir;
    }

    /** @return list<array{name:string, bytes:int, at:\DateTimeImmutable}> vorhandene Backups, neueste zuerst */
    public function files(): array
    {
        $out = [];
        foreach (is_dir($this->dir) ? scandir($this->dir) : [] as $name) {
            if (preg_match(RetentionPolicy::PATTERN, $name)) {
                $out[] = ['name' => $name, 'bytes' => (int) filesize($this->dir . '/' . $name),
                    'at' => (new \DateTimeImmutable())->setTimestamp((int) filemtime($this->dir . '/' . $name))];
            }
        }
        usort($out, fn ($a, $b) => strcmp($b['name'], $a['name']));

        return $out;
    }

    /** Pfad zu einem vorhandenen Backup – nur fuer gueltige Backup-Namen, nie fuer andere Dateien. */
    public function path(string $name): ?string
    {
        return preg_match(RetentionPolicy::PATTERN, $name) && is_file($this->dir . '/' . $name) ? $this->dir . '/' . $name : null;
    }

    /**
     * Ist das Backup nach Zeitplan jetzt dran? Ab der eingestellten Stunde, sofern heute noch keins
     * nach Zeitplan geklappt hat und noch nicht MAX_TRIES_PER_DAY Versuche fehlgeschlagen sind.
     * Von Hand erstellte Backups zaehlen nicht mit.
     */
    public static function isDue(array $runs, bool $enabled, int $hour, \DateTimeImmutable $now): bool
    {
        if (!$enabled || (int) $now->format('G') < $hour) {
            return false;
        }
        $today = array_filter($runs, fn ($r) => substr($r['at'], 0, 10) === $now->format('Y-m-d')
            && ($r['trigger'] ?? self::TRIGGER_PLAN) === self::TRIGGER_PLAN);
        foreach ($today as $r) {
            if ($r['ok']) {
                return false;
            }
        }

        return count($today) < self::MAX_TRIES_PER_DAY;
    }

    /**
     * Fuehrt ein Backup aus. Wirft nie; das Ergebnis steht im Rueckgabewert.
     * @return array{ok:bool, lines:list<string>, error:?string, file:?string}
     */
    public function run(string $trigger, bool $mail = true, bool $forceReport = false): array
    {
        $started = microtime(true);
        $lines   = [];
        $part    = null;
        $lock    = null;
        $name    = null;
        $bytes   = 0;

        try {
            if (!extension_loaded('zlib')) {
                throw new \RuntimeException('PHP-Erweiterung "zlib" fehlt auf dem Server.');
            }
            foreach ([$this->dir, $this->lockDir] as $d) {
                if (!is_dir($d) && !mkdir($d, 0700, true) && !is_dir($d)) {
                    throw new \RuntimeException('Ordner ' . $d . ' laesst sich nicht anlegen.');
                }
            }
            $lock = fopen($this->lockDir . '/backup.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Ein anderes Backup laeuft gerade noch.');
            }

            // 1. Datenbank -> Zwischendatei -> pruefen -> umbenennen
            $name = 'flyres-db-' . date('Y-m-d_His') . '.sql.gz';
            $part = $this->dir . '/.' . $name . '.part';
            $raw  = 0;
            $out  = @gzopen($part, 'wb6');
            if ($out === false) {
                throw new \RuntimeException('Backup-Datei laesst sich nicht schreiben (' . $this->dir . ').');
            }
            $stats = SqlDumper::dump($this->conn, static function (string $s) use ($out, &$raw) {
                $raw += strlen($s);
                if (gzwrite($out, $s) === false) {
                    throw new \RuntimeException('Schreiben fehlgeschlagen – Speicherplatz auf dem Server voll?');
                }
            });
            if (!gzclose($out)) {
                throw new \RuntimeException('Backup-Datei liess sich nicht abschliessen – Speicherplatz auf dem Server voll?');
            }
            if (self::gzipLength($part) !== $raw) {
                throw new \RuntimeException('Backup-Datei ist unvollstaendig – Speicherplatz auf dem Server voll?');
            }
            if (!rename($part, $this->dir . '/' . $name)) {
                throw new \RuntimeException('Backup-Datei laesst sich nicht umbenennen.');
            }
            $part  = null;
            $bytes = (int) filesize($this->dir . '/' . $name);
            $lines[] = sprintf('Datenbank: %d Tabellen, %s Zeilen, %s -> %s komprimiert',
                $stats['tables'], number_format($stats['rows'], 0, ',', '.'), self::mb($raw), self::mb($bytes));
            $lines[] = 'Datei: ' . $name;

            // 2. Aufraeumen
            [$amount, $unit] = $this->settings->keep();
            $names  = array_column($this->files(), 'name');
            $delete = RetentionPolicy::toDelete($names, $amount, $unit);
            foreach ($delete as $old) {
                @unlink($this->dir . '/' . $old);
            }
            $lines[] = sprintf('Aufbewahrung %s (dazu je Monat das letzte Backup fuer %d Jahre): %d Backups auf dem Server, %d alte geloescht',
                BackupSettings::keepLabel($amount, $unit), RetentionPolicy::MONTHLY_YEARS, count($names) - count($delete), count($delete));

            // 3. Rechnungsarchiv pruefen
            [$archiveLines, $archiveError] = $this->checkArchive();
            $lines = array_merge($lines, $archiveLines);
            $lines[] = sprintf('Dauer: %.1f s · Ablage: %s (kommt mit der Plesk-Sicherung nach Dropbox)', microtime(true) - $started, $this->dir);

            $this->audit->log('backup.run', ['ok' => true, 'file' => $name, 'bytes' => $bytes, 'trigger' => $trigger], 'app:backup');
            $lines = array_merge($lines, $this->record($trigger, true, $bytes, $name, null, $lines, $mail, $forceReport, $archiveError));

            return ['ok' => true, 'lines' => $lines, 'error' => null, 'file' => $name, 'archive' => $archiveError];
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            try {
                $this->audit->log('backup.run', ['ok' => false, 'error' => $msg, 'trigger' => $trigger], 'app:backup');
            } catch (\Throwable) {
            }
            $lines = array_merge($lines, $this->record($trigger, false, 0, null, $msg, $lines, $mail, $forceReport));

            return ['ok' => false, 'lines' => $lines, 'error' => $msg, 'file' => null, 'archive' => null];
        } finally {
            if ($part !== null && is_file($part)) {
                @unlink($part);
            }
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Prueft das Rechnungsarchiv.
     * @return array{0: list<string>, 1: ?string} Zeilen fuer den Bericht, Fehlertext (null = alles in Ordnung)
     */
    private function checkArchive(): array
    {
        try {
            $r = $this->archiveCheck->run();
        } catch (\Throwable $e) {
            return [['Rechnungsarchiv: Pruefung FEHLGESCHLAGEN – ' . $e->getMessage()], 'Pruefung fehlgeschlagen: ' . $e->getMessage()];
        }
        $lines = [sprintf('Rechnungsarchiv: %d Dateien (%s) geprueft, %s', $r['files'], self::mb($r['bytes']),
            $r['problems'] ? count($r['problems']) . ' FEHLER' : 'alle vollstaendig und unveraendert')];
        foreach (array_slice($r['problems'], 0, 50) as $p) {
            $lines[] = '  ' . $p;
        }
        if (count($r['problems']) > 50) {
            $lines[] = '  … und ' . (count($r['problems']) - 50) . ' weitere';
        }
        if ($r['unknown']) {
            $lines[] = sprintf('Rechnungsarchiv: %d Dateien ohne Beleg in der Datenbank (z. B. %s)', count($r['unknown']), implode(', ', array_slice($r['unknown'], 0, 3)));
        }

        return [$lines, $r['problems'] ? count($r['problems']) . ' Belegdateien fehlen oder sind veraendert' : null];
    }

    /**
     * Einstellungen fuer den Zeitplan. Ist die Datenbank nicht erreichbar, gelten die beim letzten Lauf
     * gemerkten – dann laeuft das Backup trotzdem an und meldet den Fehler.
     * @return array{enabled:bool, hour:int, mail:string, mode:string, errors:bool}
     */
    public function scheduleSettings(): array
    {
        $state = $this->log->load();
        try {
            return $this->readSettings();
        } catch (\Throwable) {
            return ($state['settings'] ?? []) + ['enabled' => true, 'hour' => BackupSettings::DEFAULT_HOUR,
                'mail' => '', 'mode' => 'daily', 'errors' => true];
        }
    }

    /** Laeufe (aelteste zuerst) und Datum des letzten Berichts. */
    public function state(): array
    {
        return $this->log->load();
    }

    /** Liest die Backup-Einstellungen aus der Datenbank. */
    private function readSettings(): array
    {
        return [
            'enabled' => $this->settings->enabled(),
            'hour'    => $this->settings->hour(),
            'mail'    => $this->settings->reportMail(),
            'mode'    => $this->settings->reportMode(),
            'errors'  => $this->settings->reportErrors(),
        ];
    }

    /**
     * Vermerkt den Lauf und entscheidet (nur bei Laeufen nach Zeitplan), welche Mail rausgeht:
     *  - Fehler + "Fehler sofort melden"         -> Fehler-Mail (hoechstens eine pro Tag)
     *  - wieder OK nach Fehler + "sofort melden" -> Entwarnung
     *  - Bericht faellig (daily/weekly/monthly) -> Bericht ueber alle Laeufe seit dem letzten Bericht
     *  - Rechnungsarchiv fehlerhaft + "sofort melden" -> Archiv-Alarm (hoechstens einer pro Tag)
     * Treffen mehrere zusammen, geht EINE Mail raus.
     * @return list<string> Hinweise fuer die Ausgabe
     */
    private function record(string $trigger, bool $ok, int $bytes, ?string $file, ?string $error, array $details, bool $mail, bool $forceReport, ?string $archiveError = null): array
    {
        $state = $this->log->load();
        $plan  = array_values(array_filter($state['runs'], fn ($r) => ($r['trigger'] ?? self::TRIGGER_PLAN) === self::TRIGGER_PLAN));
        $prevOk = $plan ? (bool) end($plan)['ok'] : true;
        $state['runs'][] = ['at' => date('Y-m-d H:i'), 'ok' => $ok, 'bytes' => $bytes, 'error' => $error, 'trigger' => $trigger, 'file' => $file, 'archive' => $archiveError];
        $state['runs']   = array_slice($state['runs'], -200);

        try {
            $state['settings'] = $this->readSettings();
        } catch (\Throwable) {
            $state['settings'] ??= ['enabled' => true, 'hour' => BackupSettings::DEFAULT_HOUR, 'mail' => '', 'mode' => 'daily', 'errors' => true];
        }
        ['mail' => $to, 'mode' => $mode, 'errors' => $reportErrors] = $state['settings'];
        $mode = isset(BackupSettings::REPORT_MODES[$mode]) ? $mode : 'daily';
        $out  = [];

        if ($trigger === self::TRIGGER_PLAN || $forceReport) {
            $isPlan    = $trigger === self::TRIGGER_PLAN;
            $reportDue = $forceReport || self::reportDue($mode, $state['lastReport'] ?? null, new \DateTimeImmutable());
            $alarm     = $isPlan && !$ok && $reportErrors && ($state['lastAlarm'] ?? '') !== date('Y-m-d');
            $recovered = $isPlan && $ok && !$prevOk && $reportErrors;
            $archAlarm = $isPlan && $archiveError !== null && $reportErrors && ($state['lastArchiveAlarm'] ?? '') !== date('Y-m-d');

            $parts = [];
            if ($archAlarm) {
                $parts[] = "ACHTUNG Rechnungsarchiv: " . $archiveError . ".\n\nDas Datenbank-Backup selbst ist in Ordnung."
                    . "\nBitte sofort klaeren – fehlende Dateien aus der Plesk-Sicherung (Dropbox) zurueckholen, docs/backup.md (Rechnungsarchiv).\n\n"
                    . implode("\n", $details);
            }
            if ($alarm) {
                $parts[] = "Das Backup ist NICHT durchgelaufen.\n\nFehler: " . $error
                    . ($details ? "\n\nBis dahin erledigt:\n" . implode("\n", $details) : '')
                    . "\n\nFlyRes versucht es heute noch bis zu " . self::MAX_TRIES_PER_DAY . " Mal (stuendlich)."
                    . "\nHinweise zur Fehlersuche: docs/backup.md (Abschnitt Fehlersuche)";
            } elseif ($recovered) {
                $parts[] = "Entwarnung: Das Backup laeuft wieder.\n\n" . implode("\n", $details);
            } elseif ($reportDue && $ok && !$archAlarm) {
                $parts[] = "Letzter Lauf:\n" . implode("\n", $details);
            }
            if ($reportDue) {
                $parts[] = self::summary($state['runs'], $state['lastReport'] ?? null);
            }

            if ($alarm || $recovered || $reportDue || $archAlarm) {
                $label   = ['daily' => 'Tagesbericht', 'weekly' => 'Wochenbericht', 'monthly' => 'Monatsbericht', 'off' => 'Bericht'][$mode];
                $subject = match (true) {
                    !$ok       => 'FlyRes-Backup FEHLGESCHLAGEN – ' . date('d.m.Y'),
                    $archAlarm => 'FlyRes-Rechnungsarchiv FEHLER – ' . date('d.m.Y'),
                    $recovered => 'FlyRes-Backup wieder OK – ' . date('d.m.Y'),
                    default    => 'FlyRes-Backup OK – ' . $label . ' ' . date('d.m.Y'),
                };
                $sent = $mail && $to !== '' && $this->mail($to, $subject, implode("\n\n----------------------------------------\n\n", $parts)
                    . "\n\n(Einstellung im System-Bereich, Reiter Backup: Bericht " . BackupSettings::REPORT_MODES[$mode]
                    . ', Fehler sofort melden: ' . ($reportErrors ? 'ja' : 'nein') . ')');
                $out[] = $sent ? 'Mail verschickt: ' . $subject : 'Mail faellig, aber nicht verschickt (--no-mail oder kein Empfaenger eingetragen): ' . $subject;
                if ($sent && $reportDue) {
                    $state['lastReport'] = date('Y-m-d');   // nicht verschickt -> beim naechsten Lauf nachholen
                }
                if ($sent && $alarm) {
                    $state['lastAlarm'] = date('Y-m-d');
                }
                if ($sent && $archAlarm) {
                    $state['lastArchiveAlarm'] = date('Y-m-d');
                }
            }
        }
        $this->log->save($state);

        return $out;
    }

    /** Ist der Bericht faellig? daily = erster Lauf des Tages, weekly = erster Lauf einer neuen Kalenderwoche, monthly = eines neuen Monats. */
    public static function reportDue(string $mode, ?string $lastReport, \DateTimeImmutable $now): bool
    {
        if ($mode === 'off') {
            return false;
        }
        if ($lastReport === null) {
            return true;
        }
        $last = new \DateTimeImmutable($lastReport);
        if ($mode === 'daily') {
            return $last->format('Y-m-d') !== $now->format('Y-m-d');   // hoechstens einer pro Tag (auch bei Wiederholungen)
        }

        return $mode === 'weekly' ? $last->format('o-W') !== $now->format('o-W') : $last->format('Y-m') !== $now->format('Y-m');
    }

    /** Zusammenfassung aller Laeufe seit dem letzten Bericht, inkl. Tagen ganz ohne Backup. */
    public static function summary(array $runs, ?string $lastReport): string
    {
        $from   = $lastReport ? (new \DateTimeImmutable($lastReport))->modify('+1 day') : null;
        $period = array_values(array_filter($runs, fn ($r) => $from === null || substr($r['at'], 0, 10) >= $from->format('Y-m-d')));
        $okRuns = array_filter($period, fn ($r) => $r['ok']);
        $failed = array_filter($period, fn ($r) => !$r['ok']);

        $lines = [sprintf('Seit %s: %d Laeufe, davon %d OK und %d fehlgeschlagen.',
            $from ? $from->format('d.m.Y') : 'Beginn der Aufzeichnung', count($period), count($okRuns), count($failed))];

        if ($from !== null) {
            $days  = (int) $from->diff(new \DateTimeImmutable('today'))->days + 1;
            $okOn  = count(array_unique(array_map(fn ($r) => substr($r['at'], 0, 10), $okRuns)));
            if ($okOn < $days) {
                $lines[] = sprintf('ACHTUNG: an %d von %d Tagen entstand kein Backup – geplante Aufgabe in Plesk pruefen.', $days - $okOn, $days);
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

    /** Laenge des entpackten Inhalts; eine abgeschnittene oder defekte Datei liefert weniger (oder -1). */
    private static function gzipLength(string $file): int
    {
        $h = @gzopen($file, 'rb');
        if ($h === false) {
            return -1;
        }
        $len = 0;
        while (!gzeof($h)) {
            $chunk = @gzread($h, 1 << 20);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $len += strlen($chunk);
        }
        gzclose($h);

        return $len;
    }

    private function mail(string $to, string $subject, string $text): bool
    {
        try {
            $this->mailer->send((new Email())->from($this->mailFrom)->to($to)->subject($subject)->text($text));

            return true;
        } catch (\Throwable $e) {
            error_log('FlyRes: Backup-Mail fehlgeschlagen: ' . $e->getMessage());

            return false;
        }
    }

    public static function mb(int|float $bytes): string
    {
        return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }
}
