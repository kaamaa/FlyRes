-- Loeschmodell, Schritt 1: neue Loesch-Felder an den Stammdaten (siehe docs/loeschmodell-plan.md, Phase 2)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-loeschmodell-1-schema.sql
--
-- * Rein ADDITIV: bestehender Code laeuft mit den neuen Spalten unveraendert weiter.
--   Daher MUSS dieses Skript VOR dem Code-Deploy laufen (Doctrine erwartet die Spalten).
-- * Wiederholbar: vorhandene Spalten/Indizes werden uebersprungen ("bereits vorhanden").
--   MySQL 8.0 kennt kein "ADD COLUMN IF NOT EXISTS", daher Pruefung ueber information_schema
--   mit PREPARE – bewusst ohne Stored Procedure (braucht kein CREATE-ROUTINE-Recht).
-- * Tabellennamen kleingeschrieben: so liegen sie auf dem Server (lower_case_table_names=1).
-- * Befuellt KEINE Daten – das macht sql/2026-12-loeschmodell-3-backfill.sql.
-- * Altlast: fres_userlicences.validuntil (und weitere Datumsfelder) haben den Default
--   '0000-00-00'. Im strikten Modus von MySQL 8 schlaegt sonst JEDES ALTER an diesen
--   Tabellen fehl ("Invalid default value"). Daher NO_ZERO_DATE/NO_ZERO_IN_DATE nur fuer
--   diese Verbindung aus; Daten und globale Einstellung bleiben unveraendert.

SET SESSION sql_mode = REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,', ',');

SET @cols = ' ADD COLUMN is_deleted TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL, ADD COLUMN deleted_by INT NULL DEFAULT NULL';

-- ---------------------------------------------------------------------------
-- fres_accounts
-- ---------------------------------------------------------------------------
SET @t = 'fres_accounts';
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND COLUMN_NAME = 'is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, @cols), CONCAT('SELECT ''', @t, ': Spalten bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND INDEX_NAME = 'idx_clientid_is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, ' ADD INDEX idx_clientid_is_deleted (clientid, is_deleted)'), CONCAT('SELECT ''', @t, ': Index bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- fres_aircraft
-- ---------------------------------------------------------------------------
SET @t = 'fres_aircraft';
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND COLUMN_NAME = 'is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, @cols), CONCAT('SELECT ''', @t, ': Spalten bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND INDEX_NAME = 'idx_clientid_is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, ' ADD INDEX idx_clientid_is_deleted (clientid, is_deleted)'), CONCAT('SELECT ''', @t, ': Index bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- fres_aircrafttype
-- ---------------------------------------------------------------------------
SET @t = 'fres_aircrafttype';
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND COLUMN_NAME = 'is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, @cols), CONCAT('SELECT ''', @t, ': Spalten bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND INDEX_NAME = 'idx_clientid_is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, ' ADD INDEX idx_clientid_is_deleted (clientid, is_deleted)'), CONCAT('SELECT ''', @t, ': Index bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- fres_userlicences
-- ---------------------------------------------------------------------------
SET @t = 'fres_userlicences';
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND COLUMN_NAME = 'is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, @cols), CONCAT('SELECT ''', @t, ': Spalten bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND INDEX_NAME = 'idx_clientid_is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, ' ADD INDEX idx_clientid_is_deleted (clientid, is_deleted)'), CONCAT('SELECT ''', @t, ': Index bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- fres_licencetype (mandantenuebergreifend, keine clientid -> kein Index)
-- ---------------------------------------------------------------------------
SET @t = 'fres_licencetype';
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND COLUMN_NAME = 'is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, @cols), CONCAT('SELECT ''', @t, ': Spalten bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- fres_note
-- ---------------------------------------------------------------------------
SET @t = 'fres_note';
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND COLUMN_NAME = 'is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, @cols), CONCAT('SELECT ''', @t, ': Spalten bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND INDEX_NAME = 'idx_clientid_is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, ' ADD INDEX idx_clientid_is_deleted (clientid, is_deleted)'), CONCAT('SELECT ''', @t, ': Index bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- Kontrolle: muss 6 Tabellen x 3 Spalten = 18 Zeilen zeigen, alle mit is_deleted = 0
-- ---------------------------------------------------------------------------
SELECT LOWER(TABLE_NAME) AS tabelle, COLUMN_NAME AS spalte, COLUMN_TYPE AS typ, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND COLUMN_NAME IN ('is_deleted', 'deleted_at', 'deleted_by')
ORDER BY tabelle, ORDINAL_POSITION;
