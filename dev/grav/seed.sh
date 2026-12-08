#!/bin/sh
# Nahrá ukážkové dáta do databázy Prenota v testovacom Grave (dev/grav/seed.php nad dev/standalone/seed.php).
# - Spustenie z koreňa repozitára: sh dev/grav/seed.sh. Plugin musí byť skopírovaný (dev/grav/sync.sh).
set -e
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/../.."
C="${GRAV_CONTAINER:-prenota-grav}"
podman exec "$C" mkdir -p /tmp/prenota-dev
podman exec -i "$C" sh -c 'cat > /tmp/prenota-dev/seed.php' < dev/grav/seed.php
podman exec -i "$C" sh -c 'cat > /tmp/prenota-dev/standalone-seed.php' < dev/standalone/seed.php
podman exec -u abc "$C" php /tmp/prenota-dev/seed.php /config/www/user/plugins/prenota /config/www/user/data/prenota \
  /tmp/prenota-dev/standalone-seed.php
