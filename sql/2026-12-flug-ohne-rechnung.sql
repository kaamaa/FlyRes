-- Flugbuch: Status „ohne Rechnung" (ohnerechnung) mit Grund (2026-12-16).
-- Für Flüge, die bewusst nicht berechnet werden (Rundflug mit Gutschein, Werkstattflug, Vereinskonto …).
-- Der Status passt in die vorhandene Spalte (12 Zeichen); neu ist nur die Spalte für den Grund.
-- Wiederholbar. VOR dem Code-Upload einspielen.

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fres_flight' AND COLUMN_NAME = 'no_charge_reason') = 0,
  'ALTER TABLE fres_flight ADD COLUMN no_charge_reason VARCHAR(20) DEFAULT NULL AFTER status',
  'SELECT ''fres_flight.no_charge_reason: schon vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
