-- Buchung-Inhaber, Schritt 1: sprechende Felder fuer Inhaber/Ersteller/Aenderung/Storno
-- (siehe docs/buchung-inhaber-plan.md, Phase 1)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-buchung-inhaber-1-schema.sql
--
-- * Rein ADDITIV: bestehender Code laeuft mit den neuen Spalten unveraendert weiter.
--   Daher MUSS dieses Skript VOR dem Code-Deploy laufen (Doctrine erwartet die Spalten).
-- * Wiederholbar: vorhandene Spalten/Indizes werden uebersprungen ("bereits vorhanden").
--   Ohne Stored Procedure (braucht kein CREATE-ROUTINE-Recht).
-- * Tabellennamen kleingeschrieben: so liegen sie auf dem Server (lower_case_table_names=1).
-- * Befuellt KEINE Daten – das macht sql/2026-12-buchung-inhaber-3-backfill.sql.
-- * Altlast: createdDate/itemstart/itemstop haben den Default '0000-00-00 00:00:00'. Im strikten
--   Modus von MySQL 8 schlaegt sonst jedes ALTER fehl -> NO_ZERO_DATE/NO_ZERO_IN_DATE nur fuer
--   diese Verbindung aus; Daten und globale Einstellung bleiben unveraendert.

SET SESSION sql_mode = REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,', ',');

SET @t = 'fres_booking';

-- Spalten (alle zunaechst NULL erlaubt; owner_user_id wird erst nach stabiler Laufzeit NOT NULL)
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND COLUMN_NAME = 'owner_user_id') = 0,
  CONCAT('ALTER TABLE ', @t,
    ' ADD COLUMN owner_user_id INT NULL DEFAULT NULL,',
    ' ADD COLUMN created_by_user_id INT NULL DEFAULT NULL,',
    ' ADD COLUMN updated_by_user_id INT NULL DEFAULT NULL,',
    ' ADD COLUMN cancelled_at DATETIME NULL DEFAULT NULL,',
    ' ADD COLUMN cancelled_by_user_id INT NULL DEFAULT NULL'),
  CONCAT('SELECT ''', @t, ': Spalten bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- Index fuer "meine Buchungen", Dashboard und Statistik (ersetzt spaeter den Index auf createdByUserID)
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND INDEX_NAME = 'idx_client_owner_start') = 0,
  CONCAT('ALTER TABLE ', @t, ' ADD INDEX idx_client_owner_start (clientid, owner_user_id, itemstart)'),
  CONCAT('SELECT ''', @t, ': Index bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- Kontrolle: muss 5 Zeilen zeigen
SELECT COLUMN_NAME AS spalte, COLUMN_TYPE AS typ, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'fres_booking'
  AND COLUMN_NAME IN ('owner_user_id', 'created_by_user_id', 'updated_by_user_id', 'cancelled_at', 'cancelled_by_user_id')
ORDER BY ORDINAL_POSITION;
