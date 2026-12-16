-- Flugart „Ausbildung Solo" (Mandant 1): Fluglehrer wird auch beim Soloflug berechnet (Martin 2026-12-16).
-- Damit ist im Flugbuch ein Lehrer Pflicht und seine Zeit (= Blockzeit) wird wie bei der Ausbildung abgerechnet.
-- Altsystem-Befund 2024–2026: 738 von 769 Soloflügen haben einen Lehrer eingetragen.
UPDATE fres_flight_type
   SET with_instructor = 1, updated_at = NOW(), updated_by = 'sql-2026-12-solo'
 WHERE clientid = 1 AND code = 'S' AND with_instructor = 0;
