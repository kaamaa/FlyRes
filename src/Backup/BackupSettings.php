<?php

namespace App\Backup;

use App\Service\SettingsStore;

/**
 * Alles zum Backup, gepflegt im System-Bereich (Reiter "Backup"), gespeichert in fres_setting.
 * Ohne Eintrag gilt: Backup an, 02:00 Uhr, 14 Tage aufbewahren, taeglicher Bericht + Fehler sofort –
 * aber keine Mail, solange kein Empfaenger eingetragen ist.
 */
final class BackupSettings
{
    public const REPORT_MODES = [
        'daily'   => 'Täglich',
        'weekly'  => 'Wöchentlich (montags)',
        'monthly' => 'Monatlich (am 1.)',
        'off'     => 'Kein Bericht',
    ];
    public const DEFAULT_HOUR = 2;
    public const DEFAULT_KEEP = 14;
    public const MAX_KEEP = 90;

    private const KEY_ENABLED = 'backup.enabled';
    private const KEY_HOUR    = 'backup.hour';
    private const KEY_KEEP    = 'backup.keep_days';
    private const KEY_MAIL    = 'backup.report_mail';
    private const KEY_MODE    = 'backup.report_mode';
    private const KEY_ERRORS  = 'backup.report_errors';

    public function __construct(private readonly SettingsStore $store)
    {
    }

    public function enabled(): bool
    {
        return $this->store->get(self::KEY_ENABLED, '1') === '1';
    }

    /** Volle Stunde (0–23), ab der das taegliche Backup laeuft. */
    public function hour(): int
    {
        $h = $this->store->get(self::KEY_HOUR, (string) self::DEFAULT_HOUR);

        return ctype_digit($h) && (int) $h <= 23 ? (int) $h : self::DEFAULT_HOUR;
    }

    /** Wie viele Backup-Tage auf dem Server bleiben. */
    public function keepDays(): int
    {
        $d = $this->store->get(self::KEY_KEEP, (string) self::DEFAULT_KEEP);

        return ctype_digit($d) && (int) $d >= 1 && (int) $d <= self::MAX_KEEP ? (int) $d : self::DEFAULT_KEEP;
    }

    public function reportMail(): string
    {
        return $this->store->get(self::KEY_MAIL);
    }

    public function reportMode(): string
    {
        $mode = $this->store->get(self::KEY_MODE, 'daily');

        return isset(self::REPORT_MODES[$mode]) ? $mode : 'daily';
    }

    public function reportErrors(): bool
    {
        return $this->store->get(self::KEY_ERRORS, '1') === '1';
    }

    /** @return array{value:string, at:string, by:?string}|null wer zuletzt geaendert hat */
    public function lastChange(): ?array
    {
        return $this->store->meta(self::KEY_MODE);
    }

    /**
     * Prueft und speichert. Gibt Fehlermeldungen zurueck (leer = gespeichert).
     * @return list<string>
     */
    public function save(bool $enabled, string $hour, string $keep, string $mail, string $mode, bool $errors, ?string $by): array
    {
        $mail = trim($mail);
        $errs = [];
        if (!ctype_digit($hour) || (int) $hour > 23) {
            $errs[] = 'Bitte eine Uhrzeit auswählen.';
        }
        if (!ctype_digit(trim($keep)) || (int) $keep < 1 || (int) $keep > self::MAX_KEEP) {
            $errs[] = 'Aufbewahrung: bitte 1 bis ' . self::MAX_KEEP . ' Tage.';
        }
        if ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL) === false) {
            $errs[] = 'Bitte eine gültige E-Mail-Adresse eintragen (eine Adresse).';
        }
        if (!isset(self::REPORT_MODES[$mode])) {
            $errs[] = 'Bitte einen Bericht-Rhythmus auswählen.';
        }
        if ($errs) {
            return $errs;
        }
        $this->store->set(self::KEY_ENABLED, $enabled ? '1' : '0', $by);
        $this->store->set(self::KEY_HOUR, (string) (int) $hour, $by);
        $this->store->set(self::KEY_KEEP, (string) (int) trim($keep), $by);
        $this->store->set(self::KEY_MAIL, $mail, $by);
        $this->store->set(self::KEY_MODE, $mode, $by);
        $this->store->set(self::KEY_ERRORS, $errors ? '1' : '0', $by);

        return [];
    }
}
