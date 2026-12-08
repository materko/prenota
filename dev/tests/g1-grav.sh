#!/bin/sh
# Test G1 – plugin Prenota v testovacom Grave (dev/tests/g1-grav.php).
# - Predpoklad: kontajner prenota-grav pripravený cez sh dev/grav/setup.sh.
# - Skopíruje plugin (dev/grav/sync.sh), test a skripty ukážkových dát do kontajnera a test spustí ako abc.
# - Test zmaže údaje pluginu v user/data/prenota a založí ich znova s ukážkovými dátami.
# - Spustenie z koreňa repozitára: sh dev/tests/g1-grav.sh. Premenná GRAV_CONTAINER vyberie iný kontajner.
set -e
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/../.."
C="${GRAV_CONTAINER:-prenota-grav}"
sh dev/grav/sync.sh
podman exec "$C" mkdir -p /tmp/prenota-dev
podman exec -i "$C" sh -c 'cat > /tmp/prenota-dev/seed.php' < dev/grav/seed.php
podman exec -i "$C" sh -c 'cat > /tmp/prenota-dev/standalone-seed.php' < dev/standalone/seed.php
podman exec -i "$C" sh -c 'cat > /tmp/prenota-dev/g1-grav.php' < dev/tests/g1-grav.php
podman exec "$C" chown -R abc:users /tmp/prenota-dev
podman exec -u abc "$C" php /tmp/prenota-dev/g1-grav.php
