#!/usr/bin/env bash
# =============================================================================
# FlyRes – Vergleich alt/neu (Regressionstest vor einer Produktiv-Umstellung)
#
# Startet zwei lokale Instanzen auf identischen Daten und vergleicht:
#   1. alle Seiten/APIs in vier Rollen (Pilot, Fluglehrer, Admin, Global-Admin)
#   2. schreibende Ablaeufe ueber die API (Buchen, Inhaberwechsel, Storno, App-Token)
#      inkl. Antwortcodes, gespeicherter Datensaetze und Mail-Empfaenger (Profiler)
#
#   alt = Code eines Git-Stands (z. B. der Stand auf dem Server)
#   neu = aktueller Arbeitsstand dieses Verzeichnisses (inkl. nicht committeter Aenderungen)
#
# Sicherheit: nur lokale MySQL (127.0.0.1), eigene Datenbanken flyres_vgl_alt/_neu,
# eigene Ports, Mailversand immer aus (MAILER_DSN=null://null). Die Arbeits-DB "flyres"
# und ein laufender Server auf Port 8000 werden nicht angefasst.
#
# Aufruf (siehe tools/vergleich/README.md):
#   tools/vergleich/vergleich.sh --alt <git-ref> --backup <dump.sql> \
#       [--sql-alle <skript.sql> ...] [--sql-neu <skript.sql> ...] [--behalten]
#
# Exit-Code: 0 = keine unerwarteten Unterschiede gefunden (Bericht trotzdem lesen),
#            1 = Unterschiede/Fehler (siehe Bericht), 2 = Aufruf-/Umgebungsfehler
# =============================================================================
set -u

PROJ="$(cd "$(dirname "$0")/../.." && pwd)"
MYSQL="${MYSQL_BIN:-/Applications/ServBay/bin/mysql}"
DB_HOST="127.0.0.1"
DB_USER="${VGL_DB_USER:-root}"
export MYSQL_PWD="${VGL_DB_PASS:-ServBay.dev}"
DB_ALT="flyres_vgl_alt"; DB_NEU="flyres_vgl_neu"
PORT_NEU=8101; PORT_ALT=8102
CLIENT="${VGL_CLIENT:-ASW}"
CLIENT_ID="${VGL_CLIENT_ID:-1}"
AIRCRAFT="${VGL_AIRCRAFT:-23}"          # Flugzeug fuer die Schreibtests
OWNER="${VGL_OWNER:-1}"                 # echter Pilot mit gueltigen Lizenzen (Admin bucht fuer ihn)
PASS="Test1234!"
HASH='$2y$12$Nl13HZO76EHu6aP5Knx2Yehm.BcjiVQTKsrjU2FnRHdivAoZ9klva'   # = Test1234!
ROLES="zz_vgl_pilot zz_vgl_fi zz_vgl_admin zz_vgl_global"

ALT_REF=""; BACKUP=""; SQL_ALLE=(); SQL_NEU=(); KEEP=0
while [ $# -gt 0 ]; do
  case "$1" in
    --alt) ALT_REF="$2"; shift 2;;
    --backup) BACKUP="$2"; shift 2;;
    --sql-alle) SQL_ALLE+=("$2"); shift 2;;
    --sql-neu) SQL_NEU+=("$2"); shift 2;;
    --behalten) KEEP=1; shift;;
    -h|--help) sed -n 2,24p "$0"; exit 0;;
    *) echo "Unbekannter Parameter: $1" >&2; exit 2;;
  esac
done
[ -n "$ALT_REF" ] && [ -n "$BACKUP" ] || { echo "Bitte --alt <git-ref> und --backup <dump.sql> angeben (--help)." >&2; exit 2; }
[ -f "$BACKUP" ] || { echo "Backup nicht gefunden: $BACKUP" >&2; exit 2; }
git -C "$PROJ" rev-parse --verify -q "$ALT_REF^{commit}" >/dev/null || { echo "Git-Stand unbekannt: $ALT_REF" >&2; exit 2; }
for f in ${SQL_ALLE[@]+"${SQL_ALLE[@]}"} ${SQL_NEU[@]+"${SQL_NEU[@]}"}; do [ -f "$f" ] || { echo "SQL-Skript fehlt: $f" >&2; exit 2; }; done
"$MYSQL" -h"$DB_HOST" -u"$DB_USER" -e "SELECT 1" >/dev/null 2>&1 || { echo "Lokale MySQL nicht erreichbar ($DB_HOST)." >&2; exit 2; }
for p in $PORT_NEU $PORT_ALT; do
  if nc -z 127.0.0.1 $p 2>/dev/null; then echo "Port $p ist belegt – laeuft noch ein alter Vergleich?" >&2; exit 2; fi
done

STAMP="$(date +%Y-%m-%d_%H-%M-%S)"
OUT="$PROJ/tools/vergleich/ergebnis/$STAMP"; mkdir -p "$OUT"
WT="$OUT/alt-code"
REPORT="$OUT/bericht.txt"
log(){ echo "$*" | tee -a "$REPORT"; }
m(){ "$MYSQL" -h"$DB_HOST" -u"$DB_USER" -N "$1" -e "$2"; }
PIDS=()

aufraeumen(){
  for pid in ${PIDS[@]+"${PIDS[@]}"}; do kill "$pid" 2>/dev/null; done
  if [ "$KEEP" -eq 0 ]; then
    "$MYSQL" -h"$DB_HOST" -u"$DB_USER" -e "DROP DATABASE IF EXISTS $DB_ALT; DROP DATABASE IF EXISTS $DB_NEU;" 2>/dev/null
    git -C "$PROJ" worktree remove --force "$WT" 2>/dev/null; git -C "$PROJ" worktree prune
  fi
}
trap aufraeumen EXIT

log "FlyRes Vergleich alt/neu – $STAMP"
log "alt: $ALT_REF ($(git -C "$PROJ" log -1 --format='%h %s' "$ALT_REF"))"
log "neu: Arbeitsstand $(git -C "$PROJ" log -1 --format='%h') $( [ -n "$(git -C "$PROJ" status --porcelain -- src templates config)" ] && echo '(+ nicht committete Aenderungen)')"
log "Daten: $(basename "$BACKUP")  SQL beide: ${SQL_ALLE[*]:-–}  SQL nur neu: ${SQL_NEU[*]:-–}"
log ""

# --- 1. Code "alt" als Arbeitskopie (eigener Autoloader, sonst laedt sie den neuen Code) ---
log "[1/5] Arbeitskopie fuer alt anlegen …"
git -C "$PROJ" worktree add --detach "$WT" "$ALT_REF" >/dev/null 2>&1 || { log "FEHLER: worktree"; exit 2; }
cp -R "$PROJ/vendor" "$WT/vendor" && cp "$PROJ/.env" "$WT/.env" && cp "$PROJ/.env.local" "$WT/.env.local" 2>/dev/null
if cmp -s "$PROJ/composer.lock" "$WT/composer.lock"; then
  (cd "$WT" && composer dump-autoload -q) || { log "FEHLER: composer dump-autoload"; exit 2; }
else
  # Paket-Update im Vergleich: alt bekommt die Paketversionen aus SEINEM composer.lock,
  # sonst liefen beide Seiten mit den neuen Paketen und das Update bliebe ungeprueft.
  log "  composer.lock unterscheidet sich -> alt installiert seine eigenen Paketversionen"
  (cd "$WT" && composer install -q --no-scripts --no-interaction 2>/dev/null) || { log "FEHLER: composer install (alt)"; exit 2; }
fi
log "  Symfony alt: $(cd "$WT" && php bin/console --version 2>/dev/null | head -1)  neu: $(cd "$PROJ" && php bin/console --version 2>/dev/null | head -1)"

# --- 2. Datenbanken ---
log "[2/5] Datenbanken aus Backup aufbauen …"
for db in $DB_ALT $DB_NEU; do
  "$MYSQL" -h"$DB_HOST" -u"$DB_USER" -e "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" || exit 2
  "$MYSQL" -h"$DB_HOST" -u"$DB_USER" "$db" < "$BACKUP" || { log "FEHLER: Backup-Import $db"; exit 2; }
  for f in ${SQL_ALLE[@]+"${SQL_ALLE[@]}"}; do "$MYSQL" -h"$DB_HOST" -u"$DB_USER" "$db" < "$f" >/dev/null || { log "FEHLER: $f auf $db"; exit 2; }; done
done
for f in ${SQL_NEU[@]+"${SQL_NEU[@]}"}; do "$MYSQL" -h"$DB_HOST" -u"$DB_USER" "$DB_NEU" < "$f" >/dev/null || { log "FEHLER: $f auf $DB_NEU"; exit 2; }; done
for db in $DB_ALT $DB_NEU; do
  m "$db" "SET SESSION sql_mode='';
    DELETE FROM fres_user2functions WHERE userid BETWEEN 99990 AND 99993; DELETE FROM fres_accounts WHERE id BETWEEN 99990 AND 99993;
    INSERT INTO fres_accounts (id,clientid,firstname,lastname,username,password,email,status,getbookingmails,getlicencemails) VALUES
      (99990,$CLIENT_ID,'Vergleich','Pilot','zz_vgl_pilot','$HASH','','0',0,0),(99991,$CLIENT_ID,'Vergleich','FI','zz_vgl_fi','$HASH','','0',0,0),
      (99992,$CLIENT_ID,'Vergleich','Admin','zz_vgl_admin','$HASH','','0',0,0),(99993,$CLIENT_ID,'Vergleich','Global','zz_vgl_global','$HASH','','0',0,0);
    INSERT INTO fres_user2functions VALUES (99990,4),(99991,1),(99991,4),(99992,3),(99992,4),(99993,7),(99993,6),(99993,3),(99993,4);
    INSERT INTO fres_userlicences (clientid,accountid,licenceid,validuntil,comment,status,validunlimited)
      SELECT clientid,99990,licenceid,validuntil,'Vergleichstest',status,validunlimited FROM fres_userlicences WHERE accountid=$OWNER AND status<>'geloescht';" \
    || { log "FEHLER: Testkonten in $db"; exit 2; }
done

# --- 3. Server starten (DATABASE_URL/MAILER_DSN als echte Umgebungsvariablen schlagen .env.local) ---
log "[3/5] Server starten (neu :$PORT_NEU, alt :$PORT_ALT) …"
starte(){ # dir port db
  # exec: die gemerkte PID ist der PHP-Server selbst (sonst beendet kill nur die Subshell).
  # variables_order=EGPCS: der eingebaute PHP-Server reicht Umgebungsvariablen sonst NICHT an
  # $_ENV weiter – dann gewaenne .env.local und die Instanz liefe auf der Arbeits-DB "flyres"!
  (cd "$1" && php bin/console cache:clear --env=dev >/dev/null 2>&1
   DATABASE_URL="mysql://$DB_USER:${MYSQL_PWD}@$DB_HOST:3306/$3?serverVersion=8.4&charset=utf8mb4" MAILER_DSN="null://null" \
     exec php -d variables_order=EGPCS -S 127.0.0.1:$2 -t public >"$OUT/server-$2.log" 2>&1) &
  PIDS+=($!)
}
starte "$PROJ" $PORT_NEU $DB_NEU
starte "$WT" $PORT_ALT $DB_ALT
for p in $PORT_NEU $PORT_ALT; do for i in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$p/login" && break; sleep 1; done; done
for p in $PORT_NEU $PORT_ALT; do
  [ "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:$p/login)" = 200 ] || { log "FEHLER: Server auf Port $p antwortet nicht (siehe $OUT/server-$p.log)"; exit 2; }
done

login(){ # port user cookiejar
  local B="http://127.0.0.1:$1"; rm -f "$3"
  curl -s -c "$3" -b "$3" -o /dev/null "$B/login"
  curl -s -c "$3" -b "$3" -o /dev/null -H "Origin: $B" -d "client=$CLIENT&_username=$2&_password=$PASS" "$B/login"
}
# Sicherheitspruefung: nutzt jede Instanz wirklich ihre Vergleichs-DB? Sonst sofort abbrechen,
# bevor irgendetwas geschrieben wird.
for pair in "$PORT_NEU:$DB_NEU" "$PORT_ALT:$DB_ALT"; do
  p="${pair%%:*}"; db="${pair##*:}"
  login "$p" zz_vgl_global "$OUT/c_check"
  ist="$(curl -s -b "$OUT/c_check" "http://127.0.0.1:$p/web/system?tab=db" | grep -oE '<td>Datenbank</td><td[^>]*>[^<]*' | sed -E 's/.*>//')"
  if [ "$ist" != "$db" ]; then
    log "ABBRUCH: Instanz auf Port $p nutzt Datenbank '${ist:-unbekannt/Login fehlgeschlagen}' statt '$db'."
    exit 2
  fi
done
log "  Sicherheitspruefung: neu nutzt $DB_NEU, alt nutzt $DB_ALT"

norm(){ sed -E 's/<!-- START of Symfony Web Debug Toolbar.*//; s/sfwdt[0-9a-f]+//g; s/_wdt\/[0-9a-f]+//g; s/[?&]v=[0-9]+//g; s/nonce="[^"]+"//g; s/<td>[0-9.,]+ ?(%|MB|B)<\/td>//g; s/[0-9]+ \/ 10000//g; s/Server-Zeit<\/td><td>[^<]*//g'; }

# --- 4. Lesend: alle Seiten/APIs je Rolle ---
log "[4/5] Seiten und APIs in vier Rollen vergleichen …"
ROUTES="$OUT/routen.txt"
(cd "$PROJ" && DATABASE_URL="mysql://$DB_USER:${MYSQL_PWD}@$DB_HOST:3306/$DB_NEU" php bin/console debug:router --format=json 2>/dev/null) | php -r '
  foreach (json_decode(stream_get_contents(STDIN), true) as $r) {
    $p = $r["path"]; $m = $r["method"] ?? "ANY";
    if ((str_starts_with($p, "/web") || str_starts_with($p, "/api")) && !str_contains($p, "{")
        && in_array($m, ["GET","ANY","GET|HEAD"], true)
        && !preg_match("/backup|phpinfo|speichern|logout/", $p)) echo $p, "\n";
  }' | sort > "$ROUTES"
D1="$(date -v+5d +%Y-%m-%d 2>/dev/null || date -d '+5 days' +%Y-%m-%d)"
for id in $(m $DB_NEU "(SELECT id FROM fres_booking WHERE clientid=$CLIENT_ID AND status='0' AND itemstart>NOW() ORDER BY itemstart LIMIT 3) UNION (SELECT id FROM fres_booking WHERE clientid=$CLIENT_ID AND status='storniert' ORDER BY id DESC LIMIT 2) UNION (SELECT id FROM fres_booking WHERE clientid=$CLIENT_ID AND status='user_geloescht' ORDER BY id DESC LIMIT 1)"); do
  echo "/web/buchung/$id"; echo "/api/bookings/$id"
done >> "$ROUTES"
FI1="$(m $DB_NEU "SELECT flightinstructor FROM fres_fi_availability WHERE itemstart>NOW() GROUP BY flightinstructor ORDER BY COUNT(*) DESC LIMIT 1")"
cat >> "$ROUTES" <<EOF
/api/availability?date=$D1&aircraft=$AIRCRAFT
/api/availability?date=$D1&fi=$FI1
/api/fleet?month=${D1:0:7}
/api/fleet/day?date=$D1
/api/bookings?scope=own
/web/buchungen?umfang=alle&zeitraum=thismonth
/web/buchungen?umfang=historie
/web/nutzer?anzeige=geloescht
/web/lizenzen?scope=alle
/web/lizenzen?scope=abgelaufen
EOF
UNTERSCHIEDE=0
NUR_STATUS="/web/system"   # zeigt Umgebungsdaten (Logdateien, OPcache) – nur Statuscode vergleichen
for role in $ROLES; do
  login $PORT_NEU $role "$OUT/c_neu"; login $PORT_ALT $role "$OUT/c_alt"
  while read -r p; do
    a="$(curl -s -b "$OUT/c_alt" -w '\n__HTTP %{http_code}' "http://127.0.0.1:$PORT_ALT$p")"
    n="$(curl -s -b "$OUT/c_neu" -w '\n__HTTP %{http_code}' "http://127.0.0.1:$PORT_NEU$p")"
    ca="${a##*__HTTP }"; cn="${n##*__HTTP }"
    if [ "$ca" != "$cn" ]; then
      log "  UNTERSCHIED  $role  $p  HTTP alt=$ca neu=$cn"; UNTERSCHIEDE=$((UNTERSCHIEDE+1))
    elif [ "${ca:0:1}" = "2" ] && [ "$p" != "$NUR_STATUS" ]; then
      if [ "$(printf '%s' "$a" | norm)" != "$(printf '%s' "$n" | norm)" ]; then
        f="$OUT/diff_$(echo "$role$p" | tr '/?&=' '____').txt"
        diff <(printf '%s' "$a" | norm) <(printf '%s' "$n" | norm) > "$f"
        log "  UNTERSCHIED  $role  $p  ($(grep -c '^[<>]' "$f") Zeilen, siehe $(basename "$f"))"; UNTERSCHIEDE=$((UNTERSCHIEDE+1))
      fi
    fi
  done < "$ROUTES"
done
log "  → $(wc -l < "$ROUTES" | tr -d ' ') Routen × 4 Rollen, $UNTERSCHIEDE mit Unterschied ($NUR_STATUS nur Statuscode)"
log ""

# --- 5. Schreibend: identische API-Ablaeufe auf beiden Seiten ---
log "[5/5] Schreibende Ablaeufe vergleichen (Mailversand aus, Empfaenger aus dem Profiler) …"
# Tag suchen, an dem das Flugzeug ganz frei ist – innerhalb der Vorausbuchungsfrist (Pilot bucht selbst)
ADV="$(m $DB_NEU "SELECT advancebooking FROM fres_aircraft WHERE id=$AIRCRAFT")"; [ "${ADV:-0}" -gt 0 ] 2>/dev/null || ADV=14
D2=""
for i in $(seq 2 $((ADV - 1))); do
  d="$(date -v+${i}d +%Y-%m-%d 2>/dev/null || date -d "+$i days" +%Y-%m-%d)"
  belegt="$(m $DB_NEU "SELECT COUNT(*) FROM fres_booking WHERE aircraftID=$AIRCRAFT AND status='0' AND itemstart<'$d 23:59:59' AND itemstop>'$d 00:00:00'")"
  [ "$belegt" = "0" ] && { D2="$d"; break; }
done
[ -n "$D2" ] || { log "  FEHLER: kein freier Tag fuer Flugzeug $AIRCRAFT in den naechsten $ADV Tagen (VGL_AIRCRAFT anpassen)"; exit 1; }
log "  Testtag: $D2 (Flugzeug $AIRCRAFT ganztags frei)"
schreib(){ # seite port
  local S="$1" B="http://127.0.0.1:$2" O="$OUT/schreib_$1"; mkdir -p "$O"
  login $2 zz_vgl_pilot "$O/c_p"; login $2 zz_vgl_global "$O/c_g"
  step(){ # name cookie method path json
    curl -s -b "$O/$2" -D "$O/$1.hdr" -o "$O/$1.body" -X "$3" -H "Origin: $B" -H 'Content-Type: application/json' -H 'Accept: application/json' ${5:+-d "$5"} "$B$4"
    local tok; tok="$(grep -i '^x-debug-token:' "$O/$1.hdr" | tr -d '\r' | awk '{print $2}')"
    local rc; rc="$(curl -s "$B/_profiler/$tok?panel=mailer" | grep -oE '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[a-z]{2,}' | grep -vE '^[0-9a-f]{32}@' | sort -u | tr '\n' ' ')"
    echo "$1 HTTP=$(head -1 "$O/$1.hdr" | awk '{print $2}') empfaenger=[$rc]" >> "$O/_log"
  }
  jid(){ php -r '$j=json_decode(file_get_contents($argv[1]),true); echo $j["id"] ?? "";' "$O/$1.body"; }
  step s1_pilot_bucht c_p POST /api/bookings "{\"aircraftId\":$AIRCRAFT,\"start\":\"$D2 14:00\",\"end\":\"$D2 16:00\",\"flightpurposeId\":1,\"airfieldId\":104,\"description\":\"Vergleich S1\",\"createdForUserId\":99990,\"emailInternUserIds\":[],\"emailInfoExtern\":\"\"}"
  local id1; id1="$(jid s1_pilot_bucht)"
  step s2_admin_fuer_owner c_g POST /api/bookings "{\"aircraftId\":$AIRCRAFT,\"start\":\"$D2 10:00\",\"end\":\"$D2 12:00\",\"flightpurposeId\":1,\"airfieldId\":104,\"description\":\"Vergleich S2\",\"createdForUserId\":$OWNER,\"emailInternUserIds\":[],\"emailInfoExtern\":\"\"}"
  local id2; id2="$(jid s2_admin_fuer_owner)"
  step s3_inhaberwechsel c_g PATCH "/api/bookings/$id2" "{\"aircraftId\":$AIRCRAFT,\"start\":\"$D2 10:00\",\"end\":\"$D2 12:30\",\"flightpurposeId\":1,\"airfieldId\":104,\"description\":\"Vergleich S2 geaendert\",\"createdForUserId\":99990,\"emailInternUserIds\":[],\"emailInfoExtern\":\"\"}"
  step s4_pilot_storniert c_p DELETE "/api/bookings/$id1" ""
  step s5_admin_storniert c_g DELETE "/api/bookings/$id2" ""
  step s6_nochmal_storniert c_g DELETE "/api/bookings/$id2" ""
  local tok; tok="$(curl -s -X POST -H 'Content-Type: application/json' -d "{\"client\":\"$CLIENT\",\"username\":\"zz_vgl_pilot\",\"password\":\"$PASS\",\"deviceName\":\"Vergleich\"}" "$B/api/tokens" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["token"] ?? "";')"
  curl -s -D "$O/s7.hdr" -o "$O/s7.body" -X POST -H "Authorization: Bearer $tok" -H 'Content-Type: application/json' -d "{\"aircraftId\":$AIRCRAFT,\"start\":\"$D2 17:00\",\"end\":\"$D2 18:00\",\"flightpurposeId\":1,\"airfieldId\":104,\"description\":\"Vergleich S7\"}" "$B/api/bookings"
  local id3; id3="$(php -r '$j=json_decode(file_get_contents($argv[1]),true); echo $j["id"] ?? "";' "$O/s7.body")"
  echo "s7_token_bucht HTTP=$(head -1 "$O/s7.hdr" | awk '{print $2}')" >> "$O/_log"
  echo "s8_token_storniert HTTP=$(curl -s -o /dev/null -w '%{http_code}' -X DELETE -H "Authorization: Bearer $tok" "$B/api/bookings/$id3")" >> "$O/_log"
  # Lizenzpruefung muss ablehnen: Fluglehrer-Testkonto hat keine Lizenzen
  login $2 zz_vgl_fi "$O/c_f"
  step s9_ohne_lizenz_abgelehnt c_f POST /api/bookings "{\"aircraftId\":$AIRCRAFT,\"start\":\"$D2 19:00\",\"end\":\"$D2 19:30\",\"flightpurposeId\":1,\"airfieldId\":104,\"description\":\"Vergleich S9\",\"createdForUserId\":99991,\"emailInternUserIds\":[],\"emailInfoExtern\":\"\"}"
  head -c 300 "$O/s9_ohne_lizenz_abgelehnt.body" >> "$O/_log"; echo >> "$O/_log"
  echo "$id1 $id2 $id3" > "$O/ids"
}
schreib alt $PORT_ALT; schreib neu $PORT_NEU
if diff "$OUT/schreib_alt/_log" "$OUT/schreib_neu/_log" > "$OUT/diff_schreiben.txt"; then
  log "  Antwortcodes und Mail-Empfaenger: identisch ($(wc -l < "$OUT/schreib_neu/_log" | tr -d ' ') Schritte)"
else
  log "  UNTERSCHIED Antwortcodes/Mail-Empfaenger (siehe diff_schreiben.txt):"; sed 's/^/    /' "$OUT/diff_schreiben.txt" | tee -a "$REPORT" >/dev/null; UNTERSCHIEDE=$((UNTERSCHIEDE+1))
fi
IDS="$(tr -s ' ' '\n' < "$OUT/schreib_neu/ids" | grep -E '^[0-9]+$' | paste -sd, -)"
if [ "$(cat "$OUT/schreib_neu/ids")" = "$(cat "$OUT/schreib_alt/ids")" ] && [ -n "$IDS" ]; then
  Q="SELECT id, createdByUserID, changedByUserID, aircraftID, itemstart, itemstop, status, flightPurposeID, description FROM fres_booking WHERE id IN ($IDS) ORDER BY id"
  if diff <(m $DB_ALT "$Q") <(m $DB_NEU "$Q") > "$OUT/diff_datensaetze.txt"; then
    log "  Gespeicherte Buchungen (gemeinsame Spalten): identisch"
  else
    log "  UNTERSCHIED gespeicherte Buchungen (siehe diff_datensaetze.txt)"; UNTERSCHIEDE=$((UNTERSCHIEDE+1))
  fi
else
  log "  UNTERSCHIED: vergebene Buchungs-IDs alt=[$(cat "$OUT/schreib_alt/ids")] neu=[$(cat "$OUT/schreib_neu/ids")]"; UNTERSCHIEDE=$((UNTERSCHIEDE+1))
fi

log ""
log "Ergebnis: $UNTERSCHIEDE Unterschied(e). Beabsichtigte Aenderungen sind hier ebenfalls aufgefuehrt –"
log "bitte jeden Punkt pruefen. Bericht und Diffs: $OUT"
[ "$KEEP" -eq 1 ] && log "(--behalten: DBs $DB_ALT/$DB_NEU und Arbeitskopie bleiben bestehen, Server werden beendet)"
[ "$UNTERSCHIEDE" -eq 0 ]
