-- Phase C: Kundenkonto (Kontokorrent) wie das Hauptbuch des Altsystems (2026-12-17, docs/abrechnung-phasen-konzept.md).
-- Jede Bewegung ist eine Buchung: Rechnung (−Brutto), Zahlung (+), Vortrag 2015 (±), Korrektur. Kontostand = Summe
-- der gültigen Buchungen im Echtbetrieb – nie gespeichert. Altsystem-Buchungen kommen per Import (legacy_key, wiederholbar),
-- FlyRes legt Buchungen beim Abschließen einer Rechnung und beim Erfassen einer Zahlung an. Zahlungen werden nie gelöscht,
-- sondern storniert (cancelled_*). Probe-Buchungen (mode = 'probe') zählen nicht und gehen beim Zurücksetzen weg.
-- Wiederholbar. VOR dem Code-Upload einspielen.
CREATE TABLE IF NOT EXISTS fres_ledger_entry (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  account_id INT DEFAULT NULL,
  customer_number VARCHAR(20) DEFAULT NULL,
  entry_date DATE NOT NULL,
  kind VARCHAR(10) NOT NULL,
  method VARCHAR(12) DEFAULT NULL,
  amount DECIMAL(12,2) NOT NULL,
  text VARCHAR(255) DEFAULT NULL,
  reference VARCHAR(30) DEFAULT NULL,
  invoice_id INT DEFAULT NULL,
  mode VARCHAR(5) DEFAULT 'echt' NOT NULL,
  source VARCHAR(12) DEFAULT 'flyres' NOT NULL,
  legacy_key VARCHAR(40) DEFAULT NULL,
  cancelled_at DATETIME DEFAULT NULL,
  cancelled_by VARCHAR(100) DEFAULT NULL,
  cancel_reason VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_ledger_account (clientid, account_id, entry_date),
  INDEX idx_ledger_customer (clientid, customer_number),
  INDEX idx_ledger_invoice (invoice_id),
  INDEX idx_ledger_account_id (account_id),
  UNIQUE INDEX uniq_ledger_legacy (clientid, legacy_key),
  PRIMARY KEY(id),
  CONSTRAINT fk_ledger_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id),
  CONSTRAINT fk_ledger_account FOREIGN KEY (account_id) REFERENCES fres_accounts (id),
  CONSTRAINT fk_ledger_invoice FOREIGN KEY (invoice_id) REFERENCES fres_invoice (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
