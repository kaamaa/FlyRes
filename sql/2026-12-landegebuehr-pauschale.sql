-- Landegebühren: Pauschale je Platz und Preise mit 5 Nachkommastellen (2026-12-16)
-- Walldürn: eingekaufte Landepauschale, an Kunden 4,58333 € netto je Landung.
-- Wiederholbar. VOR dem Code-Upload einspielen.

ALTER TABLE fres_landing_fee_rule MODIFY price DECIMAL(12,5) NOT NULL;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_landing_fee_rule' AND COLUMN_NAME = 'is_flat') = 0,
  'ALTER TABLE fres_landing_fee_rule ADD COLUMN is_flat TINYINT(1) DEFAULT 0 NOT NULL AFTER remark',
  'SELECT ''fres_landing_fee_rule.is_flat: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
