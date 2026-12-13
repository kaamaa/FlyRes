-- Nulldatum bereinigen, Pruefung – rein LESEND.
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-nulldatum-2-pruefung.sql
-- Nachher muessen alle "nulldatum_*"-Werte 0 und die Vorgabe-Liste leer sein.

-- Vergleiche mit Nulldaten brauchen den gelockerten Modus (nur diese Verbindung)
SET SESSION sql_mode = REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,', ',');

SELECT SUM(YEAR(validuntil) = 0)                          AS nulldatum_lizenzen,
       SUM(validuntil IS NULL)                            AS lizenzen_ohne_datum,
       SUM(validuntil IS NULL AND validunlimited = 1)     AS davon_unbegrenzt,
       SUM(validuntil IS NULL AND validunlimited = 0)     AS davon_begrenzt_ohne_datum,
       COUNT(*)                                           AS lizenzen_gesamt
FROM fres_userlicences;

SELECT SUM(YEAR(createdDate) = 0) + SUM(YEAR(itemstart) = 0) + SUM(YEAR(itemstop) = 0) AS nulldatum_buchungen
FROM fres_booking;

SELECT SUM(YEAR(validuntil) = 0) AS nulldatum_pinnwand FROM fres_note;

-- Spalten mit Vorgabe '0000-...' (muss nach Schritt 1 leer sein)
SELECT LOWER(TABLE_NAME) AS tabelle, COLUMN_NAME AS spalte, COLUMN_DEFAULT AS vorgabe
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_DEFAULT LIKE '0000-%';
