-- Flugbuch, Stufe 2a (2026-12-16). Plan: docs/stufe2-flugbuch-plan.md
-- Entity: src/Entity/Billing/Flight.php, Fremdschluessel: src/Doctrine/SchemaForeignKeys.php
--
-- * VOR dem Code-Upload ausfuehren. Der alte Code laeuft damit unveraendert weiter.
-- * Legt die neue, leere Tabelle fres_flight an und ergaenzt fres_booking um capture_state/capture_note (leer).
--   Bestehende Daten werden nicht veraendert.
-- * Wiederholbar: CREATE TABLE IF NOT EXISTS, neue Spalten nur wenn noch nicht vorhanden.
-- * Zeiten in fres_flight.*_utc sind UTC (Bordbuch), flight_date ist der Flugtag in Ortszeit.
-- * Rueckbau (solange leer): DROP TABLE fres_flight; ALTER TABLE fres_booking DROP COLUMN capture_state, DROP COLUMN capture_note;

CREATE TABLE IF NOT EXISTS fres_flight (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  booking_id INT DEFAULT NULL,
  aircraft_id INT NOT NULL,
  flight_type_id INT NOT NULL,
  pilot_account_id INT NOT NULL,
  invoice_account_id INT DEFAULT NULL,
  instructor_account_id INT DEFAULT NULL,
  flight_date DATE NOT NULL,
  takeoff_utc DATETIME NOT NULL,
  landing_utc DATETIME NOT NULL,
  offblock_utc DATETIME NOT NULL,
  onblock_utc DATETIME NOT NULL,
  flight_minutes SMALLINT NOT NULL,
  block_minutes SMALLINT NOT NULL,
  instructor_minutes SMALLINT DEFAULT 0 NOT NULL,
  continued TINYINT(1) DEFAULT 0 NOT NULL,
  dep_icao CHAR(4) NOT NULL,
  arr_icao CHAR(4) NOT NULL,
  landings SMALLINT DEFAULT 1 NOT NULL,
  landing_fee NUMERIC(12, 5) DEFAULT NULL,
  landing_fee_rule_id INT DEFAULT NULL,
  landing_fee_state VARCHAR(10) DEFAULT 'regel' NOT NULL,
  status VARCHAR(12) DEFAULT 'erfasst' NOT NULL,
  source VARCHAR(10) DEFAULT 'erfasst' NOT NULL,
  legacy_flight_no INT DEFAULT NULL,
  legacy_invoice_no VARCHAR(12) DEFAULT NULL,
  remark VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  is_deleted TINYINT(1) DEFAULT 0 NOT NULL,
  deleted_at DATETIME DEFAULT NULL,
  deleted_by INT DEFAULT NULL,
  INDEX idx_flight_aircraft_time (clientid, aircraft_id, takeoff_utc),
  INDEX idx_flight_pilot_date (clientid, pilot_account_id, flight_date),
  INDEX idx_flight_status (clientid, status),
  INDEX idx_flight_booking (booking_id),
  INDEX idx_flight_aircraft (aircraft_id),
  INDEX idx_flight_type (flight_type_id),
  INDEX idx_flight_pilot (pilot_account_id),
  INDEX idx_flight_invoice_account (invoice_account_id),
  INDEX idx_flight_instructor (instructor_account_id),
  INDEX idx_flight_landing_fee_rule (landing_fee_rule_id),
  INDEX IDX_B37934597F98CD1C (clientid),
  UNIQUE INDEX uniq_flight_legacy (clientid, legacy_flight_no),
  PRIMARY KEY (id),
  CONSTRAINT fk_flight_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id),
  CONSTRAINT fk_flight_booking FOREIGN KEY (booking_id) REFERENCES fres_booking (id),
  CONSTRAINT fk_flight_aircraft FOREIGN KEY (aircraft_id) REFERENCES fres_aircraft (id),
  CONSTRAINT fk_flight_type FOREIGN KEY (flight_type_id) REFERENCES fres_flight_type (id),
  CONSTRAINT fk_flight_pilot FOREIGN KEY (pilot_account_id) REFERENCES fres_accounts (id),
  CONSTRAINT fk_flight_invoice_account FOREIGN KEY (invoice_account_id) REFERENCES fres_accounts (id),
  CONSTRAINT fk_flight_instructor FOREIGN KEY (instructor_account_id) REFERENCES fres_accounts (id),
  CONSTRAINT fk_flight_landing_fee_rule FOREIGN KEY (landing_fee_rule_id) REFERENCES fres_landing_fee_rule (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_booking' AND COLUMN_NAME = 'capture_state') = 0,
  'ALTER TABLE fres_booking ADD COLUMN capture_state VARCHAR(10) DEFAULT NULL, ADD COLUMN capture_note VARCHAR(255) DEFAULT NULL',
  'SELECT ''fres_booking.capture_state: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
