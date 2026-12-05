#!/bin/sh
# Spustí príkaz v PHP kontajneri nad priečinkom core/ (jadro bez WordPressu).
# - Prvé spustenie: sh dev/core.sh composer install
# - Kontrola a testy: sh dev/core.sh composer check
# - Premenná CLI vyberie podman alebo docker. Premenná REPO_MOUNT je cesta k repozitáru, ako ju vidí kontajner.
# - Obraz prenota-core-php (composer:2 + pdo_mysql) sa zostaví z dev/core-php pri prvom spustení.
# - Testy nad MySQL: nastaviť PRENOTA_TEST_MYSQL_DSN, PRENOTA_TEST_MYSQL_USER, PRENOTA_TEST_MYSQL_PASSWORD
#   a v CORE_NET sieť kontajnera k databáze (napr. "--pod prenota-test"). Bez DSN sa testy MySQL preskočia.
set -e
cd "$(dirname "$0")/.."
CLI="${CLI:-podman}"
if [ -z "$REPO_MOUNT" ]; then
  REPO_MOUNT="$(pwd)"
  case "$REPO_MOUNT" in /[a-z]/*) REPO_MOUNT="/mnt$REPO_MOUNT" ;; esac
fi
"$CLI" image exists prenota-core-php 2>/dev/null || "$CLI" build -q -t prenota-core-php dev/core-php >/dev/null
# shellcheck disable=SC2086
MSYS_NO_PATHCONV=1 exec "$CLI" run --rm $CORE_NET -v "$REPO_MOUNT:/app" -w /app/core \
  -e PRENOTA_TEST_MYSQL_DSN -e PRENOTA_TEST_MYSQL_USER -e PRENOTA_TEST_MYSQL_PASSWORD -e PRENOTA_TEST_MYSQL_PREFIX \
  prenota-core-php "$@"
