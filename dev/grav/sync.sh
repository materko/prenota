#!/bin/sh
# Skopíruje plugin Prenota pre Grav do testovacieho Gravu v kontajneri (predvolene prenota-grav).
# - Do user/plugins/prenota dá grav/prenota, jadro (core/src → core/), súbory formulára (rezervacie/assets → assets/)
#   a preklady (rezervacie/languages/*.l10n.php → languages/), tak ako ich bude mať zip pluginu.
# - Administrácia: admin-ui → admin-ui/, štýly rezervacie/assets/admin.css → assets/ a preklady skriptov
#   (rezervacie/languages/*.json → languages/).
# - Údaje pluginu v user/data/prenota ostávajú. Prepínač --reset ich zmaže (nová databáza pri ďalšej požiadavke).
# - Spustenie z koreňa repozitára: sh dev/grav/sync.sh [--reset]. Premenná GRAV_CONTAINER vyberie iný kontajner.
set -e
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/../.."
C="${GRAV_CONTAINER:-prenota-grav}"
USER_DIR=/config/www/user
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/prenota/assets/vendor" "$tmp/prenota/languages"
cp -r grav/prenota/. "$tmp/prenota/"
cp -r core/src "$tmp/prenota/core"
cp rezervacie/assets/widget.js rezervacie/assets/widget.css rezervacie/assets/embed.js "$tmp/prenota/assets/"
cp rezervacie/assets/admin.css "$tmp/prenota/assets/"
cp rezervacie/assets/vendor/qrcode.js "$tmp/prenota/assets/vendor/"
cp rezervacie/languages/*.l10n.php rezervacie/languages/*.json "$tmp/prenota/languages/"
cp -r admin-ui "$tmp/prenota/admin-ui"
podman exec "$C" rm -rf "$USER_DIR/plugins/prenota"
tar -C "$tmp" -cf - prenota | podman exec -i "$C" tar -C "$USER_DIR/plugins" -xf -
if [ "$1" = "--reset" ]; then
  podman exec "$C" rm -rf "$USER_DIR/data/prenota"
fi
podman exec "$C" chown -R abc:users "$USER_DIR/plugins/prenota"
podman exec -u abc "$C" sh -c 'cd /app/www/public && bin/grav clearcache --quiet >/dev/null 2>&1 || true'
echo "prenota → $C:$USER_DIR/plugins/prenota"
