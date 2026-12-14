-- "Passwort vergessen" (2026-12-15): einmalige Reset-Links, 1 Stunde gueltig.
-- Gespeichert wird nur der SHA-256-Hash des Links. Entity: src/Entity/FresPasswordReset.php
-- VOR dem Code-Upload ausfuehren. Wiederholbar (IF NOT EXISTS), aendert keine bestehenden Daten.
-- Rueckbau: DROP TABLE fres_password_reset;

CREATE TABLE IF NOT EXISTS fres_password_reset (
  id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME DEFAULT NULL,
  requested_ip VARCHAR(45) DEFAULT NULL,
  user_id INT NOT NULL,
  INDEX IDX_2BAA37D8A76ED395 (user_id),
  INDEX idx_password_reset_user (user_id, created_at),
  INDEX idx_password_reset_expires (expires_at),
  UNIQUE INDEX uk_password_reset_token (token_hash),
  PRIMARY KEY (id),
  CONSTRAINT FK_2BAA37D8A76ED395 FOREIGN KEY (user_id) REFERENCES FRes_accounts (id)
) DEFAULT CHARACTER SET utf8mb4;
