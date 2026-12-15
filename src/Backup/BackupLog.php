<?php

namespace App\Backup;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Protokoll der Backup-Laeufe (letzte 100) und Datum des letzten Berichts,
 * als kleine JSON-Datei unter var/backup-tmp/state-<env>.json.
 * Schreibt app:backup, liest zusaetzlich der System-Bereich (Reiter "Backup").
 */
final class BackupLog
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/backup-tmp/state-%kernel.environment%.json')] private readonly string $file,
    ) {
    }

    /** @return array{runs: list<array{at:string, ok:bool, bytes:int, error:?string}>, lastReport?: string} */
    public function load(): array
    {
        $data = is_file($this->file) ? json_decode((string) file_get_contents($this->file), true) : null;

        return is_array($data) ? $data + ['runs' => []] : ['runs' => []];
    }

    public function save(array $state): void
    {
        if (!is_dir(dirname($this->file))) {
            @mkdir(dirname($this->file), 0700, true);
        }
        @file_put_contents($this->file, json_encode($state, JSON_PRETTY_PRINT));
    }
}
