-- Sonderpreise beenden und nachvollziehen (2026-12-17): fres_special_rate.valid_to (gilt bis, NULL = offen);
-- fres_invoice_line.special_rate_id (Regel, aus der der Flugzeugpreis der Zeile stammt). Wiederholbar. VOR dem Code-Upload.
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_special_rate' AND COLUMN_NAME = 'valid_to') = 0,
  'ALTER TABLE fres_special_rate ADD COLUMN valid_to DATE DEFAULT NULL AFTER valid_from',
  'SELECT ''fres_special_rate.valid_to: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice_line' AND COLUMN_NAME = 'special_rate_id') = 0,
  'ALTER TABLE fres_invoice_line ADD COLUMN special_rate_id INT DEFAULT NULL AFTER account_item_id, ADD INDEX idx_invoice_line_special (special_rate_id),
     ADD CONSTRAINT fk_invoice_line_special FOREIGN KEY (special_rate_id) REFERENCES fres_special_rate (id)',
  'SELECT ''fres_invoice_line.special_rate_id: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
