-- Fremdschluessel (A3), Schritt 1: Daten vorbereiten – verwaiste Verweise aufloesen
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-fremdschluessel-1-daten.sql
--
-- Vorher verweisen (Stand 2026-12-13):
--   * 82 Buchungen (Aug.–Nov. 2012) auf Flugzeug 14, das damals physisch entfernt wurde
--   * 4 Flugzeuge auf die nicht mehr vorhandenen Flugzeugtypen 3, 5, 7, 9
-- Loesung nach dem Grundsatz "nichts loeschen, nichts erfinden":
--   * Typ 3 = Dynamic WT9 und Typ 7 = Skylane werden unter ihren urspruenglichen Nummern neu
--     angelegt (UL-Anforderungen wie C42, jeweils mit eigenem ASW-Checkflug) – abgestimmt mit Martin.
--   * Typ 5, Typ 9 und Flugzeug 14 werden als geloeschte Platzhalter angelegt (Historie bleibt).
--   * Flugplatz 0 (= keiner) wird NULL.
-- Wiederholbar: legt nur an, was fehlt.

-- --- Flugzeugtyp 3: Dynamic WT9 (Mandant 1, fuer Flugzeug 13 D-MTNR) ---
INSERT INTO fres_aircrafttype (id, clientid, shortname, longname, status, is_deleted)
SELECT 3, 1, 'Dynamic WT9', 'Aerospool Dynamic WT9', '0', 0 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM fres_aircrafttype WHERE id = 3);

-- --- Flugzeugtyp 7: Skylane (Mandant 1, fuer Flugzeug 21 D-MBEH) ---
INSERT INTO fres_aircrafttype (id, clientid, shortname, longname, status, is_deleted)
SELECT 7, 1, 'Skylane', 'Skylane (UL)', '0', 0 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM fres_aircrafttype WHERE id = 7);

-- Anforderungen wie C42: Medical (Kl. 1, Kl. 2, LAPL), UL-Lizenz SPL, UL-Uebungsflug + eigener Checkflug
--   8/9/32 = Medical, 4 = SPL, 15 = UL-Uebungsflug, 24 = Checkflug Dynamic WT9, 34 = Checkflug Skyline
INSERT INTO fres_aircrafttype2licences (aircrafttypeid, licenceid)
SELECT x.t, x.l FROM (
  SELECT 3 t, 8 l UNION ALL SELECT 3, 9 UNION ALL SELECT 3, 32 UNION ALL SELECT 3, 4 UNION ALL SELECT 3, 15 UNION ALL SELECT 3, 24
  UNION ALL SELECT 7, 8 UNION ALL SELECT 7, 9 UNION ALL SELECT 7, 32 UNION ALL SELECT 7, 4 UNION ALL SELECT 7, 15 UNION ALL SELECT 7, 34
) x
WHERE NOT EXISTS (SELECT 1 FROM fres_aircrafttype2licences a WHERE a.aircrafttypeid = x.t AND a.licenceid = x.l);

-- --- Platzhalter (geloescht) fuer Flugzeugtyp 5 (Mandant 2) und 9 (Mandant 1) ---
INSERT INTO fres_aircrafttype (id, clientid, shortname, longname, status, is_deleted)
SELECT 5, 2, 'Unbekannt', 'Unbekannter Flugzeugtyp (frueher entfernt)', 'geloescht', 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM fres_aircrafttype WHERE id = 5);
INSERT INTO fres_aircrafttype (id, clientid, shortname, longname, status, is_deleted)
SELECT 9, 1, 'Unbekannt', 'Unbekannter Flugzeugtyp (frueher entfernt)', 'geloescht', 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM fres_aircrafttype WHERE id = 9);

-- --- Platzhalter (geloescht) fuer Flugzeug 14 – 82 Buchungen von 2012 bleiben als Historie ---
INSERT INTO fres_aircraft (id, clientid, aircraft, kennung, status, aircrafttype, advancebooking, is_deleted)
SELECT 14, 1, 'Unbekanntes Flugzeug (vor 2013 entfernt)', '?', 'geloescht', 9, 0, 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM fres_aircraft WHERE id = 14);

-- --- Flugplatz 0 = keiner -> NULL (changedDate nicht verfaelschen) ---
UPDATE fres_booking SET airfieldID = NULL, changedDate = changedDate WHERE airfieldID = 0;

SELECT 'Flugzeugtypen' AS was, COUNT(*) AS anzahl FROM fres_aircrafttype WHERE id IN (3, 5, 7, 9)
UNION ALL SELECT 'Anforderungen WT9/Skylane', COUNT(*) FROM fres_aircrafttype2licences WHERE aircrafttypeid IN (3, 7)
UNION ALL SELECT 'Platzhalter Flugzeug 14', COUNT(*) FROM fres_aircraft WHERE id = 14;
