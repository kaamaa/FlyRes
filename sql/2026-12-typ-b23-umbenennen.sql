-- Flugzeugtyp 12 umbenennen: seit D-EASX und D-ESGP beide darunter laufen (B23 und B23 iS),
-- heisst er allgemein "Bristell B23" (Wunsch Martin, 2026-12-14). Wiederholbar.
-- Danach var/cache/prod leeren (Second-Level-Cache haelt den alten Namen).

UPDATE fres_aircrafttype
SET longname = 'Bristell B23', shortname = 'B23'
WHERE id = 12 AND clientid = 1;

SELECT id, shortname, longname FROM fres_aircrafttype WHERE id = 12;
