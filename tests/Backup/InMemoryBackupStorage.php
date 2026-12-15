<?php

namespace App\Tests\Backup;

use App\Backup\BackupStorage;

/** Ersatz fuer Dropbox in den Tests: haelt die "hochgeladenen" Dateien im Speicher. */
final class InMemoryBackupStorage implements BackupStorage
{
    /** @var array<string,string> Pfad => Inhalt */
    public array $files = [];
    public ?string $failWith = null;

    public function upload(string $localFile, string $path): void
    {
        if ($this->failWith !== null) {
            throw new \RuntimeException($this->failWith);
        }
        if (isset($this->files[$path])) {
            throw new \RuntimeException('Datei gibt es schon: ' . $path);
        }
        $this->files[$path] = (string) file_get_contents($localFile);
    }

    public function listNames(string $folder): array
    {
        $names = [];
        foreach (array_keys($this->files) as $p) {
            if (dirname($p) === $folder) {
                $names[] = basename($p);
            }
        }

        return $names;
    }

    public function delete(string $path): void
    {
        unset($this->files[$path]);
    }

    public function describe(): string
    {
        return 'Test-Speicher';
    }
}
