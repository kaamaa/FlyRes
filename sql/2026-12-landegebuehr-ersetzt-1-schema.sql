-- Landegebühr-Regeln: ersetzte Regeln markieren statt löschen (2026-12-16)
-- Zwei neue Spalten in fres_landing_fee_rule. Wiederholbar (prüft, ob die Spalte schon da ist).
-- VOR dem Code-Upload einspielen.

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_landing_fee_rule' AND COLUMN_NAME = 'superseded_at') = 0,
  'ALTER TABLE fres_landing_fee_rule ADD COLUMN superseded_at DATETIME DEFAULT NULL AFTER remark, ADD COLUMN superseded_note VARCHAR(255) DEFAULT NULL AFTER superseded_at',
  'SELECT ''fres_landing_fee_rule.superseded_at: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
