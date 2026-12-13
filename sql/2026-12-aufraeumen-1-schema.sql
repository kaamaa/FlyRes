-- Aufraeumen 12/2026, Schritt 1: Schema
--   B2: Loesch-Felder fuer Fluglehrer-Schulungszeiten (fres_fi_availability), wie Loeschmodell
--   B4: zwei Tabellen von utf8mb3 auf utf8mb4_unicode_ci (wie alle anderen Tabellen)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-aufraeumen-1-schema.sql
--
-- * Additiv bzw. ohne Datenaenderung: bestehender Code laeuft unveraendert weiter.
--   Muss VOR dem Code-Upload laufen (Doctrine erwartet die neuen Spalten).
-- * Wiederholbar: bereits Erledigtes wird uebersprungen ("bereits vorhanden"/"bereits utf8mb4").
-- * Ohne Stored Procedure (kein CREATE-ROUTINE-Recht noetig).
-- * fres_user2functions / fres_aircrafttype2licences haben nur Zahlenspalten – die Umstellung
--   aendert nur die Tabellen-Vorgabe, keine Daten.

SET SESSION sql_mode = REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,', ',');

-- ---------------------------------------------------------------------------
-- B2: fres_fi_availability
-- ---------------------------------------------------------------------------
SET @t = 'fres_fi_availability';
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND COLUMN_NAME = 'is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, ' ADD COLUMN is_deleted TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL, ADD COLUMN deleted_by INT NULL DEFAULT NULL'),
  CONCAT('SELECT ''', @t, ': Spalten bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t AND INDEX_NAME = 'idx_clientid_is_deleted') = 0,
  CONCAT('ALTER TABLE ', @t, ' ADD INDEX idx_clientid_is_deleted (clientid, is_deleted)'),
  CONCAT('SELECT ''', @t, ': Index bereits vorhanden'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- B4: Zeichensatz vereinheitlichen
-- ---------------------------------------------------------------------------
SET @t = 'fres_user2functions';
SET @s = IF((SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t) <> 'utf8mb4_unicode_ci',
  CONCAT('ALTER TABLE ', @t, ' CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'),
  CONCAT('SELECT ''', @t, ': bereits utf8mb4'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @t = 'fres_aircrafttype2licences';
SET @s = IF((SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = @t) <> 'utf8mb4_unicode_ci',
  CONCAT('ALTER TABLE ', @t, ' CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'),
  CONCAT('SELECT ''', @t, ': bereits utf8mb4'' AS info'));
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- Kontrolle
-- ---------------------------------------------------------------------------
SELECT LOWER(TABLE_NAME) AS tabelle, TABLE_COLLATION AS zeichensatz
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_COLLATION <> 'utf8mb4_unicode_ci';   -- muss leer sein

SELECT COLUMN_NAME AS spalte, COLUMN_TYPE AS typ
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'fres_fi_availability'
  AND COLUMN_NAME IN ('is_deleted', 'deleted_at', 'deleted_by');               -- muss 3 Zeilen zeigen
