<?php

namespace App\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Navigation des modernen Webs an einer Stelle: welcher Menüpunkt zur aktuellen Seite gehört (fr_nav_active)
 * und die Pfadzeile darüber (fr_nav_crumbs), z. B. „Abrechnung › Belege › Lieferscheine" oder „Stammdaten › Flugzeuge".
 * Seiten ohne Bereich (Dashboard, Reservieren, Meine Daten, Anleitung) haben keine Pfadzeile.
 * Eine Seite kann den Menüpunkt selbst festlegen, indem der Controller das Request-Attribut „_nav" setzt
 * (z. B. ein alter Lieferschein, der in der Belegansicht angezeigt wird).
 */
final class NavigationExtension extends AbstractExtension
{
    /** Menüpunkte außerhalb der Abrechnung: Schlüssel => [Bereich, Bezeichnung, Route der Liste]. */
    public const AREAS = [
        'uebersichten' => ['Ansichten', 'Übersichten', 'modern_overview'],
        'buchungen'    => ['Ansichten', 'Buchungen', 'modern_bookings'],
        'fluglehrer'   => ['Ansichten', 'Verfügbarkeit Fluglehrer', 'modern_fiweek'],
        'flugzeuge'    => ['Stammdaten', 'Flugzeuge', 'modern_aircraft'],
        'lizenzen'     => ['Stammdaten', 'Lizenzen', 'modern_licences'],
        'pinnwand'     => ['Stammdaten', 'Pinnwand', 'modern_notes'],
        'wb'           => ['Flugvorbereitung', 'Weight & Balance', 'modern_wb'],
        'flugplanung'  => ['Flugvorbereitung', 'Flugplanung', 'modern_flightplan'],
        'sonne'        => ['Flugvorbereitung', 'Sonnenaufgang / Untergang', 'modern_sunrise'],
        'nutzer'       => ['Administration', 'Nutzer', 'modern_users'],
        'mandanten'    => ['Administration', 'Mandanten', 'modern_mandanten'],
        'diagnose'     => ['Administration', 'Diagnose', 'modern_system'],
    ];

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
        'modern_overview' => 'uebersichten', 'modern_day' => 'uebersichten',
        'modern_booking' => 'buchungen',
        'modern_fiweek' => 'fluglehrer', 'modern_fiavail' => 'fluglehrer',
        'modern_aircraft' => 'flugzeuge', 'modern_actype' => 'flugzeuge',
        'modern_licence' => 'lizenzen',
        'modern_note' => 'pinnwand',
        'modern_wb' => 'wb', 'modern_flightplan' => 'flugplanung', 'modern_sunrise' => 'sonne',
        'modern_user' => 'nutzer', 'modern_maildist' => 'nutzer',
        'modern_mandant' => 'mandanten',
        'modern_system' => 'diagnose',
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

    /** Liefert den Schlüssel des aktiven Menüpunkts (null auf Seiten ohne Bereich). */
    public function active(): ?string
    {
        $req = $this->requests->getMainRequest();
        if (!$req) {
            return null;
        }
        $nav = $req->attributes->get('_nav');
        if (is_string($nav) && (isset(self::BILLING[$nav]) || isset(self::AREAS[$nav]))) {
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
     * Pfadzeile der aktuellen Seite: Bereich, (in der Abrechnung) Gruppe, Liste mit Link. Leer auf Seiten ohne Bereich.
     * @return list<array{label: string, href: ?string}>
     */
    public function crumbs(): array
    {
        $key = $this->active();
        if ($key === null) {
            return [];
        }
        if (isset(self::AREAS[$key])) {
            [$area, $label, $route] = self::AREAS[$key];

            return [['label' => $area, 'href' => null], ['label' => $label, 'href' => $this->urls->generate($route)]];
        }
        [$group, $label, $route] = self::BILLING[$key];

        return [['label' => 'Abrechnung', 'href' => null], ['label' => $group, 'href' => null],
                ['label' => $label, 'href' => $this->urls->generate($route)]];
    }
}
