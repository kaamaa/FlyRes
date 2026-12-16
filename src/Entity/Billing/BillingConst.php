<?php

namespace App\Entity\Billing;

/**
 * Feste Werte der Abrechnungs-Stammdaten. In der Datenbank als VARCHAR gespeichert (kein ENUM),
 * geprueft wird hier.
 */
final class BillingConst
{
    /** Preisart eines Flugs: Charter, Schule oder gar nicht berechnen. */
    public const RATE_CHARTER = 'charter';
    public const RATE_SCHOOL  = 'school';
    public const RATE_NONE    = 'none';
    public const RATE_KINDS   = [self::RATE_CHARTER, self::RATE_SCHOOL];
    public const FLIGHT_RATE_KINDS = [self::RATE_CHARTER, self::RATE_SCHOOL, self::RATE_NONE];

    /** Grundlage der Flugzeugminuten: Blockzeit (Altsystem-Praxis) oder reine Flugzeit. */
    public const BASIS_BLOCK  = 'block';
    public const BASIS_FLIGHT = 'flight';
    public const BILLING_BASES = [self::BASIS_BLOCK, self::BASIS_FLIGHT];

    /** Zugangsart eines Kontos: Pilot (wie heute), nur Rechnungsportal, kein Zugang (Altkunde). */
    public const ACCESS_PILOT  = 'pilot';
    public const ACCESS_PORTAL = 'portal';
    public const ACCESS_NONE   = 'keiner';
    public const ACCESS_TYPES  = [self::ACCESS_PILOT, self::ACCESS_PORTAL, self::ACCESS_NONE];

    /** Landegebuehr als Netto- oder Bruttobetrag erfasst. */
    public const PRICE_NET   = 'netto';
    public const PRICE_GROSS = 'brutto';
    public const PRICE_BASES = [self::PRICE_NET, self::PRICE_GROSS];

    /** Prüft, ob ein Wert erlaubt ist, und gibt ihn zurück; sonst Fehler. */
    public static function assertIn(string $value, array $allowed, string $field): string
    {
        if (!in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException(sprintf('%s: "%s" ist nicht erlaubt (%s).', $field, $value, implode(', ', $allowed)));
        }

        return $value;
    }

    /** Wochentage als Ziffern 1 (Mo) … 7 (So), aufsteigend und ohne Doppelte, z. B. "12345". */
    public static function normalizeWeekdays(string $days): string
    {
        $set = array_unique(array_filter(str_split($days), static fn (string $d) => $d >= '1' && $d <= '7'));
        sort($set);
        if ($set === []) {
            throw new \InvalidArgumentException('Mindestens ein Wochentag (1 = Mo … 7 = So) ist noetig.');
        }

        return implode('', $set);
    }

    /** Keine Instanzen – nur Konstanten und Hilfsfunktionen. */
    private function __construct() {}
}
