-- Loeschmodell, Pruefung (siehe docs/loeschmodell-plan.md, Phase 3)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-loeschmodell-2-pruefung.sql
--
-- Rein LESEND – aendert nichts. Vor und nach dem Backfill ausfuehren und vergleichen:
--   vorher:  "offen" = Anzahl, die der Backfill uebernehmen wird; "uebernommen" = 0
--   nachher: "offen" = 0; "uebernommen" = vorheriges "offen"; Konflikte = 0
-- Setzt Schritt 1 (sql/2026-12-loeschmodell-1-schema.sql) voraus.

-- ---------------------------------------------------------------------------
-- 1. Uebersicht je Tabelle
-- ---------------------------------------------------------------------------
SELECT 'fres_accounts' AS tabelle,
       SUM(status = 'geloescht' AND is_deleted = 0)  AS offen,
       SUM(is_deleted = 1)                           AS uebernommen,
       SUM(is_deleted = 1 AND status <> 'geloescht') AS konflikt_flag_ohne_status,
       COUNT(*)                                      AS gesamt
FROM fres_accounts
UNION ALL
SELECT 'fres_aircraft', SUM(status = 'geloescht' AND is_deleted = 0), SUM(is_deleted = 1),
       SUM(is_deleted = 1 AND status <> 'geloescht'), COUNT(*) FROM fres_aircraft
UNION ALL
SELECT 'fres_aircrafttype', SUM(status = 'geloescht' AND is_deleted = 0), SUM(is_deleted = 1),
       SUM(is_deleted = 1 AND status <> 'geloescht'), COUNT(*) FROM fres_aircrafttype
UNION ALL
SELECT 'fres_userlicences', SUM(status = 'geloescht' AND is_deleted = 0), SUM(is_deleted = 1),
       SUM(is_deleted = 1 AND status <> 'geloescht'), COUNT(*) FROM fres_userlicences
UNION ALL
SELECT 'fres_licencetype', SUM(status = 'geloescht' AND is_deleted = 0), SUM(is_deleted = 1),
       SUM(is_deleted = 1 AND status <> 'geloescht'), COUNT(*) FROM fres_licencetype
UNION ALL
SELECT 'fres_note', SUM(status = 'geloescht' AND is_deleted = 0), SUM(is_deleted = 1),
       SUM(is_deleted = 1 AND status <> 'geloescht'), COUNT(*) FROM fres_note;

-- ---------------------------------------------------------------------------
-- 2. Benutzer: Loeschdatum aus dem Login-Muster geloescht_TT.MM.JJJJ_HH:MM_<Name>
-- ---------------------------------------------------------------------------
SELECT SUM(status = 'geloescht')                                                         AS geloescht_gesamt,
       SUM(status = 'geloescht' AND username REGEXP '^geloescht_[0-9]{2}[.][0-9]{2}[.][0-9]{4}_[0-9]{2}:[0-9]{2}_') AS mit_datum_im_login,
       SUM(status = 'geloescht' AND username NOT REGEXP '^geloescht_[0-9]{2}[.][0-9]{2}[.][0-9]{4}_[0-9]{2}:[0-9]{2}_') AS ohne_datum,
       SUM(is_deleted = 1 AND deleted_at IS NOT NULL)                                    AS deleted_at_gesetzt,
       SUM(username LIKE 'geloescht\_%' AND status <> 'geloescht')                       AS konflikt_umbenannt_aber_aktiv
FROM fres_accounts;

-- ---------------------------------------------------------------------------
-- 3. Unveraendert muss bleiben: Buchungsstatus (wird vom Loeschmodell NICHT angefasst)
-- ---------------------------------------------------------------------------
SELECT status, COUNT(*) AS anzahl FROM fres_booking GROUP BY status ORDER BY status;
