-- Preise ab 01.01.2027 (Preisliste von Martin, 2026-12-17; Bruttopreise je Stunde bzw. je Stück, 19 % MwSt).
-- Neue Einträge „gültig ab", nichts wird überschrieben: bis 31.12.2026 gelten die bisherigen Preise.
-- Flugzeuge: Standardpreis (ohne Preisgruppe), Charter, Blockzeit; €/Min netto = brutto / 1,19 / 60 (5 Stellen).
-- Sonderpreis-Gruppen (D-MHMI, D-ESGP) bleiben unverändert. Wiederholbar (legt nichts doppelt an).
INSERT INTO fres_aircraft_rate (clientid, aircraft_id, rate_kind, valid_from, price_per_min, vat_rate, billing_basis, remark, created_at, created_by, price_group_id)
SELECT 1, a.id, 'charter', '2027-01-01', p.ppm, 19.00, 'block', CONCAT('Preisliste ab 01.01.2027: ', p.brutto, ' € brutto/h'), NOW(), 'preisliste-2027', NULL
  FROM (SELECT 'D-MHMI' AS k, 1.93277 AS ppm, '138,00' AS brutto UNION ALL   -- C42B
        SELECT 'D-MBBZ', 2.03081, '145,00' UNION ALL                       -- C42C
        SELECT 'D-EREC', 2.46499, '176,00' UNION ALL                       -- DA20
        SELECT 'D-EASH', 2.29692, '164,00' UNION ALL                       -- SportStar
        SELECT 'D-ESGP', 3.15126, '225,00' UNION ALL                       -- B23
        SELECT 'D-MMTJ', 2.24090, '160,00') p                              -- UL-Bristell
  JOIN FRes_aircraft a ON a.clientid = 1 AND a.kennung = p.k AND a.is_deleted = 0
 WHERE NOT EXISTS (SELECT 1 FROM fres_aircraft_rate r WHERE r.clientid = 1 AND r.aircraft_id = a.id AND r.rate_kind = 'charter'
                     AND r.price_group_id IS NULL AND r.valid_from = '2027-01-01');

-- Artikel (Standardpreis, netto = brutto / 1,19)
INSERT INTO fres_article_price (clientid, article_id, price_group_id, valid_from, price_net, vat_rate, created_at, created_by)
SELECT 1, ar.id, NULL, '2027-01-01', p.net, 19.00, NOW(), 'preisliste-2027'
  FROM (SELECT 'PPL-Theorie' AS code, 672.26891 AS net UNION ALL   -- Theoriekurs LAPL/PPL 800,00 brutto
        SELECT 'Vewgeb.', 168.06723) p                             -- Verwaltungsgebühr 200,00 brutto
  JOIN fres_article ar ON ar.clientid = 1 AND ar.code = p.code
 WHERE NOT EXISTS (SELECT 1 FROM fres_article_price x WHERE x.clientid = 1 AND x.article_id = ar.id AND x.price_group_id IS NULL AND x.valid_from = '2027-01-01');
