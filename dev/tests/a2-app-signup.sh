#!/bin/sh
# Test A2 – registrácia firiem, stavy firmy a správa platformy v oboch režimoch úložiska (dev/tests/a2-app-signup.php).
# - Predpoklad: pod prenota-app z dev/app/setup.sh; ak kontajner prenota-app-web chýba, skript ho vytvorí.
# - Pre každý režim (sqlite, mysql) spustí webový server s konfiguráciou režimu a potom test v kontajneri.
# - Test zmaže konfiguráciu a údaje režimu v /srv/prenota/<režim> a tabuľky v databáze prenota_app.
# - Po teste ostane bežať server posledného režimu s firmami z testu; stav pre a1 obnoví ďalší beh a1.
# - Spustenie z koreňa repozitára: sh dev/tests/a2-app-signup.sh [sqlite] [mysql]; na konci je súčet „N OK, M FAIL“.
set -e
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/../.."
WEB="${APP_POD:-prenota-app}-web"
if ! podman container exists "$WEB"; then
  sh dev/app/setup.sh
fi
MODES="${*:-sqlite mysql}"
OK=0
FAIL=0
RC=0
for MODE in $MODES; do
  sh dev/app/setup.sh serve "$MODE" >/dev/null
  set +e
  podman exec "$WEB" php -d display_errors=stderr /app/dev/tests/a2-app-signup.php "$MODE" > "/tmp/a2-$MODE.log" 2>&1
  R=$?
  set -e
  grep -v "^$" "/tmp/a2-$MODE.log" || true
  LINE=$(grep -E "^$MODE: [0-9]+ OK, [0-9]+ FAIL$" "/tmp/a2-$MODE.log" || echo "$MODE: 0 OK, 1 FAIL")
  N=$(echo "$LINE" | sed -E 's/^[a-z]+: ([0-9]+) OK, ([0-9]+) FAIL$/\1/')
  M=$(echo "$LINE" | sed -E 's/^[a-z]+: ([0-9]+) OK, ([0-9]+) FAIL$/\2/')
  OK=$((OK + N))
  FAIL=$((FAIL + M))
  [ "$R" -eq 0 ] || RC=1
done
echo "$OK OK, $FAIL FAIL"
exit "$RC"
