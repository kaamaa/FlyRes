-- Flugplätze mit Rechnung (Abbuchungsauftrag), 2026-12-18. Entity: src/Entity/Billing/BillingAirfield.php
-- Nur an diesen Plätzen berechnet FlyRes Landegebühren und gleicht sie im Monatsablauf ab; an allen anderen zahlt der
-- Pilot vor Ort. Liste laut Aushang „Landegebühren" (Aero-Service-Worms, Mandant 1).
--
-- * VOR dem Code-Upload ausführen. Wiederholbar (IF NOT EXISTS / INSERT IGNORE).
-- * Ändert außerdem Daten: noch nicht abgerechnete Flüge (Status erfasst/geprüft) an Plätzen OHNE Rechnung, die auf
--   eine Landegebühr warten („ausstehend"), bekommen „keine Landegebühr" (frei). Vorher prüfen:
--     SELECT id, flight_date, arr_icao FROM fres_flight WHERE clientid = 1 AND landing_fee_state = 'ausstehend'
--       AND invoice_id IS NULL AND status IN ('erfasst','geprueft') AND arr_icao NOT IN (SELECT icao FROM fres_billing_airfield WHERE clientid = 1 AND sends_invoice = 1);
-- * Rückbau: DROP TABLE fres_billing_airfield; (die freigestellten Flüge bekommen ihre Gebühr beim nächsten Speichern neu)
-- * Prüfen danach: php bin/console doctrine:schema:validate -> "Database ... OK"

CREATE TABLE IF NOT EXISTS fres_billing_airfield (
  id INT AUTO_INCREMENT NOT NULL,
  clientid INT NOT NULL,
  icao CHAR(4) NOT NULL,
  name VARCHAR(80) DEFAULT NULL,
  sends_invoice TINYINT(1) DEFAULT 1 NOT NULL,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  updated_at DATETIME DEFAULT NULL,
  updated_by VARCHAR(100) DEFAULT NULL,
  UNIQUE INDEX uniq_billing_airfield (clientid, icao),
  PRIMARY KEY(id),
  CONSTRAINT fk_billing_airfield_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;

INSERT IGNORE INTO fres_billing_airfield (clientid, icao, name, sends_invoice, created_at, created_by)
SELECT 1, x.icao, x.name, 1, NOW(), 'aushang-landegebuehren' FROM (
  SELECT 'EDFV' icao, 'Worms' name UNION ALL SELECT 'EDFZ', 'Mainz' UNION ALL SELECT 'EDRY', 'Speyer'
  UNION ALL SELECT 'EDFC', 'Aschaffenburg' UNION ALL SELECT 'EDFM', 'Mannheim' UNION ALL SELECT 'EDGM', 'Mosbach'
  UNION ALL SELECT 'EDRF', 'Bad Dürkheim' UNION ALL SELECT 'EDRP', 'Pirmasens' UNION ALL SELECT 'EDEW', 'Walldürn'
  UNION ALL SELECT 'EDFU', 'Mainbullau' UNION ALL SELECT 'EDFO', 'Michelstadt' UNION ALL SELECT 'EDSB', 'Karlsruhe Baden-Airpark'
  UNION ALL SELECT 'EDRK', 'Koblenz' UNION ALL SELECT 'EDFE', 'Egelsbach' UNION ALL SELECT 'EDTY', 'Schwäbisch Hall'
) x WHERE EXISTS (SELECT 1 FROM fres_client c WHERE c.id = 1);

UPDATE fres_flight SET landing_fee = NULL, landing_fee_rule_id = NULL, landing_fee_state = 'frei'
 WHERE clientid = 1 AND is_deleted = 0 AND invoice_id IS NULL AND status IN ('erfasst', 'geprueft') AND landing_fee_state = 'ausstehend'
   AND arr_icao NOT IN (SELECT icao FROM fres_billing_airfield WHERE clientid = 1 AND sends_invoice = 1);
