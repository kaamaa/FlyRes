-- Versand der Rechnungen (2026-12-17): eigener Schritt nach dem Abschließen.
--  - fres_invoice.sent_at/sent_by/sent_to/sent_channel: wann, von wem, an wen, wie (mail/post) versendet
--  - fres_invoice.send_error: letzter Fehler beim Mailversand (leer nach Erfolg)
--  - fres_client_billing.mail_subject/mail_text/mail_bcc: Betreff, Text (mit Platzhaltern) und Kopie-Adresse der Rechnungs-Mail
-- Wiederholbar. VOR dem Code-Upload einspielen.
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'sent_at') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN sent_at DATETIME DEFAULT NULL AFTER closed_by, ADD COLUMN sent_by VARCHAR(100) DEFAULT NULL AFTER sent_at,
     ADD COLUMN sent_to VARCHAR(254) DEFAULT NULL AFTER sent_by, ADD COLUMN sent_channel VARCHAR(10) DEFAULT NULL AFTER sent_to,
     ADD COLUMN send_error VARCHAR(255) DEFAULT NULL AFTER sent_channel',
  'SELECT ''fres_invoice.sent_at: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND INDEX_NAME = 'idx_invoice_sent') = 0,
  'CREATE INDEX idx_invoice_sent ON fres_invoice (clientid, status, sent_at)',
  'SELECT ''idx_invoice_sent: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_client_billing' AND COLUMN_NAME = 'mail_subject') = 0,
  'ALTER TABLE fres_client_billing ADD COLUMN mail_subject VARCHAR(200) DEFAULT NULL AFTER test_mail, ADD COLUMN mail_text LONGTEXT DEFAULT NULL AFTER mail_subject,
     ADD COLUMN mail_bcc VARCHAR(254) DEFAULT NULL AFTER mail_text',
  'SELECT ''fres_client_billing.mail_subject: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
