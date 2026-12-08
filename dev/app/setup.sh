#!/bin/sh
# Lokálne prostredie samostatnej app (app/) v Podmane: pod prenota-app s webom, MariaDB a zachytávačom SMTP.
# - Pod prenota-app zverejní len 127.0.0.1:8095; firmy sú na http://<slug>.prenota.localhost:8095.
# - Kontajner prenota-app-web (obraz prenota-core-php, PHP s pdo_sqlite a pdo_mysql) má repozitár len na čítanie v /app.
# - Konfigurácia a údaje app sú vo zväzku prenota-app-srv (/srv/prenota), mimo repozitára aj webového koreňa.
# - Heslá MariaDB a SMTP vzniknú náhodne v /srv/prenota/secrets (práva 600) a nikde sa nevypisujú.
# - Kontajner prenota-app-db (mariadb:11.4) je na jedno použitie; databáza prenota_app, používateľ prenota.
# - Zachytávač dev/app/smtp-sink.py počúva na 127.0.0.1:2525 a ukladá správy do /srv/prenota/mail.
# - Spustenie z koreňa repozitára: sh dev/app/setup.sh vytvorí prostredie znova (staré údaje zmaže).
# - Príkaz sh dev/app/setup.sh serve sqlite|mysql (znova) spustí webový server s konfiguráciou daného režimu.
# - Príkaz sh dev/app/setup.sh down odstráni pod aj zväzok.
set -e
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/../.."
CLI="${CLI:-podman}"
POD="${APP_POD:-prenota-app}"
PORT="${APP_PORT:-8095}"
WEB="$POD-web"
DB="$POD-db"
VOL="$POD-srv"
REPO_MOUNT="${REPO_MOUNT:-$(pwd)}"
case "$REPO_MOUNT" in /[a-z]/*) REPO_MOUNT="/mnt$REPO_MOUNT" ;; esac

serve() {
  mode="$1"
  case "$mode" in sqlite|mysql) ;; *) echo "usage: setup.sh serve sqlite|mysql" >&2; exit 2 ;; esac
  "$CLI" exec "$WEB" sh -c 'if [ -f /srv/prenota/web.pid ]; then kill "$(cat /srv/prenota/web.pid)" 2>/dev/null || true; fi; rm -f /srv/prenota/web.pid'
  "$CLI" exec -d -e PRENOTA_APP_CONFIG="/srv/prenota/$mode/app.php" "$WEB" sh -c \
    'echo $$ > /srv/prenota/web.pid; exec php -d display_errors=0 -d log_errors=1 -d error_log=/srv/prenota/web.log -S 0.0.0.0:'"$PORT"' -t /app/app/public /app/app/public/index.php >> /srv/prenota/web-access.log 2>&1'
  echo "web: $mode mode on http://<slug>.prenota.localhost:$PORT (config /srv/prenota/$mode/app.php)"
}

case "${1:-}" in
  serve) serve "${2:-}"; exit 0 ;;
  down)
    "$CLI" pod rm -f "$POD" >/dev/null 2>&1 || true
    "$CLI" volume rm -f "$VOL" >/dev/null 2>&1 || true
    echo "removed $POD"
    exit 0 ;;
  '') ;;
  *) echo "usage: setup.sh [serve sqlite|mysql | down]" >&2; exit 2 ;;
esac

"$CLI" pod rm -f "$POD" >/dev/null 2>&1 || true
"$CLI" volume rm -f "$VOL" >/dev/null 2>&1 || true
"$CLI" volume create "$VOL" >/dev/null
"$CLI" pod create --name "$POD" -p "127.0.0.1:$PORT:$PORT" >/dev/null
"$CLI" run -d --name "$WEB" --pod "$POD" -v "$REPO_MOUNT:/app:ro" -v "$VOL:/srv/prenota" -w /app \
  prenota-core-php sleep infinity >/dev/null
"$CLI" exec "$WEB" sh -c 'umask 077 && mkdir -p /srv/prenota/secrets /srv/prenota/mail \
  && python3 -c "import secrets; print(secrets.token_hex(24), end=\"\")" > /srv/prenota/secrets/db.secret \
  && python3 -c "import secrets; print(secrets.token_hex(24), end=\"\")" > /srv/prenota/secrets/smtp.secret'
"$CLI" run -d --name "$DB" --pod "$POD" -v "$VOL:/srv/prenota:ro" \
  -e MARIADB_DATABASE=prenota_app -e MARIADB_USER=prenota \
  -e MARIADB_PASSWORD_FILE=/srv/prenota/secrets/db.secret -e MARIADB_ROOT_PASSWORD_FILE=/srv/prenota/secrets/db.secret \
  mariadb:11.4 >/dev/null
"$CLI" exec -d "$WEB" python3 /app/dev/app/smtp-sink.py /srv/prenota/mail 2525 >/dev/null
echo "pod $POD: web $WEB, MariaDB $DB, SMTP sink 127.0.0.1:2525, data volume $VOL"
echo "next: sh dev/tests/a1-app.sh (both storage modes), or set up by hand:"
echo "  podman exec -it -e PRENOTA_APP_CONFIG=/srv/prenota/sqlite/app.php $WEB php app/bin/prenota setup --data-dir=/srv/prenota/sqlite/data"
echo "  sh dev/app/setup.sh serve sqlite"
