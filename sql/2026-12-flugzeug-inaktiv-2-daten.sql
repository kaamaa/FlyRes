-- Flugzeuge nur noch inaktiv (docs/flugzeug-inaktiv-plan.md), Schritt 2: Daten.
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-flugzeug-inaktiv-2-daten.sql
-- Reihenfolge: 1-pruefung -> 2-daten -> 1-pruefung. Wiederholbar.
--
-- * Geloeschte Flugzeuge werden inaktiv (in der Verwaltung unter "Inaktive", reaktivierbar).
--   Ihre Buchungen bleiben unveraendert, auch der alte Status "flugzeug_geloescht".
-- * Nr. 20 ist ein leeres Duplikat von D-EBZU (Nr. 19 hat die Buchungen) und wird entfernt –
--   nur, wenn es weiterhin keine einzige Buchung hat (der Fremdschluessel sichert das zusaetzlich).

UPDATE fres_aircraft
SET is_deleted = 0, deleted_at = NULL, deleted_by = NULL, status = 'inactive'
WHERE is_deleted = 1 AND id <> 20;

DELETE FROM fres_aircraft
WHERE id = 20 AND kennung = 'D-EBZU'
  AND EXISTS (SELECT 1 FROM (SELECT id FROM fres_aircraft WHERE id = 19 AND kennung = 'D-EBZU') x)
  AND NOT EXISTS (SELECT 1 FROM fres_booking b WHERE b.aircraftID = 20);

SELECT SUM(is_deleted = 1) AS geloescht, SUM(status = 'inactive') AS inaktiv, SUM(id = 20) AS duplikat
FROM fres_aircraft;
