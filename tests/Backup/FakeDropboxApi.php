<?php

namespace App\Tests\Backup;

use App\Backup\DropboxApi;

/** Ersatz fuer Dropbox in den Tests: feste Antworten, merkt sich die Aufrufe. Nie echtes Netz. */
final class FakeDropboxApi extends DropboxApi
{
    /** @var list<array{url:string, body:?string}> */
    public array $calls = [];
    public ?string $failWith = null;

    protected function send(string $url, array $headers, ?string $body, $fh = null, ?int $size = null, bool $allowNotFound = false): ?array
    {
        $this->calls[] = ['url' => $url, 'body' => $body];
        if ($this->failWith !== null) {
            throw new \RuntimeException($this->failWith);
        }
        parse_str((string) $body, $form);

        return match (true) {
            str_ends_with($url, '/oauth2/token') && ($form['grant_type'] ?? '') === 'authorization_code'
                => ['refresh_token' => 'refresh-' . ($form['code'] ?? ''), 'access_token' => 'kurz'],
            str_ends_with($url, '/oauth2/token') => ['access_token' => 'kurz'],
            str_ends_with($url, '/users/get_current_account') => ['name' => ['display_name' => 'Flugschule Test'], 'email' => 'dropbox@example.com'],
            default => [],
        };
    }
}
