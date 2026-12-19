-- Worms (EDFV) schickt derzeit keine Rechnung über Landegebühren (kein Vertrag, Martin 2026-12-19): Merker aus.
-- Damit berechnet FlyRes für neu erfasste/geänderte Flüge in Worms keine Landegebühr mehr. Wiederholbar.
-- Rückbau: UPDATE fres_billing_airfield SET sends_invoice = 1 WHERE clientid = 1 AND icao = 'EDFV';
UPDATE fres_billing_airfield SET sends_invoice = 0, updated_at = NOW(), updated_by = 'martin-2026-12-19'
 WHERE clientid = 1 AND icao = 'EDFV';
