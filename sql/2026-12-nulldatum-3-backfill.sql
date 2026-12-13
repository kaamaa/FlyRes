-- Nulldatum bereinigen, Schritt 3: Platzhalter-Daten bei Lizenzen auf NULL setzen (A2)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-nulldatum-3-backfill.sql
--
-- * Lizenzen mit validuntil '0000-00-00' oder '0000-01-01' (alter Platzhalter fuer "unbegrenzt";
--   validunlimited ist dabei gesetzt) bekommen validuntil = NULL.
-- * Wiederholbar (zweiter Lauf = 0 Zeilen). Auf Prod VOR und NACH dem Code-Upload ausfuehren –
--   der alte Code schreibt bis zum Upload noch den Platzhalter.

SET SESSION sql_mode = REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,', ',');

START TRANSACTION;

UPDATE fres_userlicences SET validuntil = NULL WHERE YEAR(validuntil) = 0;
SELECT 'fres_userlicences.validuntil' AS feld, ROW_COUNT() AS auf_null_gesetzt;

COMMIT;
