<?php

namespace App\Backup;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ablage in Dropbox ueber die HTTP-API (nur PHP-curl, keine Zusatzbibliothek).
 *
 * Die Dropbox-App hat nur Zugriff auf ihren eigenen Ordner ("App folder", z. B. /Apps/FlyRes-Backup),
 * nicht auf den Rest der Dropbox. Anmeldung per Refresh-Token (laeuft nicht ab); daraus wird je Lauf
 * ein kurzlebiger Zugriffs-Token geholt. Einrichtung: php bin/console app:backup:dropbox-auth
 * (siehe docs/backup.md).
 */
final class DropboxStorage implements BackupStorage
{
    private ?string $accessToken = null;

    public function __construct(
        #[Autowire('%env(default::BACKUP_DROPBOX_APP_KEY)%')] private readonly ?string $appKey,
        #[Autowire('%env(default::BACKUP_DROPBOX_APP_SECRET)%')] private readonly ?string $appSecret,
        #[Autowire('%env(default::BACKUP_DROPBOX_REFRESH_TOKEN)%')] private readonly ?string $refreshToken,
    ) {
    }

    public function describe(): string
    {
        return 'Dropbox (App-Ordner)';
    }

    public function upload(string $localFile, string $path): void
    {
        $size = filesize($localFile);
        if ($size > 140 * 1024 * 1024) {
            throw new \RuntimeException('Backup ist groesser als 140 MB – Dropbox-Einzelupload reicht nicht mehr (Upload-Session noetig).');
        }
        $fh = fopen($localFile, 'rb');
        try {
            $this->call('https://content.dropboxapi.com/2/files/upload', [
                'Content-Type: application/octet-stream',
                'Dropbox-API-Arg: ' . json_encode(['path' => $path, 'mode' => 'add', 'autorename' => false, 'mute' => true]),
            ], null, $fh, $size);
        } finally {
            fclose($fh);
        }
    }

    public function listNames(string $folder): array
    {
        $names  = [];
        $result = $this->call('https://api.dropboxapi.com/2/files/list_folder', ['Content-Type: application/json'],
            json_encode(['path' => $folder, 'limit' => 2000]), null, null, allowNotFound: true);
        while ($result !== null) {
            foreach ($result['entries'] ?? [] as $e) {
                if (($e['.tag'] ?? '') === 'file') {
                    $names[] = (string) $e['name'];
                }
            }
            $result = !empty($result['has_more'])
                ? $this->call('https://api.dropboxapi.com/2/files/list_folder/continue', ['Content-Type: application/json'], json_encode(['cursor' => $result['cursor']]))
                : null;
        }

        return $names;
    }

    public function delete(string $path): void
    {
        $this->call('https://api.dropboxapi.com/2/files/delete_v2', ['Content-Type: application/json'], json_encode(['path' => $path]));
    }

    private function token(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }
        if (!$this->appKey || !$this->appSecret || !$this->refreshToken) {
            throw new \RuntimeException('Dropbox ist nicht eingerichtet: BACKUP_DROPBOX_APP_KEY, _APP_SECRET und _REFRESH_TOKEN in .env setzen (docs/backup.md).');
        }
        $data = self::request('https://api.dropboxapi.com/oauth2/token', [], http_build_query([
            'grant_type' => 'refresh_token', 'refresh_token' => $this->refreshToken,
        ]), null, null, $this->appKey . ':' . $this->appSecret);

        return $this->accessToken = (string) ($data['access_token'] ?? throw new \RuntimeException('Dropbox hat keinen Zugriffs-Token geliefert.'));
    }

    /** Tauscht den einmaligen Code aus dem Browser gegen einen dauerhaften Refresh-Token (Einrichtung). */
    public static function exchangeCode(string $appKey, string $appSecret, string $code): string
    {
        $data = self::request('https://api.dropboxapi.com/oauth2/token', [], http_build_query([
            'grant_type' => 'authorization_code', 'code' => trim($code),
        ]), null, null, $appKey . ':' . $appSecret);

        return (string) ($data['refresh_token'] ?? throw new \RuntimeException('Dropbox hat keinen Refresh-Token geliefert.'));
    }

    private function call(string $url, array $headers, ?string $body, $fh = null, ?int $size = null, bool $allowNotFound = false): ?array
    {
        return self::request($url, array_merge(['Authorization: Bearer ' . $this->token()], $headers), $body, $fh, $size, null, $allowNotFound);
    }

    private static function request(string $url, array $headers, ?string $body, $fh, ?int $size, ?string $basicAuth = null, bool $allowNotFound = false): ?array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => 600,
        ];
        if ($basicAuth !== null) {
            $opts[CURLOPT_USERPWD] = $basicAuth;
        }
        if ($fh !== null) {
            $opts[CURLOPT_UPLOAD]        = true;
            $opts[CURLOPT_CUSTOMREQUEST] = 'POST';
            $opts[CURLOPT_INFILE]        = $fh;
            $opts[CURLOPT_INFILESIZE]    = $size;
        } else {
            $opts[CURLOPT_POSTFIELDS] = $body ?? '';
        }
        curl_setopt_array($ch, $opts);
        $raw    = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($ch);

        if ($raw === false) {
            throw new \RuntimeException('Dropbox nicht erreichbar: ' . $error);
        }
        $data = json_decode((string) $raw, true);
        if ($status === 409 && $allowNotFound && str_contains((string) ($data['error_summary'] ?? ''), 'not_found')) {
            return null;
        }
        if ($status >= 300) {
            // Fehlertext von Dropbox ohne Zugangsdaten weitergeben
            $msg = is_array($data) ? ($data['error_summary'] ?? $data['error_description'] ?? $data['error'] ?? '') : substr((string) $raw, 0, 200);
            throw new \RuntimeException(sprintf('Dropbox-Fehler %d bei %s: %s', $status, parse_url($url, PHP_URL_PATH), is_string($msg) ? $msg : json_encode($msg)));
        }

        return is_array($data) ? $data : [];
    }
}
