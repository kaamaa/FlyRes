<?php

namespace App\Billing;

use League\Flysystem\FilesystemOperator;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Rechnungsarchiv: legt PDF und E-Rechnungs-XML der Belege in der Flysystem-Ablage „invoices.storage" ab
 * (heute var/invoices, später auch Objektspeicher – config/packages/flysystem.yaml).
 *
 * Regeln (Unveränderbarkeit): Eine Datei wird genau einmal geschrieben und nie überschrieben oder gelöscht.
 * Geschrieben wird erst unter einem Zwischennamen, dann geprüft (SHA-256) und in einem Schritt umbenannt.
 * Pfad: <mandant>/<jahr>/<dateiname>.
 */
final class InvoiceArchive
{
    /** Bekommt die Flysystem-Ablage für Rechnungen. */
    public function __construct(
        #[Target('invoices.storage')] private readonly FilesystemOperator $storage,
    ) {
    }

    /** Liefert den Archivpfad für einen Beleg (nur sichere Zeichen im Dateinamen). */
    public static function pathFor(int $clientid, \DateTimeImmutable $date, string $fileName): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);
        if ($safe === '' || $safe[0] === '.') {
            throw new \InvalidArgumentException('Ungültiger Dateiname: ' . $fileName);
        }

        return $clientid . '/' . $date->format('Y') . '/' . $safe;
    }

    /**
     * Legt eine lokale Datei im Archiv ab. Liegt unter dem Pfad schon dieselbe Datei, passiert nichts;
     * liegt dort eine andere, bricht es ab (nie überschreiben).
     * @return array{path:string, sha256:string, bytes:int}
     */
    public function store(string $path, string $localFile): array
    {
        $sha   = hash_file('sha256', $localFile);
        $bytes = (int) filesize($localFile);
        if ($this->storage->fileExists($path)) {
            if ($this->sha256($path) !== $sha) {
                throw new \LogicException("Im Rechnungsarchiv liegt unter {$path} schon eine andere Datei – sie wird nicht überschrieben.");
            }

            return ['path' => $path, 'sha256' => $sha, 'bytes' => $bytes];
        }
        $part = dirname($path) . '/.' . basename($path) . '.part';
        $in   = fopen($localFile, 'rb');
        try {
            $this->storage->writeStream($part, $in);
        } finally {
            is_resource($in) && fclose($in);
        }
        if ($this->sha256($part) !== $sha) {
            $this->storage->delete($part);
            throw new \RuntimeException("Rechnungsarchiv: {$path} wurde fehlerhaft geschrieben (Prüfsumme) – Speicherplatz voll?");
        }
        $this->storage->move($part, $path);

        return ['path' => $path, 'sha256' => $sha, 'bytes' => $bytes];
    }

    /** Ordner für Dateien aus dem Probebetrieb (nicht Teil des Archivs, löschbar). */
    public const PROBE_DIR = 'probe/';

    /**
     * Löscht eine Datei aus dem Probebetrieb. Alles außerhalb von probe/ ist echtes Archiv und wird nie gelöscht.
     */
    public function discardProbe(string $path): void
    {
        if (!str_starts_with($path, self::PROBE_DIR) || str_contains($path, '..')) {
            throw new \LogicException("Rechnungsarchiv: {$path} ist kein Probe-Beleg und wird nicht gelöscht.");
        }
        if ($this->storage->fileExists($path)) {
            $this->storage->delete($path);
        }
    }

    /** Liefert einen Lese-Stream der Datei (für den Download). */
    public function readStream(string $path)
    {
        return $this->storage->readStream($path);
    }

    /** Prüft eine Datei gegen Größe und Prüfsumme; null = in Ordnung, sonst der Fehler. */
    public function verify(string $path, string $sha256, ?int $bytes): ?string
    {
        try {
            if (!$this->storage->fileExists($path)) {
                return 'Datei fehlt';
            }
            if ($bytes !== null && $this->storage->fileSize($path) !== $bytes) {
                return 'Größe weicht ab';
            }

            return $this->sha256($path) === $sha256 ? null : 'Inhalt verändert (Prüfsumme weicht ab)';
        } catch (\Throwable $e) {
            return 'nicht lesbar (' . $e->getMessage() . ')';
        }
    }

    /**
     * Liefert alle Dateien im Archiv (ohne Zwischendateien) mit Größe.
     * @return array<string, int> Pfad => Byte
     */
    public function listFiles(): array
    {
        $out = [];
        foreach ($this->storage->listContents('', true) as $item) {
            if ($item->isFile() && !str_starts_with(basename($item->path()), '.')) {
                $out[$item->path()] = (int) $item->fileSize();
            }
        }

        return $out;
    }

    /** Berechnet die SHA-256-Prüfsumme einer Archivdatei, ohne sie ganz in den Speicher zu laden. */
    private function sha256(string $path): string
    {
        $ctx = hash_init('sha256');
        $in  = $this->storage->readStream($path);
        try {
            hash_update_stream($ctx, $in);
        } finally {
            is_resource($in) && fclose($in);
        }

        return hash_final($ctx);
    }
}
