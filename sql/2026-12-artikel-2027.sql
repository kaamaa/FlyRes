-- Neue Artikel ab 01.01.2027 (Martin, 2026-12-17; Bruttopreise, 19 % MwSt, netto = brutto / 1,19).
-- Theoriekurs UL wird neu getrennt vom Theoriekurs LAPL/PPL geführt; der alte Artikel „Theoriekurs" (550 €) bleibt unverändert.
-- Wiederholbar (Kürzel je Mandant eindeutig; Preis nur, wenn noch keiner ab 01.01.2027 da ist).
INSERT IGNORE INTO fres_article (clientid, code, name, unit, group_name, active, created_at, created_by) VALUES
  (1, 'UL-Theorie',    'Theoriekurs UL', 'Stk.', NULL, 1, NOW(), 'preisliste-2027'),
  (1, 'Schnupperflug', 'Schnupperflug',  'Stk.', NULL, 1, NOW(), 'preisliste-2027'),
  (1, 'Rundflug',      'Rundflug',       'Stk.', NULL, 1, NOW(), 'preisliste-2027');

INSERT INTO fres_article_price (clientid, article_id, price_group_id, valid_from, price_net, vat_rate, created_at, created_by)
SELECT 1, ar.id, NULL, '2027-01-01', p.net, 19.00, NOW(), 'preisliste-2027'
  FROM (SELECT 'UL-Theorie' AS code, 630.25210 AS net UNION ALL   -- 750,00 brutto
        SELECT 'Schnupperflug', 289.91597 UNION ALL               -- 345,00 brutto
        SELECT 'Rundflug', 247.89916) p                           -- 295,00 brutto
  JOIN fres_article ar ON ar.clientid = 1 AND ar.code = p.code
 WHERE NOT EXISTS (SELECT 1 FROM fres_article_price x WHERE x.clientid = 1 AND x.article_id = ar.id AND x.price_group_id IS NULL AND x.valid_from = '2027-01-01');
