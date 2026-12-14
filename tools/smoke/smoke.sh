#!/bin/bash
# Nach-Deploy-Check fuer FlyRes – rein LESEND und OHNE Anmeldung, auch gegen Produktion geeignet.
# Prueft Erreichbarkeit, Schutz der geschuetzten Bereiche, CSRF-Schutz, PWA und Assets.
# Aufruf: tools/smoke/smoke.sh [URL]   (Standard: https://flyres.flugschule-worms.de)
# Exit-Code = Anzahl Fehler (0 = alles gruen).
# Die gruendliche Pruefung VOR einem Deploy macht tools/vergleich/vergleich.sh.

B="${1:-https://flyres.flugschule-worms.de}"
B="${B%/}"
FAIL=0
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

ok()   { printf "  OK    %-44s %s\n" "$1" "$2"; }
bad()  { printf "  FEHLER %-43s %s\n" "$1" "$2"; FAIL=$((FAIL+1)); }

# check NAME METHODE PFAD ERWARTETER_CODE [TEXT_DER_VORKOMMEN_MUSS]
check() {
  local name=$1 method=$2 path=$3 want=$4 needle=$5
  local code
  code=$(curl -s -o "$TMP/body" -w '%{http_code}' -X "$method" --max-time 20 "$B$path")
  if [ "$code" != "$want" ]; then
    bad "$name" "$method $path → $code (erwartet $want)"
  elif [ -n "$needle" ] && ! grep -q "$needle" "$TMP/body"; then
    bad "$name" "$method $path → $code, aber \"$needle\" fehlt"
  else
    ok "$name" "$method $path → $code"
  fi
}

echo "FlyRes Nach-Deploy-Check: $B"
echo "== Erreichbarkeit"
check "Login-Seite"                GET  /login        200 "FlyRes"
check "Unbekannte Seite"           GET  /web/gibtsnicht 404
check "Passwort vergessen"         GET  /web/passwort-vergessen 200 "Link anfordern"
check "Reset ohne Link"            GET  /web/passwort-neu 410

echo "== Schutz ohne Anmeldung"
check "Web leitet zum Login"       GET  /web          302
check "Diagnose geschuetzt"        GET  /web/system   302
check "API verlangt Anmeldung"     GET  /api/me       401
check "Buchen ohne Anmeldung"      POST /api/bookings 401

echo "== CSRF (Formular ohne Herkunft)"
check "Flugzeug speichern"         POST /web/flugzeug/speichern 403
check "Passwort-Link anfordern"   POST /web/passwort-vergessen 403

echo "== Entfernte Funktionen (Loeschen -> inaktiv)"
check "Flugzeug loeschen"          POST /web/flugzeug/loeschen    404
check "Flugzeugtyp loeschen"       POST /web/flugzeugtyp/loeschen 404
check "Lizenztyp loeschen"         POST /web/lizenztyp/loeschen   404

echo "== Assets"
curl -s --max-time 20 "$B/login" > "$TMP/login"
CSS=$(grep -oE 'href="[^"]*modern\.css[^"]*"' "$TMP/login" | head -1 | sed 's/href="//; s/"$//')
if [ -z "$CSS" ]; then
  bad "CSS-Verweis" "kein modern.css in /login"
elif [[ "$CSS" =~ v=[0-9]{14}$ ]]; then
  bad "CSS-Version" "$CSS – Uhrzeit statt Dateidatum (alter Stand?)"
else
  check "CSS" GET "$CSS" 200
fi
check "PWA-Startseite"             GET  /mobile/      200
JS=$(curl -s --max-time 20 "$B/mobile/" | grep -oE 'assets/index-[A-Za-z0-9_-]+\.js' | head -1)
if [ -n "$JS" ]; then check "PWA-Skript ($JS)" GET "/mobile/$JS" 200; else bad "PWA-Skript" "kein index-*.js in /mobile/"; fi

echo "== Antwortzeit (Median aus 5, /api/me)"
T=$(for i in 1 2 3 4 5; do curl -s -o /dev/null -w '%{time_total}\n' --max-time 20 "$B/api/me"; done | sort -n | sed -n 3p)
printf "  INFO  %-44s %s ms\n" "Antwortzeit" "$(awk -v t="$T" 'BEGIN{printf "%d", t*1000}')"

echo
if [ "$FAIL" -eq 0 ]; then echo "Ergebnis: alles in Ordnung"; else echo "Ergebnis: $FAIL Fehler"; fi
exit "$FAIL"
