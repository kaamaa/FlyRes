<?php

namespace App\Backup;

use App\Service\SettingsStore;

/**
 * Alles zum Backup, gepflegt im System-Bereich (Reiter "Backup"), gespeichert in fres_setting:
 *  - Meldungen: Empfaenger, Bericht-Rhythmus, Fehler sofort. Ohne Eintrag: taeglicher Bericht +
 *    Fehler sofort, aber keine Mail, solange kein Empfaenger eingetragen ist.
 *  - Oeffentlicher Schluessel (das "Schloss"). Der geheime Schluessel wird nie gespeichert.
 *  - Dropbox: App key, Refresh-Token (Zugriff nur auf den App-Ordner), Kontoname zur Anzeige.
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
    private const KEY_PUBLIC = 'backup.public_key';
    private const KEY_DBX_APP = 'backup.dropbox_app_key';
    private const KEY_DBX_TOKEN = 'backup.dropbox_refresh_token';
    private const KEY_DBX_ACCOUNT = 'backup.dropbox_account';

    /**
     * Die Dropbox-App "FlyRes-Backup" (App-Ordner, angelegt 2026-12-15 im Dropbox-Konto der Flugschule).
     * Fest eingebaut wie bei Plesk, damit "Mit Dropbox verbinden" ein Klick ist. Der App key ist
     * kein Geheimnis (steht in jeder Anmelde-Adresse); ein App secret wird bei PKCE nicht gebraucht.
     * In der App muss als Weiterleitungs-URI .../web/system/backup/dropbox-verbunden eingetragen sein.
     */
    public const DROPBOX_APP_KEY = 'j01y7gatrtk1w1m';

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

    public function publicKey(): string
    {
        return $this->store->get(self::KEY_PUBLIC);
    }

    /** @return array{value:string, at:string, by:?string}|null wann/von wem das Schloss erzeugt wurde */
    public function publicKeyMeta(): ?array
    {
        return $this->store->meta(self::KEY_PUBLIC);
    }

    public function setPublicKey(string $publicKey, ?string $by): void
    {
        $this->store->set(self::KEY_PUBLIC, $publicKey, $by);
    }

    public function dropboxAppKey(): string
    {
        return $this->store->get(self::KEY_DBX_APP, self::DROPBOX_APP_KEY);
    }

    /** Verschluesselung aus: Schloss entfernen. Kuenftige Backups gehen unverschluesselt raus. */
    public function clearPublicKey(): void
    {
        $this->store->delete(self::KEY_PUBLIC);
    }

    public function dropboxRefreshToken(): string
    {
        return $this->store->get(self::KEY_DBX_TOKEN);
    }

    public function dropboxAccount(): string
    {
        return $this->store->get(self::KEY_DBX_ACCOUNT);
    }

    /** @return array{value:string, at:string, by:?string}|null wann/von wem verbunden */
    public function dropboxMeta(): ?array
    {
        return $this->store->meta(self::KEY_DBX_TOKEN);
    }

    public function setDropbox(string $appKey, string $refreshToken, string $account, ?string $by): void
    {
        $this->store->set(self::KEY_DBX_APP, $appKey, $by);
        $this->store->set(self::KEY_DBX_TOKEN, $refreshToken, $by);
        $this->store->set(self::KEY_DBX_ACCOUNT, $account, $by);
    }

    /** Trennt die Verbindung; der App key bleibt fuer ein erneutes Verbinden stehen. */
    public function clearDropbox(): void
    {
        $this->store->delete(self::KEY_DBX_TOKEN);
        $this->store->delete(self::KEY_DBX_ACCOUNT);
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
