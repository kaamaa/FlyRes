<?php

namespace App\Service;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Geöffnete Reiter je Bereich (z. B. Konten, Rechnungen, Bordbücher und Plätze der Monatsabrechnung): Wer einen Kunden oder Beleg öffnet, bekommt dafür einen Reiter,
 * der bis zum Abmelden bleibt (Sitzung). Höchstens 6 je Bereich; beim siebten fällt der am längsten nicht angesehene weg.
 * Die Reiter stehen in der Reihenfolge des Öffnens, damit sie nicht herumspringen. Getrennt je Mandant.
 */
final class OpenTabs
{
    /** Höchstzahl der Reiter je Bereich. */
    public const MAX = 6;

    /** Bereiche, die Reiter führen. */
    public const AREAS = ['konten', 'rechnungen', 'monat'];

    /** Bekommt Sitzung und Anmeldung (für den Mandanten). */
    public function __construct(private readonly RequestStack $requests, private readonly Security $security)
    {
    }

    /** Merkt einen geöffneten Eintrag (neu oder erneut angesehen) und räumt über der Höchstzahl den ältesten weg. */
    public function touch(string $area, string $key, string $label, string $url): void
    {
        $tabs = $this->load($area);
        $seq = 1 + max([0, ...array_column($tabs, 'used')]);
        if (isset($tabs[$key])) {
            $tabs[$key] = ['label' => $label, 'url' => $url, 'used' => $seq] + $tabs[$key];
        } else {
            $tabs[$key] = ['label' => $label, 'url' => $url, 'used' => $seq, 'opened' => $seq];
        }
        while (count($tabs) > self::MAX) {
            $byUse = $tabs;
            uasort($byUse, static fn ($a, $b) => $a['used'] <=> $b['used']);
            unset($tabs[array_key_first($byUse)]);
        }
        $this->save($area, $tabs);
    }

    /** Schließt einen Reiter. */
    public function close(string $area, string $key): void
    {
        $tabs = $this->load($area);
        unset($tabs[$key]);
        $this->save($area, $tabs);
    }

    /** Behält nur die Reiter, deren Schlüssel es noch gibt (z. B. gelöschte Entwürfe fallen weg). */
    public function keepOnly(string $area, array $keys): void
    {
        $tabs = $this->load($area);
        $kept = array_intersect_key($tabs, array_flip(array_map('strval', $keys)));
        if (count($kept) !== count($tabs)) {
            $this->save($area, $kept);
        }
    }

    /**
     * Reiter des Bereichs in Öffnungsreihenfolge, fertig für die Karteireiter-Kopfzeile.
     * @return list<array{key: string, label: string, href: string, active: bool}>
     */
    public function items(string $area, ?string $activeKey = null): array
    {
        $tabs = $this->load($area);
        uasort($tabs, static fn ($a, $b) => $a['opened'] <=> $b['opened']);
        $out = [];
        foreach ($tabs as $key => $t) {
            $out[] = ['key' => (string) $key, 'label' => $t['label'], 'href' => $t['url'], 'active' => (string) $key === $activeKey];
        }

        return $out;
    }

    /** Liefert die Schlüssel aller Reiter des Bereichs. */
    public function keys(string $area): array
    {
        return array_map('strval', array_keys($this->load($area)));
    }

    /** Liest die Reiter aus der Sitzung. */
    private function load(string $area): array
    {
        $s = $this->requests->getSession();
        $tabs = $s->get($this->name($area), []);

        return is_array($tabs) ? $tabs : [];
    }

    /** Schreibt die Reiter in die Sitzung. */
    private function save(string $area, array $tabs): void
    {
        $this->requests->getSession()->set($this->name($area), $tabs);
    }

    /** Sitzungsschlüssel je Bereich und Mandant. */
    private function name(string $area): string
    {
        $u = $this->security->getUser();
        $cid = $u !== null && method_exists($u, 'getClientid') ? (int) $u->getClientid() : 0;

        return 'opentabs.' . $cid . '.' . $area;
    }
}
