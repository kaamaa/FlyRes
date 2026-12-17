-- Phase D: Kundensicht „Mein Konto" und Kontostand auf der Rechnung (2026-12-17, docs/abrechnung-phasen-konzept.md).
--  - fres_client_billing.customer_portal: Kunden sehen „Mein Konto" (Standard aus; System-Admins sehen eine Vorschau)
--  - fres_invoice.balance_before/balance_after: Kontostand alt/neu beim Abschließen (wie im Altsystem gedruckt)
-- Wiederholbar. VOR dem Code-Upload einspielen.
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_client_billing' AND COLUMN_NAME = 'customer_portal') = 0,
  'ALTER TABLE fres_client_billing ADD COLUMN customer_portal TINYINT(1) DEFAULT 0 NOT NULL AFTER test_mail',
  'SELECT ''fres_client_billing.customer_portal: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'balance_before') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN balance_before DECIMAL(12,2) DEFAULT NULL AFTER gross_total, ADD COLUMN balance_after DECIMAL(12,2) DEFAULT NULL AFTER balance_before',
  'SELECT ''fres_invoice.balance_before: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
