-- Aufraeumen 12/2026, Pruefung – rein LESEND, setzt Schritt 1 voraus.
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-aufraeumen-2-pruefung.sql
-- Vorher: "offen" = Anzahl, die der Backfill uebernimmt. Nachher: offen = 0, Konflikte = 0.

SELECT 'fres_fi_availability'                          AS tabelle,
       SUM(status = 'geloescht' AND is_deleted = 0)    AS offen,
       SUM(is_deleted = 1)                             AS uebernommen,
       SUM(is_deleted = 1 AND status <> 'geloescht')   AS konflikt_flag_ohne_status,
       COUNT(*)                                        AS gesamt
FROM fres_fi_availability;

-- Tabellen mit abweichendem Zeichensatz (muss leer sein)
SELECT LOWER(TABLE_NAME) AS tabelle, TABLE_COLLATION AS zeichensatz
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_COLLATION <> 'utf8mb4_unicode_ci';
