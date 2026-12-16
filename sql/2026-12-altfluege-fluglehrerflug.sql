-- Klärungsfälle ab 2023, bei denen ein Fluglehrer selbst flog → ohne Rechnung (Fluglehrerflug), mit Martin
-- abgestimmt 2026-12-16. Gleiche Regel wie FlightImporter::noChargeReason: Pilot hat FI-Recht, oder war im Altsystem
-- Lehrer und flog ohne Lehrer an Bord. ERST NACH dem Code-Upload (Grund „lehrer“ muss bekannt sein). Wiederholbar.
UPDATE fres_flight f
   SET f.status = 'ohnerechnung', f.no_charge_reason = 'lehrer', f.updated_by = 'altsystem-import', f.updated_at = NOW()
 WHERE f.source = 'altsystem' AND f.status = 'gesperrt' AND f.flight_date >= '2023-01-01'
   AND (EXISTS (SELECT 1 FROM FRes_user2Functions uf JOIN FRes_function fn ON fn.id = uf.functionid
                 WHERE uf.userid = f.pilot_account_id AND fn.role = 'ROLE_FI')
        OR (f.instructor_account_id IS NULL
            AND EXISTS (SELECT 1 FROM (SELECT DISTINCT instructor_account_id AS id FROM fres_flight
                                        WHERE instructor_account_id IS NOT NULL) l WHERE l.id = f.pilot_account_id)));
