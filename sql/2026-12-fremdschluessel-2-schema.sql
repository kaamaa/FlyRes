-- Fremdschluessel (A3), Schritt 2: Datentypen angleichen + Fremdschluessel anlegen
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-fremdschluessel-2-schema.sql
--
-- * Setzt Schritt 1 (Daten vorbereiten) voraus – sonst schlagen Fremdschluessel an Waisen fehl.
-- * Datentypen: alle IDs einheitlich INT (vorher teils INT UNSIGNED). Werte sind klein und positiv,
--   es geht nichts verloren. Ein Fremdschluessel verlangt exakt gleiche Typen auf beiden Seiten.
-- * Alle Fremdschluessel RESTRICT: ein Datensatz, auf den noch verwiesen wird, kann nicht
--   physisch geloescht werden (FlyRes loescht logisch ueber is_deleted – passt dazu).
-- * Nicht verschluesselt: createdByUserID/changedByUserID an Buchungen (Uebergangsfelder, fallen weg).
-- * Wiederholbar: vorhandene Fremdschluessel werden uebersprungen.
-- * Laeuft vor dem Code-Upload; der alte Code funktioniert damit weiter.

-- --- Datentypen angleichen (Eltern vor Kindern; ID-Spalten behalten AUTO_INCREMENT) ---
SET FOREIGN_KEY_CHECKS = 0;
ALTER TABLE fres_aircrafttype           MODIFY id INT NOT NULL AUTO_INCREMENT;
ALTER TABLE fres_licencetype            MODIFY id INT NOT NULL AUTO_INCREMENT;
ALTER TABLE fres_userlicences           MODIFY id INT NOT NULL AUTO_INCREMENT;
ALTER TABLE fres_aircrafttype2licences  MODIFY aircrafttypeid INT NOT NULL, MODIFY licenceid INT NOT NULL;
ALTER TABLE fres_user2functions         MODIFY userid INT NOT NULL, MODIFY functionid INT NOT NULL;
ALTER TABLE fres_booking                ALTER COLUMN airfieldID SET DEFAULT NULL;
SET FOREIGN_KEY_CHECKS = 1;

-- --- Fremdschluessel ---
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_booking_clientid') = 0,
  'ALTER TABLE fres_booking ADD CONSTRAINT fk_booking_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)', 'SELECT ''fk_booking_clientid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_booking_aircraftid') = 0,
  'ALTER TABLE fres_booking ADD CONSTRAINT fk_booking_aircraftid FOREIGN KEY (aircraftID) REFERENCES fres_aircraft (id)', 'SELECT ''fk_booking_aircraftid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_booking_airfieldid') = 0,
  'ALTER TABLE fres_booking ADD CONSTRAINT fk_booking_airfieldid FOREIGN KEY (airfieldID) REFERENCES fres_airfield (id)', 'SELECT ''fk_booking_airfieldid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_booking_flightpurposeid') = 0,
  'ALTER TABLE fres_booking ADD CONSTRAINT fk_booking_flightpurposeid FOREIGN KEY (flightPurposeID) REFERENCES fres_flightpurpose (id)', 'SELECT ''fk_booking_flightpurposeid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_booking_owner_user_id') = 0,
  'ALTER TABLE fres_booking ADD CONSTRAINT fk_booking_owner_user_id FOREIGN KEY (owner_user_id) REFERENCES fres_accounts (id)', 'SELECT ''fk_booking_owner_user_id: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_booking_flightinstructor') = 0,
  'ALTER TABLE fres_booking ADD CONSTRAINT fk_booking_flightinstructor FOREIGN KEY (flightinstructor) REFERENCES fres_accounts (id)', 'SELECT ''fk_booking_flightinstructor: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_booking_created_by_user_id') = 0,
  'ALTER TABLE fres_booking ADD CONSTRAINT fk_booking_created_by_user_id FOREIGN KEY (created_by_user_id) REFERENCES fres_accounts (id)', 'SELECT ''fk_booking_created_by_user_id: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_booking_updated_by_user_id') = 0,
  'ALTER TABLE fres_booking ADD CONSTRAINT fk_booking_updated_by_user_id FOREIGN KEY (updated_by_user_id) REFERENCES fres_accounts (id)', 'SELECT ''fk_booking_updated_by_user_id: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_booking_cancelled_by_user_id') = 0,
  'ALTER TABLE fres_booking ADD CONSTRAINT fk_booking_cancelled_by_user_id FOREIGN KEY (cancelled_by_user_id) REFERENCES fres_accounts (id)', 'SELECT ''fk_booking_cancelled_by_user_id: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_accounts_clientid') = 0,
  'ALTER TABLE fres_accounts ADD CONSTRAINT fk_accounts_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)', 'SELECT ''fk_accounts_clientid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_aircraft_clientid') = 0,
  'ALTER TABLE fres_aircraft ADD CONSTRAINT fk_aircraft_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)', 'SELECT ''fk_aircraft_clientid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_aircraft_aircrafttype') = 0,
  'ALTER TABLE fres_aircraft ADD CONSTRAINT fk_aircraft_aircrafttype FOREIGN KEY (aircrafttype) REFERENCES fres_aircrafttype (id)', 'SELECT ''fk_aircraft_aircrafttype: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_aircrafttype_clientid') = 0,
  'ALTER TABLE fres_aircrafttype ADD CONSTRAINT fk_aircrafttype_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)', 'SELECT ''fk_aircrafttype_clientid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_aircrafttype2licences_aircrafttypeid') = 0,
  'ALTER TABLE fres_aircrafttype2licences ADD CONSTRAINT fk_aircrafttype2licences_aircrafttypeid FOREIGN KEY (aircrafttypeid) REFERENCES fres_aircrafttype (id)', 'SELECT ''fk_aircrafttype2licences_aircrafttypeid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_aircrafttype2licences_licenceid') = 0,
  'ALTER TABLE fres_aircrafttype2licences ADD CONSTRAINT fk_aircrafttype2licences_licenceid FOREIGN KEY (licenceid) REFERENCES fres_licencetype (id)', 'SELECT ''fk_aircrafttype2licences_licenceid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_userlicences_clientid') = 0,
  'ALTER TABLE fres_userlicences ADD CONSTRAINT fk_userlicences_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)', 'SELECT ''fk_userlicences_clientid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_userlicences_accountid') = 0,
  'ALTER TABLE fres_userlicences ADD CONSTRAINT fk_userlicences_accountid FOREIGN KEY (accountid) REFERENCES fres_accounts (id)', 'SELECT ''fk_userlicences_accountid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_userlicences_licenceid') = 0,
  'ALTER TABLE fres_userlicences ADD CONSTRAINT fk_userlicences_licenceid FOREIGN KEY (licenceid) REFERENCES fres_licencetype (id)', 'SELECT ''fk_userlicences_licenceid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_user2functions_userid') = 0,
  'ALTER TABLE fres_user2functions ADD CONSTRAINT fk_user2functions_userid FOREIGN KEY (userid) REFERENCES fres_accounts (id)', 'SELECT ''fk_user2functions_userid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_user2functions_functionid') = 0,
  'ALTER TABLE fres_user2functions ADD CONSTRAINT fk_user2functions_functionid FOREIGN KEY (functionid) REFERENCES fres_function (id)', 'SELECT ''fk_user2functions_functionid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_fi_availability_clientid') = 0,
  'ALTER TABLE fres_fi_availability ADD CONSTRAINT fk_fi_availability_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)', 'SELECT ''fk_fi_availability_clientid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_fi_availability_flightinstructor') = 0,
  'ALTER TABLE fres_fi_availability ADD CONSTRAINT fk_fi_availability_flightinstructor FOREIGN KEY (flightinstructor) REFERENCES fres_accounts (id)', 'SELECT ''fk_fi_availability_flightinstructor: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_fi_availability_typ') = 0,
  'ALTER TABLE fres_fi_availability ADD CONSTRAINT fk_fi_availability_typ FOREIGN KEY (typ) REFERENCES fres_fi_availability_states (id)', 'SELECT ''fk_fi_availability_typ: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_note_clientid') = 0,
  'ALTER TABLE fres_note ADD CONSTRAINT fk_note_clientid FOREIGN KEY (clientid) REFERENCES fres_client (id)', 'SELECT ''fk_note_clientid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_note_createdbyuserid') = 0,
  'ALTER TABLE fres_note ADD CONSTRAINT fk_note_createdbyuserid FOREIGN KEY (createdByUserID) REFERENCES fres_accounts (id)', 'SELECT ''fk_note_createdbyuserid: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_api_tokens_user_id') = 0,
  'ALTER TABLE fres_api_tokens ADD CONSTRAINT fk_api_tokens_user_id FOREIGN KEY (user_id) REFERENCES fres_accounts (id)', 'SELECT ''fk_api_tokens_user_id: bereits vorhanden'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- Kontrolle: muss 26 zeigen
SELECT COUNT(*) AS fremdschluessel FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE();
