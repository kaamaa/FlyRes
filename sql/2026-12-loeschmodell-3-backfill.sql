-- Loeschmodell, Schritt 3: Altdaten in die neuen Loesch-Felder uebernehmen (docs/loeschmodell-plan.md, Phase 3)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-loeschmodell-3-backfill.sql
--
-- * Setzt Schritt 1 (sql/2026-12-loeschmodell-1-schema.sql) voraus.
-- * Wiederholbar: jedes UPDATE greift nur auf noch nicht uebernommene Zeilen
--   (is_deleted = 0). Zweiter Lauf aendert 0 Zeilen. Auf Prod VOR und NACH dem
--   Code-Deploy ausfuehren (faengt Loeschungen des alten Codes dazwischen ab).
-- * Aendert NUR is_deleted / deleted_at. status, username, Buchungen bleiben unveraendert
--   (Historie). deleted_by bleibt NULL – der Verantwortliche ist nicht bekannt.
-- * deleted_at nur, wenn es eindeutig im Login steht (Muster geloescht_TT.MM.JJJJ_HH:MM_<Name>).
--   Die Uhrzeit ist die damalige Server-Ortszeit (PHP date()), so wie sie im Login steht.
--   Sonst NULL – kein Datum erfinden, Migrationstag ist nicht Loeschdatum.
-- * Vorher/nachher sql/2026-12-loeschmodell-2-pruefung.sql ausfuehren und vergleichen.

-- Altlast '0000-00-00' in Datumsfeldern: siehe Schritt 1, nur fuer diese Verbindung
SET SESSION sql_mode = REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,', ',');

START TRANSACTION;

-- Benutzer mit Datum im Login
UPDATE fres_accounts
   SET is_deleted = 1,
       deleted_at = STR_TO_DATE(SUBSTRING(username, 11, 16), '%d.%m.%Y_%H:%i')
 WHERE is_deleted = 0
   AND status = 'geloescht'
   AND username REGEXP '^geloescht_[0-9]{2}[.][0-9]{2}[.][0-9]{4}_[0-9]{2}:[0-9]{2}_';
SELECT 'fres_accounts (mit Datum)' AS tabelle, ROW_COUNT() AS uebernommen;

-- Benutzer ohne Datum (Altloeschungen ohne Umbenennung)
UPDATE fres_accounts SET is_deleted = 1 WHERE is_deleted = 0 AND status = 'geloescht';
SELECT 'fres_accounts (ohne Datum)' AS tabelle, ROW_COUNT() AS uebernommen;

UPDATE fres_aircraft SET is_deleted = 1 WHERE is_deleted = 0 AND status = 'geloescht';
SELECT 'fres_aircraft' AS tabelle, ROW_COUNT() AS uebernommen;

UPDATE fres_aircrafttype SET is_deleted = 1 WHERE is_deleted = 0 AND status = 'geloescht';
SELECT 'fres_aircrafttype' AS tabelle, ROW_COUNT() AS uebernommen;

UPDATE fres_userlicences SET is_deleted = 1 WHERE is_deleted = 0 AND status = 'geloescht';
SELECT 'fres_userlicences' AS tabelle, ROW_COUNT() AS uebernommen;

UPDATE fres_licencetype SET is_deleted = 1 WHERE is_deleted = 0 AND status = 'geloescht';
SELECT 'fres_licencetype' AS tabelle, ROW_COUNT() AS uebernommen;

-- changedDate hat "ON UPDATE CURRENT_TIMESTAMP" -> explizit auf sich selbst setzen,
-- sonst wuerde der Backfill das Aenderungsdatum der Notiz auf heute verfaelschen
UPDATE fres_note SET is_deleted = 1, changedDate = changedDate WHERE is_deleted = 0 AND status = 'geloescht';
SELECT 'fres_note' AS tabelle, ROW_COUNT() AS uebernommen;

COMMIT;
