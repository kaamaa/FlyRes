-- Shop (2026-12-17): Verkäufe als offene Positionen am Kundenkonto; der Abrechnungslauf nimmt sie bis zum Stichtag
-- mit auf die Monatsrechnung (fres_account_item.invoice_id), die Rechnungsposition merkt sich ihren Verkauf
-- (fres_invoice_line.account_item_id). Löschen nur offener Verkäufe, und nur als Kennzeichen (is_deleted).
-- Wiederholbar. VOR dem Code-Upload einspielen.
CREATE TABLE IF NOT EXISTS fres_account_item (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  account_id INT NOT NULL,
  item_date DATE NOT NULL,
  article_id INT DEFAULT NULL,
  text1 VARCHAR(120) NOT NULL,
  text2 VARCHAR(120) DEFAULT NULL,
  quantity NUMERIC(10, 3) NOT NULL,
  unit VARCHAR(10) DEFAULT NULL,
  unit_price NUMERIC(14, 5) NOT NULL,
  discount_pct NUMERIC(5, 2) DEFAULT '0.00' NOT NULL,
  vat_rate NUMERIC(5, 2) NOT NULL,
  net NUMERIC(12, 2) NOT NULL,
  invoice_id INT DEFAULT NULL,
  is_deleted TINYINT(1) DEFAULT 0 NOT NULL,
  deleted_at DATETIME DEFAULT NULL,
  deleted_by VARCHAR(100) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_item_open (clientid, invoice_id, item_date),
  INDEX idx_item_account (account_id),
  INDEX idx_item_article (article_id),
  INDEX idx_item_invoice (invoice_id),
  PRIMARY KEY (id),
  CONSTRAINT fk_item_clientid FOREIGN KEY (clientid) REFERENCES FRes_client (id),
  CONSTRAINT fk_item_account FOREIGN KEY (account_id) REFERENCES FRes_accounts (id),
  CONSTRAINT fk_item_article FOREIGN KEY (article_id) REFERENCES fres_article (id),
  CONSTRAINT fk_item_invoice FOREIGN KEY (invoice_id) REFERENCES fres_invoice (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice_line' AND COLUMN_NAME = 'account_item_id') = 0,
  'ALTER TABLE fres_invoice_line ADD COLUMN account_item_id INT DEFAULT NULL AFTER article_id, ADD INDEX idx_invoice_line_item (account_item_id),
     ADD CONSTRAINT fk_invoice_line_item FOREIGN KEY (account_item_id) REFERENCES fres_account_item (id)',
  'SELECT ''fres_invoice_line.account_item_id: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
