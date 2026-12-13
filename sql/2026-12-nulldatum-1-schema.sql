-- Nulldatum bereinigen, Schritt 1: Vorgabewerte '0000-00-00' entfernen (A2)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-nulldatum-1-schema.sql
--
-- * Buchungen (createdDate/itemstart/itemstop) und Pinnwand (validuntil): Die Spalten enthalten
--   keine Nulldaten, nur die VORGABE war '0000-00-00'. Vorgabe entfernen – alle Schreibwege
--   (Doctrine) setzen die Werte ohnehin. Danach sperrt der strikte MySQL-Modus keine ALTERs mehr.
-- * Lizenzen (validuntil): Vorgabe auf NULL. "Unbegrenzt" steht im Feld validunlimited.
-- * Nur Metadaten, keine Datenaenderung. Wiederholbar. Laeuft vor dem Code-Upload; der alte
--   Code funktioniert damit weiter (er setzt alle Werte selbst).
-- * Nach diesem Skript ist der sql_mode-Umweg (NO_ZERO_DATE) in kuenftigen Skripten nicht mehr noetig.

SET SESSION sql_mode = REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,', ',');

ALTER TABLE fres_booking
  ALTER COLUMN createdDate DROP DEFAULT,
  ALTER COLUMN itemstart   DROP DEFAULT,
  ALTER COLUMN itemstop    DROP DEFAULT;

ALTER TABLE fres_note
  ALTER COLUMN validuntil DROP DEFAULT;

ALTER TABLE fres_userlicences
  ALTER COLUMN validuntil SET DEFAULT NULL;

-- Kontrolle: keine Spalte darf mehr eine Vorgabe mit Jahr 0000 haben (muss leer sein)
SELECT LOWER(TABLE_NAME) AS tabelle, COLUMN_NAME AS spalte, COLUMN_DEFAULT AS vorgabe
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_DEFAULT LIKE '0000-%';
