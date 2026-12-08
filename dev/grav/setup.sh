#!/bin/sh
# Pripraví testovací Grav v kontajneri prenota-grav pre plugin Prenota (jednorazovo, dá sa spustiť znova).
# - Starý plugin integrations/grav/prenota (len vloženie z WordPressu) presunie do /config/www/backup/.
# - Nastaví plugin Prenota (režim local, sk_SK, stránka /rezervacia), časové pásmo Europe/Bratislava a e-mail.
# - E-mail ide cez plugin Email s motorom sendmail na skript /config/mailcatch/catch.sh: správy sú súbory .eml
#   v /config/mailcatch/, nič sa neodosiela.
# - Vytvorí stránky /rezervacia ([prenota] a poukážky) a /prenota-remote (režim remote proti WordPressu :8080).
# - Potom skopíruje plugin (dev/grav/sync.sh) a nahrá ukážkové dáta (dev/grav/seed.php).
# - Spustenie z koreňa repozitára: sh dev/grav/setup.sh. Premenná GRAV_CONTAINER vyberie iný kontajner.
set -e
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/../.."
C="${GRAV_CONTAINER:-prenota-grav}"
U=/config/www/user
put() { podman exec -i "$C" sh -c "mkdir -p \"\$(dirname '$1')\" && cat > '$1'"; }

# Starý plugin (bez priečinka classes/) do zálohy, mimo user/plugins.
if podman exec "$C" test -d "$U/plugins/prenota/shortcodes" && ! podman exec "$C" test -d "$U/plugins/prenota/classes"; then
  podman exec "$C" sh -c "mkdir -p /config/www/backup && mv $U/plugins/prenota /config/www/backup/prenota-embed-plugin-\$(date +%Y%m%d%H%M%S)"
  echo "starý plugin → /config/www/backup/"
fi

put "$U/config/plugins/prenota.yaml" <<'EOF'
enabled: true
mode: local
booking_route: /rezervacia
rest_prefix: /api/rzv/v1
locale: sk_SK
base_url: 'http://localhost:8793'
site: 'http://localhost:8080'
frame: false
EOF

put /config/mailcatch/catch.sh <<'EOF'
#!/bin/sh
# Zachytávač e-mailov testovacieho Gravu: správu zo vstupu uloží ako súbor .eml (nič neodosiela).
cat > "/config/mailcatch/$(date +%s%N)-$$.eml"
EOF
podman exec "$C" sh -c 'chmod 755 /config/mailcatch/catch.sh && chown -R abc:users /config/mailcatch'

put "$U/config/plugins/email.yaml" <<'EOF'
enabled: true
from: salon@example.test
from_name: 'Salón Prenota (test)'
to: salon@example.test
mailer:
  engine: sendmail
  sendmail:
    bin: '/config/mailcatch/catch.sh -t'
content_type: text/plain
debug: false
EOF

if ! podman exec "$C" grep -q '^timezone:' "$U/config/system.yaml"; then
  podman exec "$C" sh -c "printf '\ntimezone: Europe/Bratislava\n' >> $U/config/system.yaml"
fi

put "$U/pages/06.rezervacia/default.md" <<'EOF'
---
title: Rezervácia
---
# Rezervácia

[prenota]

## Darčekové poukážky

[prenota mode=vouchers]
EOF

put "$U/pages/07.prenota-remote/default.md" <<'EOF'
---
title: Prenota remote
---
# Formulár z WordPressu (režim remote)

[prenota site="http://localhost:8080"]
EOF

podman exec "$C" chown -R abc:users "$U/config" "$U/pages"
sh dev/grav/sync.sh "$@"
sh dev/grav/seed.sh
