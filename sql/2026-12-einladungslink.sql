-- Einladungslink fuer neue Nutzer (2026-12-15): Spalte "purpose" in fres_password_reset.
--   reset  = "Passwort vergessen" (1 Stunde gueltig)
--   invite = Einladung/Link durch einen Admin (7 Tage gueltig)
-- VOR dem Code-Upload ausfuehren. Voraussetzung: sql/2026-12-passwort-vergessen.sql ist gelaufen.
-- Wiederholbar: legt die Spalte nur an, wenn sie fehlt. Bestehende Eintraege werden "reset".
-- Rueckbau: ALTER TABLE fres_password_reset DROP COLUMN purpose;

SET @fehlt = (SELECT COUNT(*) = 0 FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'fres_password_reset' AND column_name = 'purpose');
SET @sql = IF(@fehlt,
  'ALTER TABLE fres_password_reset ADD purpose VARCHAR(10) DEFAULT ''reset'' NOT NULL',
  'SELECT ''purpose ist schon da'' AS hinweis');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
