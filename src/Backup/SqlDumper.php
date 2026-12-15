<?php

namespace App\Backup;

use Doctrine\DBAL\Connection;

/**
 * Vollstaendiger SQL-Export (Struktur + Daten ALLER Tabellen), phpMyAdmin-aehnlich und gestreamt,
 * damit auch grosse Tabellen (z. B. tools_airports) ohne Speicherprobleme laufen.
 * Genutzt vom Download im System-Bereich und vom naechtlichen Backup (app:backup).
 * Wiederherstellung: Datei in eine (leere) Datenbank importieren.
 */
final class SqlDumper
{
    /**
     * @param callable(string): void $write erhaelt den Dump stueckweise
     * @return array{tables:int, rows:int} Kennzahlen fuer den Bericht
     */
    public static function dump(Connection $conn, callable $write): array
    {
        $tables = 0;
        $rows   = 0;

        $write("-- FlyRes SQL-Backup\n");
        $write('-- Datenbank: `' . $conn->getDatabase() . "`\n");
        $write('-- Erstellt:  ' . date('Y-m-d H:i:s') . "\n");
        $write("-- Struktur und Daten aller Tabellen. Wiederherstellung: Datei importieren.\n\n");
        // NO_AUTO_VALUE_ON_ZERO + geleerter strict-Teil, damit Legacy-Defaults
        // ('0000-00-00') beim Import nicht abgelehnt werden (wie bei phpMyAdmin).
        $write("SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n");
        $write("SET time_zone = \"+00:00\";\n");
        $write("SET NAMES utf8mb4;\n");
        $write("SET FOREIGN_KEY_CHECKS = 0;\n");

        // Lese-Session auf UTC, passend zum "SET time_zone=+00:00"-Header (wie mysqldump --tz-utc).
        // Seit 2026-12 sind alle Zeitspalten DATETIME (docs/zeitzonen.md); die Zone wirkt darauf
        // nicht. Die Einstellung bleibt fuer eventuelle TIMESTAMP-Spalten.
        $conn->executeStatement('SET time_zone = "+00:00"');

        foreach ($conn->executeQuery('SHOW TABLES')->fetchFirstColumn() as $table) {
            $create = $conn->executeQuery('SHOW CREATE TABLE `' . $table . '`')->fetchAssociative();
            $ddl = $create['Create Table'] ?? null;
            if ($ddl === null) {
                continue; // Views o. Ae. ueberspringen
            }
            $tables++;

            $write("\n-- --------------------------------------------------------\n");
            $write('-- Tabelle `' . $table . "`\n\n");
            $write('DROP TABLE IF EXISTS `' . $table . "`;\n");
            $write($ddl . ";\n\n");

            // Daten gestreamt in Bloecken zu je 100 Zeilen (Multi-Row-INSERT).
            $cols  = null;
            $batch = [];
            foreach ($conn->executeQuery('SELECT * FROM `' . $table . '`')->iterateAssociative() as $row) {
                $rows++;
                if ($cols === null) {
                    $cols = array_keys($row);
                }
                $cells = [];
                foreach ($cols as $c) {
                    $cells[] = $row[$c] === null ? 'NULL' : $conn->quote((string) $row[$c]);
                }
                $batch[] = '(' . implode(',', $cells) . ')';
                if (count($batch) >= 100) {
                    $write('INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . "`) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                $write('INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . "`) VALUES\n" . implode(",\n", $batch) . ";\n");
            }
        }

        $write("\nSET FOREIGN_KEY_CHECKS = 1;\n");

        return ['tables' => $tables, 'rows' => $rows];
    }
}
