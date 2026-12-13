<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Cache-Busting ueber das Aenderungsdatum der Datei:
 *   {{ asset('images/css/modern.css') }}?v={{ asset_mtime('images/css/modern.css') }}
 * Der Browser darf die Datei zwischenspeichern und laedt sie erst nach einem Upload neu
 * (vorher hing die aktuelle Uhrzeit dran -> bei jedem Seitenaufruf neu geladen).
 */
class AssetVersionExtension extends AbstractExtension
{
    public function __construct(private string $projectDir)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('asset_mtime', [$this, 'assetMtime'])];
    }

    public function assetMtime(string $path): string
    {
        $mtime = @filemtime($this->projectDir . '/public/' . ltrim($path, '/'));

        return $mtime ? (string) $mtime : '0';
    }
}
