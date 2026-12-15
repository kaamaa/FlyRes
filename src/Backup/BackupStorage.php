<?php

namespace App\Backup;

/** Ablageort der Backups ausserhalb des Servers (Produktion: Dropbox; Tests: im Speicher). */
interface BackupStorage
{
    /** Laedt eine lokale Datei nach $path hoch (z. B. "/db/flyres-db-….enc"). Ueberschreibt nicht. */
    public function upload(string $localFile, string $path): void;

    /** @return list<string> Dateinamen im Ordner (leer, wenn es den Ordner noch nicht gibt) */
    public function listNames(string $folder): array;

    public function delete(string $path): void;

    /** Kurzer Name fuer den Bericht, z. B. "Dropbox /Apps/FlyRes-Backup". */
    public function describe(): string;
}
