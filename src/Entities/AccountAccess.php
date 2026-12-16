<?php

namespace App\Entities;

use App\Entity\Billing\BillingConst;

/**
 * Zentraler Filter fuer Konten ohne Login (Abrechnung: Zugangsart "keiner" in fres_account_billing,
 * z. B. Rundflug-Gaeste, Firmen, Werkstattkunden). Solche Konten gehoeren nicht in Nutzer-, Piloten-
 * und Mail-Auswahllisten – sie sind reine Rechnungsempfaenger.
 */
class AccountAccess
{
  /** DQL-Bedingung "Konto hat Login" fuer den Konto-Alias, z. B. withLogin('b'). */
  public static function withLogin (string $alias): string
  {
    $x = 'acx_' . $alias;

    return "NOT EXISTS (SELECT {$x}.accountId FROM App\\Entity\\Billing\\AccountBilling {$x} WHERE {$x}.accountId = {$alias}.id AND {$x}.accessType = '" . BillingConst::ACCESS_NONE . "')";
  }

  /** DQL-Bedingung "Konto ohne Login" (Gegenstueck zu withLogin). */
  public static function withoutLogin (string $alias): string
  {
    $x = 'acy_' . $alias;

    return "EXISTS (SELECT {$x}.accountId FROM App\\Entity\\Billing\\AccountBilling {$x} WHERE {$x}.accountId = {$alias}.id AND {$x}.accessType = '" . BillingConst::ACCESS_NONE . "')";
  }
}
