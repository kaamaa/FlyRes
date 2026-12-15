<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * Lesen/Schreiben der globalen Einstellungen (Tabelle fres_setting, Entity FresSetting).
 * Bewusst ueber DBAL statt ORM: keine Caches, jeder Aufruf liest den aktuellen Wert –
 * wichtig fuer den naechtlichen Befehl, der die Einstellung aus der Oberflaeche sehen muss.
 */
final class SettingsStore
{
    public function __construct(private readonly Connection $conn)
    {
    }

    public function get(string $name, string $default = ''): string
    {
        $v = $this->conn->fetchOne('SELECT value FROM fres_setting WHERE name = ?', [$name]);

        return $v === false || $v === null ? $default : (string) $v;
    }

    /** @return array{value:string, at:string, by:?string}|null */
    public function meta(string $name): ?array
    {
        $r = $this->conn->fetchAssociative('SELECT value, updated_at, updated_by FROM fres_setting WHERE name = ?', [$name]);

        return $r ? ['value' => (string) $r['value'], 'at' => (string) $r['updated_at'], 'by' => $r['updated_by']] : null;
    }

    public function delete(string $name): void
    {
        $this->conn->executeStatement('DELETE FROM fres_setting WHERE name = ?', [$name]);
    }

    public function set(string $name, string $value, ?string $by): void
    {
        $this->conn->executeStatement(
            'INSERT INTO fres_setting (name, value, updated_at, updated_by) VALUES (?, ?, NOW(), ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW(), updated_by = VALUES(updated_by)',
            [$name, $value, $by]
        );
    }
}
