<?php

namespace App\Tests\Unit\Twig;

use App\Twig\NavigationExtension;
use PHPUnit\Framework\TestCase;

/** Zuordnung der Abrechnungs-Routen zu den Menüpunkten (längster passender Routen-Anfang gewinnt). */
final class NavigationExtensionTest extends TestCase
{
    /** Jede Seite landet beim richtigen Menüpunkt; Seiten außerhalb der Abrechnung bei keinem. */
    public function testKeyForRoute(): void
    {
        $cases = [
            'modern_invoice_deliveries' => 'lieferscheine', 'modern_invoice_delivery_show' => 'lieferscheine',
            'modern_invoices' => 'rechnungen', 'modern_invoice_show' => 'rechnungen', 'modern_invoice_new' => 'rechnungen',
            'modern_billing_draft_close' => 'lauf', 'modern_billing_run' => 'lauf', 'modern_billing_reports' => 'auswertungen',
            'modern_billing_compare' => 'vergleich', 'modern_billing' => 'stammdaten', 'modern_billing_article_save' => 'stammdaten',
            'modern_flights' => 'flugbuch', 'modern_ledger_open' => 'konten', 'modern_dispatch' => 'versand', 'modern_shop_account' => 'shop',
            'modern_bookings' => null, 'modern_dashboard' => null,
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
