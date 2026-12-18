<?php

namespace App\Tests\Unit\Twig;

use App\Twig\NavigationExtension;
use PHPUnit\Framework\TestCase;

/** Zuordnung der Abrechnungs-Routen zu den Menüpunkten (längster passender Routen-Anfang gewinnt). */
final class NavigationExtensionTest extends TestCase
{
    /** Jede Seite landet beim richtigen Menüpunkt; Seiten ohne Bereich (Dashboard, Reservieren …) bei keinem. */
    public function testKeyForRoute(): void
    {
        $cases = [
            'modern_invoice_deliveries' => 'lieferscheine', 'modern_invoice_delivery_show' => 'lieferscheine',
            'modern_invoices' => 'rechnungen', 'modern_invoice_show' => 'rechnungen', 'modern_invoice_new' => 'rechnungen',
            'modern_billing_draft_close' => 'monat', 'modern_billing_run' => 'monat', 'modern_month_airfield' => 'monat', 'modern_billing_reports' => 'auswertungen',
            'modern_billing_compare' => 'vergleich', 'modern_billing' => 'stammdaten', 'modern_billing_article_save' => 'stammdaten',
            'modern_flights' => 'monat', 'modern_ledger_open' => 'konten', 'modern_dispatch' => 'monat', 'modern_shop_account' => 'shop',
            'modern_bookings' => 'buchungen', 'modern_booking' => 'buchungen', 'modern_day' => 'uebersichten', 'modern_actype_edit' => 'flugzeuge',
            'modern_licencetypes' => 'lizenzen', 'modern_fiavail_series' => 'fluglehrer', 'modern_maildist' => 'nutzer', 'modern_system' => 'diagnose',
            'modern_dashboard' => null, 'modern_reserve' => null, 'modern_mydata' => null, 'modern_help' => null,
        ];
        foreach ($cases as $route => $key) {
            self::assertSame($key, NavigationExtension::keyForRoute($route), $route);
        }
        foreach (NavigationExtension::BILLING as [$group, $label, $route]) {
            self::assertNotSame('', $label);
            self::assertContains($group, ['Monatsablauf', 'Belege', 'Geld', 'Einrichtung']);
        }
    }
}
