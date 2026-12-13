<?php

namespace App\Entities;

/**
 * Zentrale Filter fuer das Loeschmodell (docs/loeschmodell-plan.md).
 *
 * Gilt fuer alle Tabellen mit SoftDeletableTrait: Accounts, Aircraft, Aircrafttype,
 * Userlicences, Licencetype, Note. Statt verstreuter "status <> 'geloescht'"-Literale.
 * Buchungen haben kein Loeschfeld – dafuer gilt Bookings::ACTIVE_STATUS_*.
 */
class SoftDelete
{
  /** DQL-Bedingung "nicht geloescht" fuer den Alias, z. B. notDeleted('b') -> "b.isDeleted = false". */
  public static function notDeleted (string $alias): string
  {
    return $alias . '.isDeleted = false';
  }

  /** Roh-SQL-Bedingung "nicht geloescht", z. B. notDeletedSql('a') -> "a.is_deleted = 0". */
  public static function notDeletedSql (string $alias): string
  {
    return $alias . '.is_deleted = 0';
  }
}
