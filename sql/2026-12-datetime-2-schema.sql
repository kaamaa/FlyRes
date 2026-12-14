-- TIMESTAMP -> DATETIME, Schritt 2: Spalten umstellen.
-- Manuell: mysql -u <user> -p <database> < sql/2026-12-datetime-2-schema.sql
--
-- Warum: TIMESTAMP rechnet beim Speichern und Lesen ueber die Zeitzone des Datenbankservers um
-- (Prod: Windows, "Mitteleuropaeische Zeit"). Wechselt der Server die Zeitzone, verschieben sich
-- alle Buchungszeiten. DATETIME speichert die Ortszeit so, wie sie geschrieben wird. Details:
-- docs/zeitzonen.md
--
-- * VORHER Backup und Schritt 1 (Pruefsummen notieren), NACHHER Schritt 1 erneut: identisch.
-- * time_zone der Sitzung NICHT aendern. MySQL wandelt mit der aktuellen Zone (SYSTEM) um, die
--   Werte bleiben genau die heute angezeigten Ortszeiten.
-- * Defaults und ON UPDATE bleiben wie bisher. Spaltenreihenfolge bleibt (MODIFY).
-- * Wiederholbar: Ein zweiter Lauf aendert nichts mehr.
-- * Kein Code-Upload noetig. Das Doctrine-Mapping ist bereits 'datetime'.
-- * Laeuft als Tabellen-Kopie (fres_booking ~48.000 Zeilen, wenige Sekunden). Schreibzugriffe
--   warten so lange.

ALTER TABLE fres_booking
  MODIFY `changedDate` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  MODIFY `createdDate` DATETIME NOT NULL,
  MODIFY `itemstart`   DATETIME NOT NULL,
  MODIFY `itemstop`    DATETIME NOT NULL;

ALTER TABLE fres_fi_availability
  MODIFY `itemstart` DATETIME NOT NULL DEFAULT '1970-02-01 00:00:01',
  MODIFY `itemstop`  DATETIME NOT NULL DEFAULT '1970-02-01 00:00:01';

ALTER TABLE fres_note
  MODIFY `changedDate` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  MODIFY `createdDate` DATETIME NULL DEFAULT NULL,
  MODIFY `validuntil`  DATETIME NOT NULL;
