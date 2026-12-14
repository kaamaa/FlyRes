-- Flugzeug- und Lizenztypen nur noch inaktiv (docs/typen-inaktiv-plan.md), Schritt 2: Daten.
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-typen-inaktiv-2-daten.sql
-- Reihenfolge: 1-pruefung -> 2-daten -> 1-pruefung. Wiederholbar.
--
-- D-EASX (Nr. 28) hing am Platzhalter-Typ 9 "Unbekannt". Laut Martin ist es eine Bristell B23
-- wie D-ESGP -> gleicher Typ (Nr. 12). Die Typen selbst brauchen keine Aenderung: die bisher
-- geloeschten (is_deleted = 1) erscheinen jetzt als inaktiv.
-- Ausserdem: leeres Duplikat D-ESGP (Nr. 31) entfernen.

UPDATE fres_aircraft
SET aircrafttype = 12
WHERE id = 28 AND kennung = 'D-EASX' AND aircrafttype = 9
  AND EXISTS (SELECT 1 FROM (SELECT id FROM fres_aircrafttype WHERE id = 12 AND clientid = 1) x);

-- D-ESGP war doppelt angelegt (Nr. 30 aktiv mit den Buchungen, Nr. 31 inaktiv ohne Buchung) ->
-- Nr. 31 entfernen, wie D-EBZU Nr. 20 (abgestimmt mit Martin). Nur ohne Buchung; der
-- Fremdschluessel sichert das zusaetzlich.
DELETE FROM fres_aircraft
WHERE id = 31 AND kennung = 'D-ESGP'
  AND EXISTS (SELECT 1 FROM (SELECT id FROM fres_aircraft WHERE id = 30 AND kennung = 'D-ESGP') x)
  AND NOT EXISTS (SELECT 1 FROM fres_booking b WHERE b.aircraftID = 31);

SELECT id, kennung, aircrafttype, status FROM fres_aircraft WHERE id IN (28, 30, 31);
