-- Sonderpreise (2026-12-17): Regel = Flugzeug + gültig ab + Preis (€/Min netto) + Kunden, die ab demselben Tag gelten.
-- Der Sonderpreis ersetzt den Flugzeugpreis bei Charter- und Schulungsflügen (Lehrer kommt bei Schulung dazu).
-- Ersetzt in der Oberfläche die Preisgruppen. Übernahme: die Charterpreise der bestehenden Preisgruppen werden zu Regeln
-- mit den Kunden der Gruppe; die Kunden werden danach von der Gruppe gelöst, die Gruppen inaktiv (nichts gelöscht).
-- Wiederholbar. VOR dem Code-Upload einspielen.
CREATE TABLE IF NOT EXISTS fres_special_rate (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  aircraft_id INT NOT NULL,
  valid_from DATE NOT NULL,
  price_per_min NUMERIC(12, 5) NOT NULL,
  vat_rate NUMERIC(5, 2) DEFAULT '19.00' NOT NULL,
  legacy_rate_id INT DEFAULT NULL,
  is_deleted TINYINT(1) DEFAULT 0 NOT NULL,
  deleted_at DATETIME DEFAULT NULL,
  deleted_by VARCHAR(100) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  INDEX idx_special_rate_lookup (clientid, aircraft_id, valid_from),
  INDEX idx_special_rate_aircraft (aircraft_id),
  UNIQUE INDEX uniq_special_rate_legacy (legacy_rate_id),
  PRIMARY KEY (id),
  CONSTRAINT fk_special_rate_clientid FOREIGN KEY (clientid) REFERENCES FRes_client (id),
  CONSTRAINT fk_special_rate_aircraft FOREIGN KEY (aircraft_id) REFERENCES FRes_aircraft (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS fres_special_rate_account (
  special_rate_id INT NOT NULL,
  account_id INT NOT NULL,
  INDEX idx_special_rate_account (account_id),
  PRIMARY KEY (special_rate_id, account_id),
  CONSTRAINT fk_special_rate_acc_rate FOREIGN KEY (special_rate_id) REFERENCES fres_special_rate (id),
  CONSTRAINT fk_special_rate_acc_account FOREIGN KEY (account_id) REFERENCES FRes_accounts (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

-- Übernahme der Charterpreise aus Preisgruppen (nur einmal je Gruppenpreis, über legacy_rate_id)
INSERT INTO fres_special_rate (clientid, aircraft_id, valid_from, price_per_min, vat_rate, legacy_rate_id, created_at, created_by)
SELECT r.clientid, r.aircraft_id, r.valid_from, r.price_per_min, r.vat_rate, r.id, NOW(), 'preisgruppen-umstellung'
  FROM fres_aircraft_rate r
 WHERE r.price_group_id IS NOT NULL AND r.rate_kind = 'charter'
   AND NOT EXISTS (SELECT 1 FROM fres_special_rate s WHERE s.legacy_rate_id = r.id);

INSERT IGNORE INTO fres_special_rate_account (special_rate_id, account_id)
SELECT s.id, b.account_id
  FROM fres_special_rate s
  JOIN fres_aircraft_rate r ON r.id = s.legacy_rate_id
  JOIN fres_account_billing b ON b.price_group_id = r.price_group_id AND b.clientid = r.clientid;

UPDATE fres_account_billing b JOIN fres_price_group g ON g.id = b.price_group_id
   SET b.price_group_id = NULL
 WHERE EXISTS (SELECT 1 FROM fres_special_rate s JOIN fres_aircraft_rate r ON r.id = s.legacy_rate_id WHERE r.price_group_id = g.id);

UPDATE fres_price_group g SET g.active = 0
 WHERE EXISTS (SELECT 1 FROM fres_special_rate s JOIN fres_aircraft_rate r ON r.id = s.legacy_rate_id WHERE r.price_group_id = g.id);
