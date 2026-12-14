-- Flugzeug- und Lizenztypen nur noch inaktiv (docs/typen-inaktiv-plan.md), Pruefung – rein LESEND.
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-typen-inaktiv-1-pruefung.sql
-- "Inaktiv" ist bei Typen technisch is_deleted = 1 (die bisher geloeschten erscheinen damit als inaktiv).

SELECT 'Flugzeugtypen' AS was, SUM(is_deleted = 1) AS inaktiv, SUM(is_deleted = 0) AS aktiv FROM fres_aircrafttype
UNION ALL
SELECT 'Lizenztypen', SUM(is_deleted = 1), SUM(is_deleted = 0) FROM fres_licencetype;

-- D-EASX: vorher Typ 9 (Platzhalter "Unbekannt"), nachher Typ 12 wie D-ESGP
SELECT a.id, a.kennung, a.aircrafttype, t.shortname
FROM fres_aircraft a LEFT JOIN fres_aircrafttype t ON t.id = a.aircrafttype
WHERE a.kennung IN ('D-EASX', 'D-ESGP');

-- Muss leer sein: aktive Flugzeuge mit inaktivem Typ
SELECT a.id, a.kennung, a.aircrafttype
FROM fres_aircraft a JOIN fres_aircrafttype t ON t.id = a.aircrafttype
WHERE a.is_deleted = 0 AND a.status <> 'inactive' AND t.is_deleted = 1;

-- Muss leer sein: aktive Flugzeugtypen, die einen inaktiven Lizenztyp verlangen
SELECT t.id, t.shortname, l.id AS lizenztyp, l.longname
FROM fres_aircrafttype2licences r
JOIN fres_aircrafttype t ON t.id = r.aircrafttypeid
JOIN fres_licencetype l ON l.id = r.licenceid
WHERE t.is_deleted = 0 AND l.is_deleted = 1;
