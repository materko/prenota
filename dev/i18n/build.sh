#!/bin/sh
# Zostaví preklady pluginu.
# - rezervacie.pot z kódu (wp i18n make-pot), .po zo slovníkov (build_po.py), potom .mo, .l10n.php a .json pre skripty.
# - Spustenie z koreňa repozitára: sh dev/i18n/build.sh [jazyky], predvolene sk_SK cs_CZ.
# - WP-CLI beží v kontajneri wordpress:cli. Premenná CLI vyberie podman alebo docker.
# - Premenná REPO_MOUNT je cesta k repozitáru, ako ju vidí kontajner (podman na Windows: /mnt/c/...).
set -e
cd "$(dirname "$0")/../.."
CLI="${CLI:-podman}"
LOCALES="${*:-sk_SK cs_CZ}"
if [ -z "$REPO_MOUNT" ]; then
  REPO_MOUNT="$(pwd)"
  case "$REPO_MOUNT" in /[a-z]/*) REPO_MOUNT="/mnt$REPO_MOUNT" ;; esac
fi
# admin-ui sa pripojí do pluginu ako pri behu, aby JSON prekladov mal cestu admin-ui/calendar.js.
wp() { MSYS_NO_PATHCONV=1 "$CLI" run --rm -v "$REPO_MOUNT:/repo" -v "$REPO_MOUNT/admin-ui:/repo/rezervacie/admin-ui:ro" -w /repo/rezervacie wordpress:cli-php8.3 wp "$@"; }

# Texty jadra (core/src, funkcie Prenota\Core\__ a ďalšie) sa zlúčia do jedného POT.
wp i18n make-pot ../core/src languages/_core.pot --domain=rezervacie --package-name=Prenota --skip-js --skip-audit
# Texty samostatnej app (app/src, funkcie Prenota\App\__ a _x) sa zlúčia tiež.
wp i18n make-pot ../app/src languages/_app.pot --domain=rezervacie --package-name=Prenota --skip-js --skip-audit
wp i18n make-pot . languages/rezervacie.pot --domain=rezervacie --exclude=assets/vendor,core --package-name=Prenota \
  --merge=languages/_core.pot,languages/_app.pot
rm -f rezervacie/languages/_core.pot rezervacie/languages/_app.pot
python -X utf8 dev/i18n/build_po.py $LOCALES
for l in $LOCALES; do
  wp i18n make-mo "languages/rezervacie-$l.po" languages
  wp i18n make-php "languages/rezervacie-$l.po" languages
  # make-json môže z .po odstrániť texty skriptov, preto beží na kópii.
  mkdir -p rezervacie/languages/_json && cp "rezervacie/languages/rezervacie-$l.po" rezervacie/languages/_json/
  wp i18n make-json "languages/_json/rezervacie-$l.po" languages
  rm -rf rezervacie/languages/_json
done
ls -1 rezervacie/languages
