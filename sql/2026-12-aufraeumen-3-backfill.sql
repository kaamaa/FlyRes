-- Aufraeumen 12/2026, Schritt 3: geloeschte Schulungszeiten in is_deleted uebernehmen (B2)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-aufraeumen-3-backfill.sql
--
-- * Setzt Schritt 1 voraus. Wiederholbar (zweiter Lauf = 0 Zeilen).
--   Auf Prod VOR und NACH dem Code-Upload ausfuehren.
-- * Aendert nur is_deleted. status bleibt (Historie); deleted_at/deleted_by bleiben NULL –
--   Zeitpunkt und Person sind bei Altdaten nicht bekannt.

START TRANSACTION;

UPDATE fres_fi_availability SET is_deleted = 1 WHERE is_deleted = 0 AND status = 'geloescht';
SELECT 'fres_fi_availability' AS tabelle, ROW_COUNT() AS uebernommen;

COMMIT;
