-- Historie: die 6 Flugzeuge aus dem Altsystem, die es in FlyRes noch nicht gibt, als INAKTIVE Flugzeuge anlegen
-- (2026-12-16). Nur damit ihre alten Flüge (2013–2022) übernommen werden können – nicht buchbar.
-- Typen: C42 (2), Dynamic WT9 (3), SportStar RTC (4); Renegade und TB10 ohne eigenen Typ → „Unbekannt" (9).
-- Wiederholbar (legt nur an, was fehlt). VOR der Flugübernahme einspielen; Mandant 1.

INSERT INTO FRes_aircraft (clientid, aircraft, kennung, status, aircrafttype, advancebooking, is_deleted, mtow_kg)
SELECT 1, x.aircraft, x.kennung, 'inactive', x.typ, 0, 0, x.mtow
  FROM (SELECT 'C42B (Altsystem)' AS aircraft, 'D-MASN' AS kennung, 2 AS typ, 472 AS mtow
        UNION ALL SELECT 'SportStar (Altsystem)', 'D-EVBS', 4, 600
        UNION ALL SELECT 'Dynamic (Altsystem)',   'D-MTGN', 3, 473
        UNION ALL SELECT 'C42A (Altsystem)',      'D-MCOH', 2, 472
        UNION ALL SELECT 'Renegade (Altsystem)',  'D-MLMW', 9, NULL
        UNION ALL SELECT 'TB10 (Altsystem)',      'D-EEER', 9, NULL) x
 WHERE EXISTS (SELECT 1 FROM FRes_aircrafttype t WHERE t.id = x.typ AND t.clientid = 1)
   AND NOT EXISTS (SELECT 1 FROM FRes_aircraft a WHERE a.clientid = 1 AND a.kennung = x.kennung);

SELECT kennung, aircraft, status, aircrafttype FROM FRes_aircraft WHERE clientid = 1 AND aircraft LIKE '%(Altsystem)' ORDER BY kennung;
