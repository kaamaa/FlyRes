-- TIMESTAMP -> DATETIME, Schritt 1: Pruefung (nur lesend). VOR und NACH Schritt 2 ausfuehren.
-- Manuell: mysql -u <user> -p <database> < sql/2026-12-datetime-1-pruefung.sql
--
-- Die Pruefsummen bilden die Zeiten als Text ab, so wie die Anwendung sie liest. Vorher und nachher
-- muessen sie exakt gleich sein. Dann hat sich keine einzige angezeigte Uhrzeit verschoben.
-- Hintergrund: docs/zeitzonen.md

SELECT @@session.time_zone AS session_tz, @@system_time_zone AS system_tz, NOW() AS jetzt;

SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_DEFAULT, EXTRA
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND ((TABLE_NAME = 'fres_booking'         AND COLUMN_NAME IN ('changedDate','createdDate','itemstart','itemstop'))
     OR (TABLE_NAME = 'fres_fi_availability' AND COLUMN_NAME IN ('itemstart','itemstop'))
     OR (TABLE_NAME = 'fres_note'            AND COLUMN_NAME IN ('changedDate','createdDate','validuntil')))
 ORDER BY TABLE_NAME, COLUMN_NAME;

SELECT 'fres_booking' AS tabelle, COUNT(*) AS zeilen,
       SUM(CRC32(CONCAT_WS('|', id, CAST(itemstart AS CHAR), CAST(itemstop AS CHAR),
                                CAST(createdDate AS CHAR), CAST(changedDate AS CHAR)))) AS pruefsumme,
       MIN(itemstart) AS min_start, MAX(itemstart) AS max_start
  FROM fres_booking
UNION ALL
SELECT 'fres_fi_availability', COUNT(*),
       SUM(CRC32(CONCAT_WS('|', id, CAST(itemstart AS CHAR), CAST(itemstop AS CHAR)))),
       MIN(itemstart), MAX(itemstart)
  FROM fres_fi_availability
UNION ALL
SELECT 'fres_note', COUNT(*),
       SUM(CRC32(CONCAT_WS('|', id, IFNULL(CAST(createdDate AS CHAR), 'NULL'), CAST(changedDate AS CHAR),
                                CAST(validuntil AS CHAR)))),
       MIN(validuntil), MAX(validuntil)
  FROM fres_note;
