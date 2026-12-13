-- Flugzeuge nur noch inaktiv (docs/flugzeug-inaktiv-plan.md), Pruefung – rein LESEND.
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-flugzeug-inaktiv-1-pruefung.sql
-- Vorher: geloescht > 0, Duplikat D-EBZU (Nr. 20) vorhanden.
-- Nachher: geloescht = 0, Duplikat = 0, Buchungen je Flugzeug unveraendert.

SELECT SUM(is_deleted = 1)                          AS geloescht,
       SUM(is_deleted = 0 AND status = 'inactive')  AS inaktiv,
       SUM(is_deleted = 0 AND status <> 'inactive') AS aktiv,
       SUM(id = 20)                                 AS duplikat_d_ebzu,
       COUNT(*)                                     AS gesamt
FROM fres_aircraft;

-- Je Flugzeug ausserhalb der aktiven Flotte: Buchungen gesamt (darf sich nicht aendern)
SELECT a.id, a.clientid, a.kennung, a.aircraft, a.status, a.is_deleted,
       (SELECT COUNT(*) FROM fres_booking b WHERE b.aircraftID = a.id) AS buchungen
FROM fres_aircraft a
WHERE a.is_deleted = 1 OR a.status = 'inactive'
ORDER BY a.clientid, a.id;

-- Zukuenftige aktive Buchungen auf nicht aktiven Flugzeugen (sollte leer sein)
SELECT b.aircraftID, COUNT(*) AS zukuenftige_buchungen
FROM fres_booking b JOIN fres_aircraft a ON a.id = b.aircraftID
WHERE (a.is_deleted = 1 OR a.status = 'inactive')
  AND b.itemstop > NOW()
  AND b.status NOT IN ('storniert', 'flugzeug_geloescht', 'user_geloescht')
GROUP BY b.aircraftID;

-- Pruefsumme aller Buchungen (vorher/nachher gleich)
SELECT COUNT(*) AS buchungen, SUM(CRC32(CONCAT_WS('|', id, aircraftID, status, changedDate))) AS pruefsumme
FROM fres_booking;
