-- Preisgruppe „Fluglehrer" (2026-12-18) für Mandant 1 (Aero-Service-Worms): Charterpreise der Fluglehrer für ihre eigenen Flüge.
-- Quelle: Mail ASW vom 24.05.2025 („Charterpreise Gebühren Fluglehrer"), Preise inkl. Sprit und 19 % MwSt, gültig ab 24.05.2025.
--   Bristell B23 136 € · SportStar RTC 110 € · Katana DA20 110 € · Ikarus C42 95 € · Bristell LSA-K 120 € (je Stunde Blockzeit)
-- Gilt im Code automatisch für alle Nutzer mit der Funktion Fluglehrer (ohne eigene Preisgruppe); Flugzeuge ohne Fluglehrer-Preis = Standardpreis.
-- Reine Daten, wiederholbar (legt nichts doppelt an). Kann vor oder nach dem Code-Upload eingespielt werden.

INSERT INTO fres_price_group (clientid, name, sort, active, created_at, created_by)
SELECT 1, 'Fluglehrer', 1, 1, NOW(), 'mail-2025-05-24'
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM fres_price_group WHERE clientid = 1 AND name = 'Fluglehrer');

SET @g = (SELECT id FROM fres_price_group WHERE clientid = 1 AND name = 'Fluglehrer' ORDER BY id LIMIT 1);

-- €/Min netto = brutto / 1,19 / 60 (auf 5 Stellen, ergibt wieder genau den Bruttopreis je Stunde)
INSERT INTO fres_aircraft_rate (clientid, aircraft_id, rate_kind, valid_from, price_per_min, vat_rate, billing_basis, remark, created_at, created_by, price_group_id)
SELECT 1, p.aircraft_id, 'charter', '2025-05-24', p.ppm, 19.00, 'block', p.remark, NOW(), 'mail-2025-05-24', @g
  FROM (SELECT a.id AS aircraft_id, v.ppm, v.remark
          FROM (SELECT 'D-ESGP' AS kennung, 1.90476 AS ppm, 'Fluglehrer 136 € brutto/Std. (Mail 24.05.2025)' AS remark
                UNION ALL SELECT 'D-EASH', 1.54062, 'Fluglehrer 110 € brutto/Std. (Mail 24.05.2025)'
                UNION ALL SELECT 'D-EREC', 1.54062, 'Fluglehrer 110 € brutto/Std. (Mail 24.05.2025)'
                UNION ALL SELECT 'D-MMTJ', 1.68067, 'Fluglehrer 120 € brutto/Std. (Mail 24.05.2025)'
                UNION ALL SELECT 'D-MHMI', 1.33053, 'Fluglehrer 95 € brutto/Std. (Mail 24.05.2025)'
                UNION ALL SELECT 'D-MBBZ', 1.33053, 'Fluglehrer 95 € brutto/Std. (Mail 24.05.2025)') v
          JOIN FRes_aircraft a ON a.clientid = 1 AND a.kennung = v.kennung AND a.is_deleted = 0) p
 WHERE @g IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM fres_aircraft_rate r WHERE r.clientid = 1 AND r.aircraft_id = p.aircraft_id AND r.rate_kind = 'charter'
                     AND r.price_group_id = @g AND r.valid_from = '2025-05-24');

-- Kontrolle
SELECT a.kennung, r.valid_from, ROUND(r.price_per_min * 60 * 1.19, 2) AS eur_h_brutto
  FROM fres_aircraft_rate r JOIN FRes_aircraft a ON a.id = r.aircraft_id
 WHERE r.price_group_id = @g ORDER BY a.kennung;
