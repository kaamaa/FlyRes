-- Abrechnung, Stufe 1: Stammdaten (2026-12-16). Plan: docs/stufe1-stammdaten-plan.md
-- Entities: src/Entity/Billing/*, Fremdschluessel: src/Doctrine/SchemaForeignKeys.php
--
-- * VOR dem Code-Upload ausfuehren. Der alte Code laeuft damit unveraendert weiter.
-- * Legt 10 neue, leere Tabellen an und ERWEITERT zwei bestehende:
--     fres_accounts: firstname 30 -> 60, lastname 30 -> 80, email 50 -> 254 Zeichen (nur laenger)
--     fres_aircraft: neue Spalten mtow_kg, noise_class (leer)
--     fres_client_billing.noise_classes: Liste der Lärmklassen (auch nachträglich ergänzt)
--   Bestehende Daten werden nicht veraendert.
-- * Wiederholbar: CREATE TABLE IF NOT EXISTS, neue Spalten nur wenn noch nicht vorhanden.
-- * Rueckbau (solange die Tabellen leer sind):
--     DROP TABLE fres_account_billing, fres_article_price, fres_article, fres_landing_fee_rule,
--       fres_taxi_rule, fres_instructor_rate, fres_aircraft_rate, fres_flight_type, fres_price_group,
--       fres_client_billing;
--     ALTER TABLE fres_aircraft DROP mtow_kg, DROP noise_class;
--   (die laengeren Felder in fres_accounts koennen bleiben)
-- * Pruefen danach: php bin/console doctrine:schema:validate -> "Database ... OK"

CREATE TABLE IF NOT EXISTS fres_client_billing (
  clientid INT NOT NULL,
  enabled TINYINT DEFAULT 0 NOT NULL,
  sender_name VARCHAR(120) DEFAULT NULL,
  sender_street VARCHAR(100) DEFAULT NULL,
  sender_zip VARCHAR(10) DEFAULT NULL,
  sender_city VARCHAR(60) DEFAULT NULL,
  sender_country CHAR(2) DEFAULT 'DE' NOT NULL,
  sender_email VARCHAR(254) DEFAULT NULL,
  sender_phone VARCHAR(40) DEFAULT NULL,
  vat_id VARCHAR(20) DEFAULT NULL,
  tax_number VARCHAR(30) DEFAULT NULL,
  bank_name VARCHAR(80) DEFAULT NULL,
  iban VARCHAR(34) DEFAULT NULL,
  bic VARCHAR(11) DEFAULT NULL,
  payment_terms_days SMALLINT DEFAULT 14 NOT NULL,
  number_format VARCHAR(30) DEFAULT '{yy}{nnnn}' NOT NULL,
  default_vat_rate NUMERIC(5, 2) DEFAULT '19.00' NOT NULL,
  footer_text LONGTEXT DEFAULT NULL,
  noise_classes VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  PRIMARY KEY (clientid),
  CONSTRAINT fk_client_billing_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_price_group (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  name VARCHAR(60) NOT NULL,
  sort SMALLINT DEFAULT 0 NOT NULL,
  active TINYINT DEFAULT 1 NOT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  UNIQUE INDEX uk_price_group_name (clientid, name),
  INDEX IDX_44900D317F98CD1C (clientid),
  PRIMARY KEY (id),
  CONSTRAINT fk_price_group_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_flight_type (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  code VARCHAR(4) NOT NULL,
  name VARCHAR(60) NOT NULL,
  rate_kind VARCHAR(10) DEFAULT 'charter' NOT NULL,
  with_instructor TINYINT DEFAULT 0 NOT NULL,
  no_landing_fee TINYINT DEFAULT 0 NOT NULL,
  flight_purpose_id INT DEFAULT NULL,
  sort SMALLINT DEFAULT 0 NOT NULL,
  active TINYINT DEFAULT 1 NOT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_flight_type_purpose (flight_purpose_id),
  UNIQUE INDEX uk_flight_type_code (clientid, code),
  INDEX IDX_F794BDA7F98CD1C (clientid),
  PRIMARY KEY (id),
  CONSTRAINT fk_flight_type_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id),
  CONSTRAINT fk_flight_type_flightpurpose FOREIGN KEY (flight_purpose_id) REFERENCES fres_flightpurpose (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_aircraft_rate (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  aircraft_id INT NOT NULL,
  rate_kind VARCHAR(10) NOT NULL,
  valid_from DATE NOT NULL,
  price_per_min NUMERIC(12, 5) NOT NULL,
  vat_rate NUMERIC(5, 2) DEFAULT '19.00' NOT NULL,
  billing_basis VARCHAR(10) DEFAULT 'block' NOT NULL,
  remark VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  price_group_id INT DEFAULT NULL,
  INDEX IDX_1FA8BE419CE2E250 (price_group_id),
  INDEX idx_aircraft_rate_lookup (aircraft_id, rate_kind, valid_from),
  INDEX idx_aircraft_rate_client (clientid),
  INDEX IDX_1FA8BE41846E2F5C (aircraft_id),
  PRIMARY KEY (id),
  CONSTRAINT FK_1FA8BE419CE2E250 FOREIGN KEY (price_group_id) REFERENCES fres_price_group (id),
  CONSTRAINT fk_aircraft_rate_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id),
  CONSTRAINT fk_aircraft_rate_aircraft FOREIGN KEY (aircraft_id) REFERENCES fres_aircraft (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_instructor_rate (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  instructor_account_id INT DEFAULT NULL,
  valid_from DATE NOT NULL,
  price_per_min NUMERIC(12, 5) NOT NULL,
  vat_rate NUMERIC(5, 2) DEFAULT '19.00' NOT NULL,
  remark VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_instructor_rate_lookup (clientid, instructor_account_id, valid_from),
  INDEX idx_instructor_rate_account (instructor_account_id),
  INDEX IDX_D794F647F98CD1C (clientid),
  PRIMARY KEY (id),
  CONSTRAINT fk_instructor_rate_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id),
  CONSTRAINT fk_instructor_rate_account FOREIGN KEY (instructor_account_id) REFERENCES fres_accounts (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_taxi_rule (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  valid_from DATE NOT NULL,
  minutes_before SMALLINT NOT NULL,
  minutes_after SMALLINT NOT NULL,
  airport_icao CHAR(4) DEFAULT NULL,
  aircraft_id INT DEFAULT NULL,
  remark VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_taxi_rule_lookup (clientid, valid_from),
  INDEX idx_taxi_rule_aircraft (aircraft_id),
  INDEX IDX_7C8F5F507F98CD1C (clientid),
  PRIMARY KEY (id),
  CONSTRAINT fk_taxi_rule_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id),
  CONSTRAINT fk_taxi_rule_aircraft FOREIGN KEY (aircraft_id) REFERENCES fres_aircraft (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_landing_fee_rule (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  airport_icao CHAR(4) NOT NULL,
  aircraft_id INT DEFAULT NULL,
  mtow_from INT DEFAULT NULL,
  mtow_to INT DEFAULT NULL,
  noise_class VARCHAR(10) DEFAULT NULL,
  rate_kind VARCHAR(10) DEFAULT NULL,
  weekdays VARCHAR(7) DEFAULT '1234567' NOT NULL,
  time_from TIME DEFAULT NULL,
  time_to TIME DEFAULT NULL,
  valid_from DATE NOT NULL,
  valid_to DATE DEFAULT NULL,
  price NUMERIC(12, 2) NOT NULL,
  price_basis VARCHAR(6) DEFAULT 'netto' NOT NULL,
  vat_rate NUMERIC(5, 2) DEFAULT '19.00' NOT NULL,
  remark VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_landing_fee_lookup (clientid, airport_icao, valid_from),
  INDEX idx_landing_fee_aircraft (aircraft_id),
  INDEX IDX_A4AEBB517F98CD1C (clientid),
  PRIMARY KEY (id),
  CONSTRAINT fk_landing_fee_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id),
  CONSTRAINT fk_landing_fee_aircraft FOREIGN KEY (aircraft_id) REFERENCES fres_aircraft (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_article (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  code VARCHAR(25) NOT NULL,
  name VARCHAR(120) NOT NULL,
  unit VARCHAR(10) DEFAULT 'Stk.' NOT NULL,
  group_name VARCHAR(40) DEFAULT NULL,
  active TINYINT DEFAULT 1 NOT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  UNIQUE INDEX uk_article_code (clientid, code),
  INDEX IDX_F744E4E37F98CD1C (clientid),
  PRIMARY KEY (id),
  CONSTRAINT fk_article_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_article_price (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  valid_from DATE NOT NULL,
  price_net NUMERIC(12, 5) NOT NULL,
  vat_rate NUMERIC(5, 2) DEFAULT '19.00' NOT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  article_id INT NOT NULL,
  price_group_id INT DEFAULT NULL,
  INDEX IDX_A9896C497294869C (article_id),
  INDEX IDX_A9896C499CE2E250 (price_group_id),
  INDEX idx_article_price_lookup (article_id, valid_from),
  INDEX idx_article_price_client (clientid),
  PRIMARY KEY (id),
  CONSTRAINT FK_A9896C497294869C FOREIGN KEY (article_id) REFERENCES fres_article (id),
  CONSTRAINT FK_A9896C499CE2E250 FOREIGN KEY (price_group_id) REFERENCES fres_price_group (id),
  CONSTRAINT fk_article_price_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_account_billing (
  account_id INT NOT NULL,
  clientid INT NOT NULL,
  customer_number VARCHAR(20) DEFAULT NULL,
  access_type VARCHAR(10) DEFAULT 'pilot' NOT NULL,
  salutation VARCHAR(30) DEFAULT NULL,
  title VARCHAR(40) DEFAULT NULL,
  company VARCHAR(128) DEFAULT NULL,
  street VARCHAR(100) DEFAULT NULL,
  zip VARCHAR(10) DEFAULT NULL,
  city VARCHAR(60) DEFAULT NULL,
  country CHAR(2) DEFAULT NULL,
  birth_date DATE DEFAULT NULL,
  birth_place VARCHAR(60) DEFAULT NULL,
  vat_id VARCHAR(20) DEFAULT NULL,
  discount_pct NUMERIC(5, 2) DEFAULT '0.00' NOT NULL,
  invoice_by_mail TINYINT DEFAULT 1 NOT NULL,
  collective_invoice TINYINT DEFAULT 1 NOT NULL,
  remark LONGTEXT DEFAULT NULL,
  legacy_customer_number VARCHAR(6) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  price_group_id INT DEFAULT NULL,
  INDEX IDX_28FE99999CE2E250 (price_group_id),
  INDEX idx_account_billing_client (clientid, access_type),
  UNIQUE INDEX uk_account_billing_number (clientid, customer_number),
  INDEX IDX_28FE99997F98CD1C (clientid),
  PRIMARY KEY (account_id),
  CONSTRAINT FK_28FE99999CE2E250 FOREIGN KEY (price_group_id) REFERENCES fres_price_group (id),
  CONSTRAINT fk_account_billing_account FOREIGN KEY (account_id) REFERENCES fres_accounts (id),
  CONSTRAINT fk_account_billing_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

-- --- bestehende Tabellen erweitern ---
ALTER TABLE fres_accounts
  MODIFY firstname VARCHAR(60) DEFAULT NULL,
  MODIFY lastname VARCHAR(80) DEFAULT NULL,
  MODIFY email VARCHAR(254) DEFAULT NULL;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_aircraft' AND COLUMN_NAME = 'mtow_kg') = 0,
  'ALTER TABLE fres_aircraft ADD mtow_kg INT DEFAULT NULL', 'SELECT ''fres_aircraft.mtow_kg: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_aircraft' AND COLUMN_NAME = 'noise_class') = 0,
  'ALTER TABLE fres_aircraft ADD noise_class VARCHAR(10) DEFAULT NULL', 'SELECT ''fres_aircraft.noise_class: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- Lärmklassen-Liste des Mandanten (für Flugzeuge und Landegebühr-Regeln, z. B. "UL, erhöht, normal")
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_client_billing' AND COLUMN_NAME = 'noise_classes') = 0,
  'ALTER TABLE fres_client_billing ADD noise_classes VARCHAR(255) DEFAULT NULL AFTER footer_text', 'SELECT ''fres_client_billing.noise_classes: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- Herkunfts-Kundennummer neutral benennen (Altsystem statt Produktname); nur wenn noch die alte Spalte da ist
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_account_billing' AND COLUMN_NAME = 'fsm_customer_number') = 1,
  'ALTER TABLE fres_account_billing RENAME COLUMN fsm_customer_number TO legacy_customer_number', 'SELECT ''fres_account_billing.legacy_customer_number: bereits so benannt'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
