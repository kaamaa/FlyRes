-- Gruppenpreise (z. B. Fluglehrer) lassen sich beenden: neues Feld „gilt bis“ bei den Flugzeugpreisen.
-- Danach zahlt die Gruppe wieder den Preis für alle. Bestehende Preise bleiben offen (NULL), es ändert sich nichts.
-- Vor dem Code-Upload ausführen.
ALTER TABLE fres_aircraft_rate ADD COLUMN valid_to DATE DEFAULT NULL AFTER valid_from;
