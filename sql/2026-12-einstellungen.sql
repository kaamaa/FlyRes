-- Globale Einstellungen (2026-12-15), zuerst fuer die Backup-Meldungen (System -> Reiter "Backup").
-- Entity: src/Entity/FresSetting.php, Zugriff: src/Service/SettingsStore.php
-- VOR dem Code-Upload ausfuehren. Wiederholbar (IF NOT EXISTS), aendert keine bestehenden Daten.
-- Rueckbau: DROP TABLE fres_setting;

CREATE TABLE IF NOT EXISTS fres_setting (
  name VARCHAR(64) NOT NULL,
  value LONGTEXT NOT NULL,
  updated_at DATETIME NOT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  PRIMARY KEY (name)
) DEFAULT CHARACTER SET utf8mb4;
