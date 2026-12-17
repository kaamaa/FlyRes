-- Stufe 3a: Rechnungen in FlyRes erstellen, zunächst im Probebetrieb (2026-12-17, docs/stufe3a-rechnungen-plan.md).
--  - fres_client_billing: Betriebsart (probe/echt, Start probe) und Test-Adresse für Probe-Mails
--  - fres_invoice: Status (entwurf/abgeschlossen), Modus (probe/echt), Lauf, Fälligkeit, Texte, Abschluss, Storno-Verweis;
--    Nummer darf bei Entwürfen leer sein. Vorhandene (Altsystem-)Belege: abgeschlossen + echt (Standardwerte).
--  - fres_invoice_line.article_id, fres_flight.invoice_id (Entwurf/Rechnung, zu der der Flug gehört)
--  - neu: fres_billing_run (Abrechnungsläufe), fres_invoice_counter (gesperrte, lückenlose Nummernvergabe)
-- Wiederholbar. VOR dem Code-Upload einspielen.

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_client_billing' AND COLUMN_NAME = 'invoice_mode') = 0,
  'ALTER TABLE fres_client_billing ADD COLUMN invoice_mode VARCHAR(5) NOT NULL DEFAULT ''probe'' AFTER enabled',
  'SELECT ''fres_client_billing.invoice_mode: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_client_billing' AND COLUMN_NAME = 'test_mail') = 0,
  'ALTER TABLE fres_client_billing ADD COLUMN test_mail VARCHAR(254) DEFAULT NULL AFTER invoice_mode',
  'SELECT ''fres_client_billing.test_mail: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'status') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN status VARCHAR(14) NOT NULL DEFAULT ''abgeschlossen'' AFTER doc_type',
  'SELECT ''fres_invoice.status: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'mode') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN mode VARCHAR(5) NOT NULL DEFAULT ''echt'' AFTER status',
  'SELECT ''fres_invoice.mode: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'run_id') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN run_id INT DEFAULT NULL AFTER mode',
  'SELECT ''fres_invoice.run_id: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'due_date') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN due_date DATE DEFAULT NULL AFTER invoice_date',
  'SELECT ''fres_invoice.due_date: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'header_text') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN header_text TEXT DEFAULT NULL AFTER subject',
  'SELECT ''fres_invoice.header_text: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'footer_text') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN footer_text TEXT DEFAULT NULL AFTER header_text',
  'SELECT ''fres_invoice.footer_text: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'closed_at') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN closed_at DATETIME DEFAULT NULL AFTER xml_bytes',
  'SELECT ''fres_invoice.closed_at: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'closed_by') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN closed_by VARCHAR(100) DEFAULT NULL AFTER closed_at',
  'SELECT ''fres_invoice.closed_by: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND COLUMN_NAME = 'cancelled_by_id') = 0,
  'ALTER TABLE fres_invoice ADD COLUMN cancelled_by_id INT DEFAULT NULL AFTER cancels_number',
  'SELECT ''fres_invoice.cancelled_by_id: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice_line' AND COLUMN_NAME = 'article_id') = 0,
  'ALTER TABLE fres_invoice_line ADD COLUMN article_id INT DEFAULT NULL AFTER flight_id',
  'SELECT ''fres_invoice_line.article_id: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_flight' AND COLUMN_NAME = 'invoice_id') = 0,
  'ALTER TABLE fres_flight ADD COLUMN invoice_id INT DEFAULT NULL AFTER legacy_invoice_no',
  'SELECT ''fres_flight.invoice_id: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

ALTER TABLE fres_invoice MODIFY number VARCHAR(20) DEFAULT NULL;

CREATE TABLE IF NOT EXISTS fres_billing_run (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  mode VARCHAR(5) NOT NULL,
  cutoff_date DATE NOT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_billing_run_client (clientid, mode),
  PRIMARY KEY(id),
  CONSTRAINT fk_billing_run_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_invoice_counter (
  clientid INT NOT NULL,
  mode VARCHAR(5) NOT NULL,
  year SMALLINT NOT NULL,
  last_no INT NOT NULL,
  PRIMARY KEY(clientid, mode, year),
  CONSTRAINT fk_invoice_counter_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND INDEX_NAME = 'idx_invoice_status') = 0,
  'CREATE INDEX idx_invoice_status ON fres_invoice (clientid, mode, status)', 'SELECT ''idx_invoice_status: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND INDEX_NAME = 'idx_invoice_run') = 0,
  'CREATE INDEX idx_invoice_run ON fres_invoice (run_id)', 'SELECT ''idx_invoice_run: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND INDEX_NAME = 'idx_invoice_cancelled_by') = 0,
  'CREATE INDEX idx_invoice_cancelled_by ON fres_invoice (cancelled_by_id)', 'SELECT ''idx_invoice_cancelled_by: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice_line' AND INDEX_NAME = 'idx_invoice_line_article') = 0,
  'CREATE INDEX idx_invoice_line_article ON fres_invoice_line (article_id)', 'SELECT ''idx_invoice_line_article: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_flight' AND INDEX_NAME = 'idx_flight_invoice') = 0,
  'CREATE INDEX idx_flight_invoice ON fres_flight (invoice_id)', 'SELECT ''idx_flight_invoice: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND CONSTRAINT_NAME = 'fk_invoice_run') = 0,
  'ALTER TABLE fres_invoice ADD CONSTRAINT fk_invoice_run FOREIGN KEY (run_id) REFERENCES fres_billing_run (id)', 'SELECT ''fk_invoice_run: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice' AND CONSTRAINT_NAME = 'fk_invoice_cancelled_by') = 0,
  'ALTER TABLE fres_invoice ADD CONSTRAINT fk_invoice_cancelled_by FOREIGN KEY (cancelled_by_id) REFERENCES fres_invoice (id)', 'SELECT ''fk_invoice_cancelled_by: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_invoice_line' AND CONSTRAINT_NAME = 'fk_invoice_line_article') = 0,
  'ALTER TABLE fres_invoice_line ADD CONSTRAINT fk_invoice_line_article FOREIGN KEY (article_id) REFERENCES fres_article (id)', 'SELECT ''fk_invoice_line_article: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_flight' AND CONSTRAINT_NAME = 'fk_flight_invoice') = 0,
  'ALTER TABLE fres_flight ADD CONSTRAINT fk_flight_invoice FOREIGN KEY (invoice_id) REFERENCES fres_invoice (id)', 'SELECT ''fk_flight_invoice: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
