#!/bin/sh
# WP-CLI v testovacom prostredí:  sh dev/wp.sh plugin list   |   sh dev/wp.sh eval-file /dev-scripts/tests/f5-cennik.php
cd "$(dirname "$0")/.." || exit 1
exec docker compose run --rm -T cli wp "$@"
