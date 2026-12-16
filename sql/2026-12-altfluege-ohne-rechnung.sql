-- Einordnung der restlichen blockierten Altflüge (mit Martin abgestimmt 2026-12-16), gleiche Regel wie in
-- FlightImporter::noChargeReason: blockiert bis 2022 → ohne Rechnung (Sonstiges, verjährt), Rundflüge 2026 → Gutschein.
-- Nur Flüge aus dem Altsystem, die noch auf Klärung stehen. Wiederholbar.
UPDATE fres_flight f
  JOIN fres_flight_type t ON t.id = f.flight_type_id
   SET f.status = 'ohnerechnung', f.no_charge_reason = 'sonstiges', f.updated_by = 'altsystem-import', f.updated_at = NOW()
 WHERE f.source = 'altsystem' AND f.status = 'gesperrt' AND f.flight_date < '2023-01-01';

UPDATE fres_flight f
  JOIN fres_flight_type t ON t.id = f.flight_type_id
   SET f.status = 'ohnerechnung', f.no_charge_reason = 'gutschein', f.updated_by = 'altsystem-import', f.updated_at = NOW()
 WHERE f.source = 'altsystem' AND f.status = 'gesperrt' AND f.flight_date >= '2026-01-01' AND t.code = 'R';
