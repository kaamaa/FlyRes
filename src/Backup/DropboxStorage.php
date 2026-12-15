<?php

namespace App\Backup;

/**
 * Ablage der Backups im Dropbox-App-Ordner (z. B. /Apps/FlyRes-Backup).
 * Die App kommt nur an ihren eigenen Ordner, nicht an den Rest der Dropbox.
 * Verbunden wird im System-Bereich, Reiter "Backup" ("Mit Dropbox verbinden").
 */
final class DropboxStorage implements BackupStorage
{
    private ?string $accessToken = null;

    public function __construct(
        private readonly DropboxApi $api,
        private readonly BackupSettings $settings,
    ) {
    }

    public function describe(): string
    {
        $account = $this->settings->dropboxAccount();

        return 'Dropbox (App-Ordner' . ($account !== '' ? ', ' . $account : '') . ')';
    }

    public function upload(string $localFile, string $path): void
    {
        $this->api->upload($this->token(), $localFile, $path);
    }

    public function listNames(string $folder): array
    {
        $names  = [];
        $result = $this->api->rpc($this->token(), 'files/list_folder', ['path' => $folder, 'limit' => 2000], allowNotFound: true);
        while ($result !== null) {
            foreach ($result['entries'] ?? [] as $e) {
                if (($e['.tag'] ?? '') === 'file') {
                    $names[] = (string) $e['name'];
                }
            }
            $result = !empty($result['has_more'])
                ? $this->api->rpc($this->token(), 'files/list_folder/continue', ['cursor' => $result['cursor']])
                : null;
        }

        return $names;
    }

    public function delete(string $path): void
    {
        $this->api->rpc($this->token(), 'files/delete_v2', ['path' => $path]);
    }

    private function token(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }
        $appKey  = $this->settings->dropboxAppKey();
        $refresh = $this->settings->dropboxRefreshToken();
        if ($appKey === '' || $refresh === '') {
            throw new \RuntimeException('Dropbox ist noch nicht verbunden (Diagnose -> Backup -> "Mit Dropbox verbinden").');
        }

        return $this->accessToken = $this->api->accessToken($appKey, $refresh);
    }
}
