#!/bin/sh
# Spustí príkaz v PHP kontajneri nad priečinkom core/ (jadro bez WordPressu).
# - Prvé spustenie: sh dev/core.sh composer install
# - Kontrola a testy: sh dev/core.sh composer check
# - Premenná CLI vyberie podman alebo docker. Premenná REPO_MOUNT je cesta k repozitáru, ako ju vidí kontajner.
set -e
cd "$(dirname "$0")/.."
CLI="${CLI:-podman}"
if [ -z "$REPO_MOUNT" ]; then
  REPO_MOUNT="$(pwd)"
  case "$REPO_MOUNT" in /[a-z]/*) REPO_MOUNT="/mnt$REPO_MOUNT" ;; esac
fi
MSYS_NO_PATHCONV=1 exec "$CLI" run --rm -v "$REPO_MOUNT:/app" -w /app/core composer:2 "$@"
