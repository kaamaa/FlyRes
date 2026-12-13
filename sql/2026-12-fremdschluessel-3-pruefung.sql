-- Fremdschluessel (A3), Pruefung – rein LESEND.
-- Manuell ausfuehren: mysql -u <user> -p <database> < sql/2026-12-fremdschluessel-3-pruefung.sql
-- Vor Schritt 2: alle "waisen" muessen 0 sein (sonst schlaegt der Fremdschluessel fehl).
-- Nach Schritt 2: zusaetzlich Anzahl Fremdschluessel = 26.

SELECT verweis, waisen FROM (
  SELECT 'fres_booking.clientid -> fres_client' AS verweis, COUNT(*) AS waisen FROM fres_booking x LEFT JOIN fres_client y ON y.id = x.clientid WHERE x.clientid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_booking.aircraftID -> fres_aircraft' AS verweis, COUNT(*) AS waisen FROM fres_booking x LEFT JOIN fres_aircraft y ON y.id = x.aircraftID WHERE x.aircraftID IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_booking.airfieldID -> fres_airfield' AS verweis, COUNT(*) AS waisen FROM fres_booking x LEFT JOIN fres_airfield y ON y.id = x.airfieldID WHERE x.airfieldID IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_booking.flightPurposeID -> fres_flightpurpose' AS verweis, COUNT(*) AS waisen FROM fres_booking x LEFT JOIN fres_flightpurpose y ON y.id = x.flightPurposeID WHERE x.flightPurposeID IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_booking.owner_user_id -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_booking x LEFT JOIN fres_accounts y ON y.id = x.owner_user_id WHERE x.owner_user_id IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_booking.flightinstructor -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_booking x LEFT JOIN fres_accounts y ON y.id = x.flightinstructor WHERE x.flightinstructor IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_booking.created_by_user_id -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_booking x LEFT JOIN fres_accounts y ON y.id = x.created_by_user_id WHERE x.created_by_user_id IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_booking.updated_by_user_id -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_booking x LEFT JOIN fres_accounts y ON y.id = x.updated_by_user_id WHERE x.updated_by_user_id IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_booking.cancelled_by_user_id -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_booking x LEFT JOIN fres_accounts y ON y.id = x.cancelled_by_user_id WHERE x.cancelled_by_user_id IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_accounts.clientid -> fres_client' AS verweis, COUNT(*) AS waisen FROM fres_accounts x LEFT JOIN fres_client y ON y.id = x.clientid WHERE x.clientid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_aircraft.clientid -> fres_client' AS verweis, COUNT(*) AS waisen FROM fres_aircraft x LEFT JOIN fres_client y ON y.id = x.clientid WHERE x.clientid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_aircraft.aircrafttype -> fres_aircrafttype' AS verweis, COUNT(*) AS waisen FROM fres_aircraft x LEFT JOIN fres_aircrafttype y ON y.id = x.aircrafttype WHERE x.aircrafttype IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_aircrafttype.clientid -> fres_client' AS verweis, COUNT(*) AS waisen FROM fres_aircrafttype x LEFT JOIN fres_client y ON y.id = x.clientid WHERE x.clientid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_aircrafttype2licences.aircrafttypeid -> fres_aircrafttype' AS verweis, COUNT(*) AS waisen FROM fres_aircrafttype2licences x LEFT JOIN fres_aircrafttype y ON y.id = x.aircrafttypeid WHERE x.aircrafttypeid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_aircrafttype2licences.licenceid -> fres_licencetype' AS verweis, COUNT(*) AS waisen FROM fres_aircrafttype2licences x LEFT JOIN fres_licencetype y ON y.id = x.licenceid WHERE x.licenceid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_userlicences.clientid -> fres_client' AS verweis, COUNT(*) AS waisen FROM fres_userlicences x LEFT JOIN fres_client y ON y.id = x.clientid WHERE x.clientid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_userlicences.accountid -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_userlicences x LEFT JOIN fres_accounts y ON y.id = x.accountid WHERE x.accountid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_userlicences.licenceid -> fres_licencetype' AS verweis, COUNT(*) AS waisen FROM fres_userlicences x LEFT JOIN fres_licencetype y ON y.id = x.licenceid WHERE x.licenceid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_user2functions.userid -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_user2functions x LEFT JOIN fres_accounts y ON y.id = x.userid WHERE x.userid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_user2functions.functionid -> fres_function' AS verweis, COUNT(*) AS waisen FROM fres_user2functions x LEFT JOIN fres_function y ON y.id = x.functionid WHERE x.functionid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_fi_availability.clientid -> fres_client' AS verweis, COUNT(*) AS waisen FROM fres_fi_availability x LEFT JOIN fres_client y ON y.id = x.clientid WHERE x.clientid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_fi_availability.flightinstructor -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_fi_availability x LEFT JOIN fres_accounts y ON y.id = x.flightinstructor WHERE x.flightinstructor IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_fi_availability.typ -> fres_fi_availability_states' AS verweis, COUNT(*) AS waisen FROM fres_fi_availability x LEFT JOIN fres_fi_availability_states y ON y.id = x.typ WHERE x.typ IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_note.clientid -> fres_client' AS verweis, COUNT(*) AS waisen FROM fres_note x LEFT JOIN fres_client y ON y.id = x.clientid WHERE x.clientid IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_note.createdByUserID -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_note x LEFT JOIN fres_accounts y ON y.id = x.createdByUserID WHERE x.createdByUserID IS NOT NULL AND y.id IS NULL
  UNION ALL
  SELECT 'fres_api_tokens.user_id -> fres_accounts' AS verweis, COUNT(*) AS waisen FROM fres_api_tokens x LEFT JOIN fres_accounts y ON y.id = x.user_id WHERE x.user_id IS NOT NULL AND y.id IS NULL
) w ORDER BY waisen DESC, verweis;

SELECT COUNT(*) AS fremdschluessel FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE();
