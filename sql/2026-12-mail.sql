-- Mail-Paket (2026-12-17):
--  - fres_account_mail: je Konto zweite Mailadresse (kein Login, darf mehrfach vorkommen) mit Bestätigung, Häkchen,
--    welche Adresse Rechnungen bzw. Buchungsmails bekommt, und „Hauptadresse noch unbestätigt“ (neue Konten).
--    Fehlt die Zeile, gilt: Hauptadresse bestätigt, Rechnungen an die Hauptadresse, keine zweite Adresse.
--  - fres_mail_verification: Bestätigungslinks (nur Hash) für neue/geänderte Adressen; slot 1 = Hauptadresse, 2 = zweite.
-- Wiederholbar. VOR dem Code-Upload einspielen.
CREATE TABLE IF NOT EXISTS fres_account_mail (
  account_id INT NOT NULL,
  clientid INT NOT NULL,
  main_unverified TINYINT(1) DEFAULT 0 NOT NULL,
  main_invoices TINYINT(1) DEFAULT 1 NOT NULL,
  email2 VARCHAR(254) DEFAULT NULL,
  email2_verified_at DATETIME DEFAULT NULL,
  email2_invoices TINYINT(1) DEFAULT 0 NOT NULL,
  email2_bookings TINYINT(1) DEFAULT 0 NOT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_account_mail_client (clientid),
  PRIMARY KEY (account_id),
  CONSTRAINT fk_account_mail_account FOREIGN KEY (account_id) REFERENCES FRes_accounts (id),
  CONSTRAINT fk_account_mail_clientid FOREIGN KEY (clientid) REFERENCES FRes_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_mail_verification (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  account_id INT NOT NULL,
  slot SMALLINT NOT NULL,
  email VARCHAR(254) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  expires_at DATETIME NOT NULL,
  confirmed_at DATETIME DEFAULT NULL,
  cancelled_at DATETIME DEFAULT NULL,
  UNIQUE INDEX uk_mail_verification_token (token_hash),
  INDEX idx_mail_verification_account (account_id, slot),
  INDEX idx_mail_verification_client (clientid),
  PRIMARY KEY (id),
  CONSTRAINT fk_mail_verification_account FOREIGN KEY (account_id) REFERENCES FRes_accounts (id),
  CONSTRAINT fk_mail_verification_clientid FOREIGN KEY (clientid) REFERENCES FRes_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;
