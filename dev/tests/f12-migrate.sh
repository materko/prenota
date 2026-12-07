#!/bin/sh
# - F7: aktualizácia zo starej verzie pluginu na zip a výpis tabuliek (porovnanie dbDelta a Migrator).
# - Použitie: sh dev/tests/f12-migrate.sh <zip> <výstup> <štart>..., štart = fresh alebo cesta k zipu staršej verzie.
# - Zipy a výstup musia byť pod C:\tmp\f7 (v kontajneri /f7).
# - Každý štart dostane čistú DB wp_f7mig a čistý WordPress; výstup <výstup>/<meno štartu>.sql a .log.
set -e
NEW="$1"; OUT="$2"; shift 2
M=/mnt/c/Users/skusk/Documents/work/servers/_workplace/wp-rsbooking
POD=$(podman inspect prenota-wp --format '{{.Pod}}')
export WORDPRESS_DB_PASSWORD="$(podman exec prenota-wp printenv WORDPRESS_DB_PASSWORD)"
mkdir -p "/c/tmp/f7/$OUT"
for S in "$@"; do
  NAME=$(basename "$S" .zip)
  podman exec prenota-db sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "DROP DATABASE IF EXISTS wp_f7mig; CREATE DATABASE wp_f7mig; GRANT ALL ON wp_f7mig.* TO '"'"'wp'"'"'@'"'"'%'"'"';"'
  MSYS_NO_PATHCONV=1 podman run -i --rm --pod "$POD" --volumes-from prenota-wp -v /mnt/c/tmp/f7:/f7:ro -v "$M/dev:/dev-scripts:ro" --user 33:33 \
    -e WORDPRESS_DB_HOST=127.0.0.1 -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_NAME=wp_f7mig -e WORDPRESS_DB_PASSWORD \
    -e WORDPRESS_DEBUG=1 -e S="$S" -e NEW="$NEW" wordpress:cli-php8.3 sh -s > "/c/tmp/f7/$OUT/$NAME.sql" 2> "/c/tmp/f7/$OUT/$NAME.log" <<'EOS'
set -e
mkdir -p /tmp/site && cp -r /var/www/html/. /tmp/site 2>/dev/null || true
rm -rf /tmp/site/wp-content/plugins/rezervacie /tmp/site/wp-content/debug.log /tmp/site/wp-content/mu-plugins
cd /tmp/site
wp core install --url=http://f7mig.local --title=F7 --admin_user=admin --admin_password=admin --admin_email=a@example.test --skip-email --quiet >&2
if [ "$S" != fresh ]; then
  wp plugin install "/f7/$S" --activate >&2
  wp eval-file /dev-scripts/tests/f12-dump.php seed >&2
fi
wp plugin install "/f7/$NEW" --force --activate >&2
wp eval 'echo "init\n";' >&2
wp eval 'Rezervacie\Install::create_tables(); echo "create_tables\n";' >&2
wp eval-file /dev-scripts/tests/f12-dump.php dump
if [ -s wp-content/debug.log ]; then echo "--- debug.log:" >&2; cat wp-content/debug.log >&2; else echo "debug.log: čistý" >&2; fi
EOS
  echo "== $NAME: $(grep -c 'CREATE TABLE' "/c/tmp/f7/$OUT/$NAME.sql") tabuliek, $(tail -1 "/c/tmp/f7/$OUT/$NAME.log")"
done
podman exec prenota-db sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "DROP DATABASE IF EXISTS wp_f7mig;"'
