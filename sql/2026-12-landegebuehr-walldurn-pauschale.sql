-- Walldürn (EDEW): eingekaufte Landepauschale, an Kunden 4,58333 € netto je Landung, ab 01.04.2026 unbefristet
-- (Martin 2026-12-16). Mandant 1. Gleiche ID 422 lokal und auf Produktion.
-- Voraussetzung: sql/2026-12-landegebuehr-pauschale.sql (Spalte is_flat, Preis mit 5 Nachkommastellen) und der
-- neue Code (sonst kennt der Rechner die Pauschale nicht). Wiederholbar: legt nichts doppelt an.

INSERT INTO fres_landing_fee_rule (id, clientid, airport_icao, aircraft_id, mtow_from, mtow_to, noise_class, rate_kind, weekdays,
  time_from, time_to, valid_from, valid_to, price, price_basis, vat_rate, remark, is_flat, created_at, created_by)
SELECT 422, 1, 'EDEW', NULL, NULL, NULL, NULL, NULL, '1234567', NULL, NULL, '2026-04-01', NULL, 4.58333, 'netto', 19.00,
  'Landepauschale Walldürn (eingekauft), an Kunden 4,58333 € netto je Landung', 1, NOW(), 'martin'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM fres_landing_fee_rule WHERE clientid = 1 AND airport_icao = 'EDEW' AND is_flat = 1)
  AND NOT EXISTS (SELECT 1 FROM fres_landing_fee_rule WHERE id = 422);

SELECT id, airport_icao, valid_from, valid_to, price, is_flat FROM fres_landing_fee_rule WHERE clientid = 1 AND airport_icao = 'EDEW' AND is_flat = 1;
