<?php

namespace App\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\IntegerType;

/**
 * Ganzzahl in einer TINYINT(1)-Spalte.
 *
 * Einige Schalter an Konten (getbookingmails, getlicencemails, FIAllwaysAvailable) liegen in der
 * Datenbank als TINYINT(1), der Code liest und schreibt sie aber als 0/1-Zahl. Mit dem Typ
 * 'boolean' kaemen true/false zurueck, und Vergleiche wie `=== 1` wuerden still kippen. Dieser Typ
 * liefert weiterhin int und beschreibt die Spalte trotzdem so, wie sie in der Datenbank steht.
 * Das haelt `doctrine:schema:update --dump-sql` sauber.
 */
final class TinyIntType extends IntegerType
{
    public const NAME = 'tinyint_int';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getBooleanTypeDeclarationSQL($column);
    }
}
