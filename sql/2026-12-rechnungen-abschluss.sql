-- Stufe 3a Schritt 3: Abschließen mit PDF und E-Rechnung (2026-12-17).
--  - fres_client_billing.contact_name: Ansprechpartner des Absenders (XRechnung verlangt Name, Telefon, Mail – BR-DE-5/6/7)
-- Das Briefpapier (ganzseitiges Bild) liegt als Datei unter var/billing/<Mandant>/briefpapier.jpg, nicht in der DB.
-- Wiederholbar. VOR dem Code-Upload einspielen.
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_client_billing' AND COLUMN_NAME = 'contact_name') = 0,
  'ALTER TABLE fres_client_billing ADD COLUMN contact_name VARCHAR(80) DEFAULT NULL AFTER sender_phone',
  'SELECT ''fres_client_billing.contact_name: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
