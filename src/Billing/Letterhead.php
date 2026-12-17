<?php

namespace App\Billing;

/**
 * Briefpapier je Mandant: ein ganzseitiges Bild (A4, JPEG/PNG) mit Logo, Absenderzeile und Fußzeile, wie im Altsystem
 * („Rechnungsformular"). Liegt als Datei unter <Verzeichnis>/<Mandant>/briefpapier.jpg|png. Ohne Briefpapier druckt
 * das PDF Absender und Fußzeile aus den Einstellungen.
 */
final class Letterhead
{
    /** Größte erlaubte Datei (Bytes). */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** Bekommt das Ablageverzeichnis. */
    public function __construct(private readonly string $dir)
    {
    }

    /** Liefert den Pfad des Briefpapiers oder null. */
    public function path(int $cid): ?string
    {
        foreach (['jpg', 'png'] as $ext) {
            $p = $this->dir . '/' . $cid . '/briefpapier.' . $ext;
            if (is_file($p)) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Prüft und speichert ein hochgeladenes Bild; liefert eine Fehlermeldung oder null.
     */
    public function store(int $cid, string $tmpFile): ?string
    {
        if (!is_file($tmpFile) || filesize($tmpFile) > self::MAX_BYTES) {
            return 'Das Bild fehlt oder ist größer als 8 MB.';
        }
        $info = @getimagesize($tmpFile);
        $ext  = match ($info[2] ?? null) { IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', default => null };
        if ($ext === null) {
            return 'Bitte lade ein JPEG- oder PNG-Bild hoch.';
        }
        $ratio = $info[1] / max(1, $info[0]);
        if ($ratio < 1.33 || $ratio > 1.5 || $info[0] < 1200) {
            return 'Das Bild muss eine ganze A4-Seite im Hochformat sein (mindestens 1200 Pixel breit, z. B. 2480 × 3508).';
        }
        $this->delete($cid);
        if (!is_dir($this->dir . '/' . $cid) && !mkdir($this->dir . '/' . $cid, 0775, true) && !is_dir($this->dir . '/' . $cid)) {
            return 'Das Verzeichnis für das Briefpapier lässt sich nicht anlegen.';
        }
        if (!copy($tmpFile, $this->dir . '/' . $cid . '/briefpapier.' . $ext)) {
            return 'Das Bild ließ sich nicht speichern.';
        }

        return null;
    }

    /** Entfernt das Briefpapier des Mandanten. */
    public function delete(int $cid): void
    {
        foreach (['jpg', 'png'] as $ext) {
            @unlink($this->dir . '/' . $cid . '/briefpapier.' . $ext);
        }
    }
}
