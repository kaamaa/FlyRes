-- Phase A: Rechnungskontrolle und Korrektur im Entwurf (2026-12-17, docs/abrechnung-phasen-konzept.md).
--  - fres_invoice.checked_at/checked_by: Haken „kontrolliert" (nur System-Admin); Abschließen nur kontrolliert
--  - fres_invoice_line.rule_price: Landegebühr je Landung laut Regel beim Erstellen (für „von Hand geändert" / „Regel prüfen")
--  - fres_invoice_line.edited_at/edited_by: Position im Entwurf von Hand geändert oder ergänzt
-- Wiederholbar. VOR dem Code-Upload einspielen.
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'checked_at') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN checked_at DATETIME DEFAULT NULL AFTER closed_by, ADD COLUMN checked_by VARCHAR(100) DEFAULT NULL AFTER checked_at',
  'SELECT ''fres_invoice.checked_at: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice_line' AND COLUMN_NAME = 'rule_price') = 0,
  'ALTER TABLE fres_invoice_line ADD COLUMN rule_price DECIMAL(12,5) DEFAULT NULL AFTER unit_price, ADD COLUMN edited_at DATETIME DEFAULT NULL AFTER article_id, ADD COLUMN edited_by VARCHAR(100) DEFAULT NULL AFTER edited_at',
  'SELECT ''fres_invoice_line.rule_price: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
