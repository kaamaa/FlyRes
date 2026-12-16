-- Rabatt-Geschichte je Kunde (2026-12-16): frühere Rabatte mit Zeitraum. Der aktuelle Rabatt bleibt in
-- fres_account_billing.discount_pct. Wiederholbar. VOR dem Code-Upload einspielen.
CREATE TABLE IF NOT EXISTS fres_account_discount (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  account_id INT NOT NULL,
  valid_from DATE DEFAULT NULL,
  valid_to DATE NOT NULL,
  discount_pct NUMERIC(5, 2) NOT NULL,
  remark VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_account_discount_lookup (clientid, account_id, valid_to),
  INDEX idx_account_discount_account (account_id),
  PRIMARY KEY(id),
  CONSTRAINT fk_account_discount_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id),
  CONSTRAINT fk_account_discount_account FOREIGN KEY (account_id) REFERENCES FRes_accounts (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
