#!/bin/sh
# Kontrola samostatnej app (app/): php -l pod PHP 8.0, PSR-12 (phpcs), PHPStan úroveň 8 a PHPUnit.
# - Nástroje sú z core/vendor (raz: sh dev/core.sh composer install), beží v obraze prenota-core-php.
# - Testy registra nad MySQL: premenné PRENOTA_TEST_MYSQL_* a CORE_NET ako pri sh dev/core.sh.
# - Bez premenných a s bežiacim podom prenota-app použijú testy MySQL jeho MariaDB (predpona tabuliek x_).
# - Spustenie z koreňa repozitára: sh dev/app/check.sh
set -e
cd "$(dirname "$0")/../.."
CLI="${CLI:-podman}"
REPO_MOUNT="${REPO_MOUNT:-$(pwd)}"
case "$REPO_MOUNT" in /[a-z]/*) REPO_MOUNT="/mnt$REPO_MOUNT" ;; esac
export MSYS_NO_PATHCONV=1
echo "== php -l (PHP 8.0)"
"$CLI" run --rm -v "$REPO_MOUNT:/app" -w /app php:8.0-cli sh -c \
  'find app -name "*.php" -print0 | xargs -0 -n1 php -l | grep -v "^No syntax errors" || true; php -l app/bin/prenota | grep -v "^No syntax errors" || true'
echo "== phpcs PSR12"
# shellcheck disable=SC2086
"$CLI" run --rm -v "$REPO_MOUNT:/app" -w /app/core prenota-core-php vendor/bin/phpcs --standard=PSR12 -sp --extensions=php \
  ../app/src ../app/public ../app/tests ../app/bin/prenota
echo "== phpstan"
"$CLI" run --rm -v "$REPO_MOUNT:/app" -w /app/core prenota-core-php vendor/bin/phpstan analyse --no-progress --memory-limit=1G \
  -c ../app/phpstan.neon
APP_WEB="${APP_POD:-prenota-app}-web"
if [ -z "$PRENOTA_TEST_MYSQL_DSN" ] && "$CLI" container exists "${APP_POD:-prenota-app}-db" 2>/dev/null \
  && "$CLI" container exists "$APP_WEB" 2>/dev/null; then
  # MariaDB podu prenota-app (dev/app/setup.sh): tabuľky testov majú predponu x_, heslo sa nevypíše.
  export PRENOTA_TEST_MYSQL_DSN='mysql:host=127.0.0.1;dbname=prenota_app;charset=utf8mb4'
  export PRENOTA_TEST_MYSQL_USER=prenota
  PRENOTA_TEST_MYSQL_PASSWORD="$("$CLI" exec "$APP_WEB" cat /srv/prenota/secrets/db.secret)"
  export PRENOTA_TEST_MYSQL_PASSWORD
  export PRENOTA_TEST_MYSQL_PREFIX="${PRENOTA_TEST_MYSQL_PREFIX:-x_}"
  CORE_NET="--pod ${APP_POD:-prenota-app}"
  echo "(MySQL tests: MariaDB of the pod ${APP_POD:-prenota-app})"
fi
echo "== phpunit"
# shellcheck disable=SC2086
"$CLI" run --rm $CORE_NET -v "$REPO_MOUNT:/app" -w /app/app \
  -e PRENOTA_TEST_MYSQL_DSN -e PRENOTA_TEST_MYSQL_USER -e PRENOTA_TEST_MYSQL_PASSWORD -e PRENOTA_TEST_MYSQL_PREFIX \
  prenota-core-php ../core/vendor/bin/phpunit -c phpunit.xml.dist
