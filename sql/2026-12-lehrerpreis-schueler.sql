-- Lehrerpreis „nur für Schüler“ (2026-12-17): fres_instructor_rate.pilot_account_id – ein Lehrerpreis kann für einen
-- bestimmten Lehrer UND einen bestimmten Schüler gelten (z. B. 0 € für den eigenen Sohn). Er geht dann dem Preis des
-- Lehrers und dem Preis „alle Lehrer“ vor. Leer = gilt für alle Schüler (wie bisher).
-- Wiederholbar. VOR dem Code-Upload einspielen.
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_instructor_rate' AND COLUMN_NAME = 'pilot_account_id') = 0,
  'ALTER TABLE fres_instructor_rate ADD COLUMN pilot_account_id INT DEFAULT NULL AFTER instructor_account_id',
  'SELECT ''fres_instructor_rate.pilot_account_id: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_instructor_rate' AND INDEX_NAME = 'idx_instructor_rate_pilot') = 0,
  'CREATE INDEX idx_instructor_rate_pilot ON fres_instructor_rate (pilot_account_id)',
  'SELECT ''idx_instructor_rate_pilot: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_instructor_rate' AND CONSTRAINT_NAME = 'fk_instructor_rate_pilot') = 0,
  'ALTER TABLE fres_instructor_rate ADD CONSTRAINT fk_instructor_rate_pilot FOREIGN KEY (pilot_account_id) REFERENCES FRes_accounts (id)',
  'SELECT ''fk_instructor_rate_pilot: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
