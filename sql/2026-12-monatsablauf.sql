-- Monatsablauf mit Übersichten (2026-12-18): Bestätigungen je Monat – Shop vollständig, Landegebühren je Platz geprüft.
-- Entity: src/Entity/Billing/MonthCheck.php
--
-- * VOR dem Code-Upload ausführen. Der alte Code läuft damit unverändert weiter (neue, leere Tabelle).
-- * Wiederholbar (CREATE TABLE IF NOT EXISTS).
-- * Rückbau: DROP TABLE fres_month_check;
-- * Prüfen danach: php bin/console doctrine:schema:validate -> "Database ... OK"

CREATE TABLE IF NOT EXISTS fres_month_check (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  month DATE NOT NULL,
  area VARCHAR(10) NOT NULL,
  ref VARCHAR(10) DEFAULT '' NOT NULL,
  doc_number VARCHAR(40) DEFAULT NULL,
  doc_amount NUMERIC(12, 2) DEFAULT NULL,
  checked_at DATETIME DEFAULT NULL,
  checked_by VARCHAR(100) DEFAULT NULL,
  checked_count INT DEFAULT NULL,
  checked_amount NUMERIC(12, 2) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  UNIQUE INDEX uniq_month_check (clientid, month, area, ref),
  PRIMARY KEY(id),
  CONSTRAINT fk_month_check_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
