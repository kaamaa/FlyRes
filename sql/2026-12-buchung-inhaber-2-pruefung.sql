-- Buchung-Inhaber, Pruefung (siehe docs/buchung-inhaber-plan.md, Phase 2)
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-buchung-inhaber-2-pruefung.sql
--
-- Rein LESEND – aendert nichts. Setzt Schritt 1 (Schema) voraus.
-- Vor und nach dem Backfill ausfuehren und vergleichen:
--   vorher:  "owner_offen" = Anzahl, die der Backfill uebernimmt; "owner_gesetzt" = 0
--   nachher: alle "*_offen" = 0; alle "konflikt_*" = 0

SELECT COUNT(*)                                                                  AS buchungen,
       SUM(owner_user_id IS NULL)                                                AS owner_offen,
       SUM(owner_user_id IS NOT NULL)                                            AS owner_gesetzt,
       SUM(owner_user_id IS NOT NULL AND owner_user_id <> createdByUserID)       AS konflikt_owner_ungleich_alt,
       SUM(updated_by_user_id IS NULL AND changedByUserID IS NOT NULL)           AS updated_by_offen,
       SUM(updated_by_user_id IS NOT NULL AND updated_by_user_id <> changedByUserID) AS konflikt_updated_ungleich_alt,
       SUM(created_by_user_id IS NOT NULL)                                       AS created_by_gesetzt,
       SUM(cancelled_at IS NOT NULL)                                             AS cancelled_gesetzt
FROM fres_booking;

-- Inhaber ohne existierendes Konto (sollte 0 sein)
SELECT COUNT(*) AS owner_ohne_konto
FROM fres_booking b LEFT JOIN fres_accounts a ON a.id = b.owner_user_id
WHERE b.owner_user_id IS NOT NULL AND a.id IS NULL;

-- Unveraendert muss bleiben: Buchungsstatus
SELECT status, COUNT(*) AS anzahl FROM fres_booking GROUP BY status ORDER BY status;
