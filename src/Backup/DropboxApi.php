<?php

namespace App\Backup;

/**
 * Duenne Schicht ueber die Dropbox-HTTP-API (nur PHP-curl, keine Zusatzbibliothek).
 *
 * Anmeldung wie bei Plesk per "Mit Dropbox verbinden" (OAuth mit PKCE): Es braucht nur den
 * App key der eigenen Dropbox-App, kein App secret. Ergebnis ist ein Refresh-Token, der nicht
 * ablaeuft; daraus wird je Lauf ein kurzlebiger Zugriffs-Token geholt.
 * In Tests ersetzt durch tests/Backup/FakeDropboxApi.php (send() ueberschrieben).
 */
class DropboxApi
{
    public const AUTHORIZE_URL = 'https://www.dropbox.com/oauth2/authorize';
    private const TOKEN_URL    = 'https://api.dropboxapi.com/oauth2/token';

    /** Adresse der Dropbox-Freigabeseite, auf die der Admin geschickt wird. */
    public function authorizeUrl(string $appKey, string $redirectUri, string $state, string $verifier): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id'             => $appKey,
            'response_type'         => 'code',
            'token_access_type'     => 'offline',
            'redirect_uri'          => $redirectUri,
            'state'                 => $state,
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** Tauscht den Code aus der Rueckleitung gegen den dauerhaften Refresh-Token. */
    public function exchangeCode(string $appKey, string $code, string $verifier, string $redirectUri): string
    {
        $data = $this->send(self::TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
            'client_id'  => $appKey, 'redirect_uri' => $redirectUri,
        ]));

        return (string) ($data['refresh_token'] ?? throw new \RuntimeException('Dropbox hat keinen Refresh-Token geliefert.'));
    }

    public function accessToken(string $appKey, string $refreshToken): string
    {
        $data = $this->send(self::TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => $appKey,
        ]));

        return (string) ($data['access_token'] ?? throw new \RuntimeException('Dropbox hat keinen Zugriffs-Token geliefert.'));
    }

    /** Name + Mail des verbundenen Dropbox-Kontos (zur Anzeige im System-Bereich). */
    public function accountLabel(string $accessToken): string
    {
        $d = $this->rpc($accessToken, 'users/get_current_account', null) ?? [];

        return trim(($d['name']['display_name'] ?? '') . (isset($d['email']) ? ' (' . $d['email'] . ')' : ''));
    }

    public function revoke(string $accessToken): void
    {
        $this->rpc($accessToken, 'auth/token/revoke', null);
    }

    /** Aufruf eines RPC-Endpunkts (api.dropboxapi.com/2/...). */
    public function rpc(string $accessToken, string $endpoint, ?array $args, bool $allowNotFound = false): ?array
    {
        return $this->send('https://api.dropboxapi.com/2/' . $endpoint,
            ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
            $args === null ? 'null' : json_encode($args), null, null, $allowNotFound);
    }

    /** Datei hochladen (content.dropboxapi.com), ueberschreibt nie. */
    public function upload(string $accessToken, string $localFile, string $path): void
    {
        $size = (int) filesize($localFile);
        if ($size > 140 * 1024 * 1024) {
            throw new \RuntimeException('Backup ist groesser als 140 MB – Dropbox-Einzelupload reicht nicht mehr (Upload-Session noetig).');
        }
        $fh = fopen($localFile, 'rb');
        try {
            $this->send('https://content.dropboxapi.com/2/files/upload', [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/octet-stream',
                'Dropbox-API-Arg: ' . json_encode(['path' => $path, 'mode' => 'add', 'autorename' => false, 'mute' => true]),
            ], null, $fh, $size);
        } finally {
            fclose($fh);
        }
    }

    /**
     * Der eigentliche HTTP-Aufruf. Fehlertexte enthalten nie Zugangsdaten.
     * @param resource|null $fh
     */
    protected function send(string $url, array $headers, ?string $body, $fh = null, ?int $size = null, bool $allowNotFound = false): ?array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => 600,
        ];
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
            $msg = is_array($data) ? ($data['error_summary'] ?? $data['error_description'] ?? $data['error'] ?? '') : substr((string) $raw, 0, 200);
            throw new \RuntimeException(sprintf('Dropbox-Fehler %d bei %s: %s', $status, parse_url($url, PHP_URL_PATH), is_string($msg) ? $msg : json_encode($msg)));
        }

        return is_array($data) ? $data : [];
    }
}
