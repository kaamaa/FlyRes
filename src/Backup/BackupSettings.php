<?php

namespace App\Backup;

use App\Service\SettingsStore;

/**
 * Einstellungen der Backup-Meldungen, gepflegt im System-Bereich (Reiter "Backup"),
 * gespeichert in fres_setting. Ohne Eintrag gilt: taeglicher Bericht + Fehler sofort,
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

    private const KEY_MAIL   = 'backup.report_mail';
    private const KEY_MODE   = 'backup.report_mode';
    private const KEY_ERRORS = 'backup.report_errors';

    public function __construct(private readonly SettingsStore $store)
    {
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
    public function save(string $mail, string $mode, bool $errors, ?string $by): array
    {
        $mail = trim($mail);
        $errs = [];
        if ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL) === false) {
            $errs[] = 'Bitte eine gültige E-Mail-Adresse eintragen (eine Adresse).';
        }
        if (!isset(self::REPORT_MODES[$mode])) {
            $errs[] = 'Bitte einen Bericht-Rhythmus auswählen.';
        }
        if ($errs) {
            return $errs;
        }
        $this->store->set(self::KEY_MAIL, $mail, $by);
        $this->store->set(self::KEY_MODE, $mode, $by);
        $this->store->set(self::KEY_ERRORS, $errors ? '1' : '0', $by);

        return [];
    }
}
