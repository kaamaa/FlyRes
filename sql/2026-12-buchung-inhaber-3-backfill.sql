-- Buchung-Inhaber, Schritt 3: Altdaten in die neuen Felder uebernehmen (docs/buchung-inhaber-plan.md, Phase 2)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-buchung-inhaber-3-backfill.sql
--
-- * Setzt Schritt 1 (Schema) voraus.
-- * Wiederholbar: greift nur auf noch nicht uebernommene Zeilen. Zweiter Lauf aendert 0 Zeilen.
--   Auf Prod VOR und NACH dem Code-Deploy ausfuehren (faengt Buchungen ab, die der alte Code
--   dazwischen angelegt oder geaendert hat).
-- * owner_user_id    <- createdByUserID (das war bisher schon die Bedeutung: Inhaber)
--   updated_by_user_id <- changedByUserID (gleiche Bedeutung, nur sauber benannt)
--   created_by_user_id und cancelled_* bleiben bei Altdaten LEER – nicht bekannt, nichts erfinden.
-- * changedDate hat "ON UPDATE CURRENT_TIMESTAMP" -> explizit auf sich selbst setzen, sonst wuerde
--   der Backfill das Aenderungsdatum aller Buchungen auf heute verfaelschen.
-- * Vorher/nachher sql/2026-12-buchung-inhaber-2-pruefung.sql ausfuehren und vergleichen.

-- Altlast '0000-00-00' in Datumsfeldern: siehe Schritt 1, nur fuer diese Verbindung
SET SESSION sql_mode = REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,', ',');

START TRANSACTION;

-- Auch abweichende Werte angleichen: Aendert der alte Code zwischen erstem Lauf und Deploy den
-- Inhaber oder "geaendert von", zieht der zweite Lauf das nach. Der neue Code haelt beide Felder
-- identisch, daher bleibt das wiederholbar (zweiter Lauf = 0 Zeilen).
UPDATE fres_booking
   SET owner_user_id = createdByUserID, changedDate = changedDate
 WHERE createdByUserID IS NOT NULL AND (owner_user_id IS NULL OR owner_user_id <> createdByUserID);
SELECT 'owner_user_id' AS feld, ROW_COUNT() AS uebernommen;

UPDATE fres_booking
   SET updated_by_user_id = changedByUserID, changedDate = changedDate
 WHERE changedByUserID IS NOT NULL AND (updated_by_user_id IS NULL OR updated_by_user_id <> changedByUserID);
SELECT 'updated_by_user_id' AS feld, ROW_COUNT() AS uebernommen;

COMMIT;
