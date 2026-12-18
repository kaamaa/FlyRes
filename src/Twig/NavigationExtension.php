<?php

namespace App\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Navigation des modernen Webs an einer Stelle: welcher Menüpunkt der Abrechnung zur aktuellen Seite gehört
 * (fr_nav_active) und die Pfadzeile „Abrechnung › Belege › Lieferscheine" darüber (fr_nav_crumbs).
 * Eine Seite kann den Menüpunkt selbst festlegen, indem der Controller das Request-Attribut „_nav" setzt
 * (z. B. ein alter Lieferschein, der in der Belegansicht angezeigt wird).
 */
final class NavigationExtension extends AbstractExtension
{
    /** Menüpunkte der Abrechnung: Schlüssel => [Gruppe, Bezeichnung, Route der Liste]. */
    public const BILLING = [
        'flugbuch'      => ['Monatsablauf', 'Flugbuch', 'modern_flightlog'],
        'lauf'          => ['Monatsablauf', 'Abrechnungslauf', 'modern_billing_run'],
        'versand'       => ['Monatsablauf', 'Versand', 'modern_dispatch'],
        'rechnungen'    => ['Belege', 'Rechnungen', 'modern_invoices'],
        'lieferscheine' => ['Belege', 'Lieferscheine', 'modern_invoice_deliveries'],
        'shop'          => ['Belege', 'Shop', 'modern_shop'],
        'konten'        => ['Geld', 'Konten & offene Posten', 'modern_ledger'],
        'auswertungen'  => ['Geld', 'Auswertungen', 'modern_billing_reports'],
        'stammdaten'    => ['Einrichtung', 'Stammdaten', 'modern_billing'],
        'vergleich'     => ['Einrichtung', 'Vergleich Altsystem', 'modern_billing_compare'],
    ];

    /** Routen-Anfänge => Menüpunkt; der längste passende Anfang gewinnt. */
    private const PREFIXES = [
        'modern_flightlog' => 'flugbuch', 'modern_flights' => 'flugbuch',
        'modern_billing_run' => 'lauf', 'modern_billing_draft' => 'lauf', 'modern_billing_probe' => 'lauf',
        'modern_dispatch' => 'versand',
        'modern_invoice' => 'rechnungen', 'modern_invoice_deliver' => 'lieferscheine',
        'modern_shop' => 'shop',
        'modern_ledger' => 'konten',
        'modern_billing_reports' => 'auswertungen',
        'modern_billing_compare' => 'vergleich',
        'modern_billing' => 'stammdaten',
    ];

    /** Bekommt die Anfrage und den URL-Erzeuger. */
    public function __construct(private readonly RequestStack $requests, private readonly UrlGeneratorInterface $urls)
    {
    }

    /** Meldet fr_nav_active und fr_nav_crumbs an. */
    public function getFunctions(): array
    {
        return [new TwigFunction('fr_nav_active', [$this, 'active']), new TwigFunction('fr_nav_crumbs', [$this, 'crumbs'])];
    }

    /** Liefert den Schlüssel des aktiven Abrechnungs-Menüpunkts (null außerhalb der Abrechnung). */
    public function active(): ?string
    {
        $req = $this->requests->getMainRequest();
        if (!$req) {
            return null;
        }
        $nav = $req->attributes->get('_nav');
        if (is_string($nav) && isset(self::BILLING[$nav])) {
            return $nav;
        }

        return self::keyForRoute((string) $req->attributes->get('_route', ''));
    }

    /** Liefert den Menüpunkt zu einem Routennamen (längster passender Anfang). */
    public static function keyForRoute(string $route): ?string
    {
        $best = null;
        foreach (self::PREFIXES as $prefix => $key) {
            if (str_starts_with($route, $prefix) && ($best === null || strlen($prefix) > strlen($best))) {
                $best = $prefix;
            }
        }

        return $best !== null ? self::PREFIXES[$best] : null;
    }

    /**
     * Pfadzeile der aktuellen Seite: Bereich, Gruppe, Liste (mit Link). Leer außerhalb der Abrechnung.
     * @return list<array{label: string, href: ?string}>
     */
    public function crumbs(): array
    {
        $key = $this->active();
        if ($key === null) {
            return [];
        }
        [$group, $label, $route] = self::BILLING[$key];

        return [['label' => 'Abrechnung', 'href' => null], ['label' => $group, 'href' => null],
                ['label' => $label, 'href' => $this->urls->generate($route)]];
    }
}
