#!/bin/sh
# Overí balík dist/prenota-grav-<verzia>.zip čistou inštaláciou do dočasného Gravu (kontajner prenota-grav-zip).
# - Kontajner je z rovnakého obrazu ako prenota-grav, bez siete (--network none), a na konci sa zmaže.
# - Obraz má pluginy shortcode-core, email a login; skript ich len overí.
# - Zip rozbalí do user/plugins, nastaví e-mail na zachytávač (súbory .eml) a pásmo Europe/Bratislava.
# - Založí účet správcu s náhodným heslom, ako po prvom nastavení Gravu.
# - Overí prvú požiadavku (schéma, kľúč), rezerváciu cez REST, e-mail, stránku .ics a presmerovanie administrácie.
# - Spustenie z koreňa repozitára: sh dev/test-grav-zip.sh 0.6.0. Premenná KEEP=1 nechá kontajner na kontrolu.
set -e
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
V="${1:?verzia, napr. 0.6.0}"
ZIP="dist/prenota-grav-$V.zip"
test -f "$ZIP"
C=prenota-grav-zip
IMG=$(podman inspect prenota-grav --format '{{.ImageName}}')
U=/config/www/user
podman rm -f "$C" >/dev/null 2>&1 || true
podman run -d --name "$C" --network none -e PUID=1000 -e PGID=1000 -e TZ=Europe/Bratislava "$IMG" >/dev/null
[ -n "$KEEP" ] || trap 'podman rm -f "$C" >/dev/null 2>&1 || true' EXIT
i=0
until podman exec "$C" sh -c 'curl -fs -o /dev/null http://localhost/' 2>/dev/null; do
  i=$((i + 1))
  [ "$i" -gt 90 ] && { echo "Grav v $C neštartoval"; exit 1; }
  sleep 2
done

podman exec -i "$C" sh -c 'cat > /tmp/prenota.zip' < "$ZIP"
podman exec -i "$C" sh -s <<EOS
set -e
mkdir -p $U/config/plugins
for p in shortcode-core email login; do test -f $U/plugins/\$p/blueprints.yaml || { echo "chýba plugin \$p"; exit 1; }; done
test ! -e $U/plugins/prenota
unzip -q /tmp/prenota.zip -d $U/plugins
mkdir -p /config/mailcatch
printf '#!/bin/sh\ncat > "/config/mailcatch/\$(date +%%s%%N)-\$\$.eml"\n' > /config/mailcatch/catch.sh
chmod 755 /config/mailcatch/catch.sh
cat > $U/config/plugins/email.yaml <<'EOF'
enabled: true
from: salon@example.test
to: salon@example.test
mailer:
  engine: sendmail
  sendmail:
    bin: '/config/mailcatch/catch.sh -t'
EOF
# Účet správcu (bez neho admin2 presmeruje celý web na založenie prvého účtu); heslo je náhodné.
mkdir -p $U/accounts
H=\$(php -r 'echo password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT);')
cat > $U/accounts/zip-admin.yaml <<EOF2
state: enabled
email: zip@example.test
hashed_password: '\$H'
access:
  admin: { login: true, super: true }
  site: { login: true }
EOF2
grep -q '^timezone:' $U/config/system.yaml || printf '\ntimezone: Europe/Bratislava\n' >> $U/config/system.yaml
chown -R abc:users $U/plugins/prenota $U/config $U/accounts /config/mailcatch
EOS
podman exec -u abc "$C" sh -c 'cd /app/www/public && bin/grav clearcache --quiet >/dev/null 2>&1 || true'

podman exec -i "$C" sh -c 'cat > /tmp/zipcheck.php' <<'PHP'
<?php
// Kontrola čistej inštalácie zipu (beží v kontajneri prenota-grav-zip ako abc).
$ok = 0;
$fail = 0;
$data = '/config/www/user/data/prenota';
function check(string $name, bool $cond, string $info = ''): void
{
    global $ok, $fail;
    $cond ? $ok++ : $fail++;
    echo ($cond ? 'OK   ' : 'FAIL ') . $name . ($cond || '' === $info ? '' : " – $info") . "\n";
}
function http(string $method, string $path, ?array $json = null): array
{
    $ch = curl_init('http://localhost' . $path);
    $h = [];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => static function ($c, string $l) use (&$h): int {
            $p = explode(':', $l, 2);
            if (2 === count($p)) {
                $h[strtolower(trim($p[0]))] = trim($p[1]);
            }
            return strlen($l);
        }]);
    if (null !== $json) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($json));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$code, $body, $h];
}
check('data.none_before', !is_dir($data));
[$st, $body] = http('GET', '/api/rzv/v1/catalog');
check('first.catalog_200', 200 === $st && isset(json_decode($body, true)['services']), "status $st");
check('first.sqlite', is_file("$data/prenota.sqlite"));
check('first.secret_600', is_file("$data/secret.key") && 0600 === (fileperms("$data/secret.key") & 0777));
$opts = json_decode((string) @file_get_contents("$data/options.json"), true);
check('first.db_version', !empty($opts['rzv_db_version']));
$pdo = new PDO("sqlite:$data/prenota.sqlite");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$tables = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name LIKE 'rzv_%'")->fetchColumn();
check('first.tables', (int) $tables >= 20, "$tables");
$pdo->exec("INSERT INTO rzv_workers (name, active) VALUES ('Zip', 1)");
$w = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO rzv_services (name, duration, price) VALUES ('Strih', 60, 20)");
$s = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO rzv_service_worker (service_id, worker_id) VALUES ($s, $w)");
[, $days] = http('GET', "/api/rzv/v1/days?service=$s");
$date = (string) (json_decode($days, true)['days'][0] ?? '');
[, $times] = http('GET', "/api/rzv/v1/times?service=$s&date=$date");
$time = (string) (json_decode($times, true)['times'][0] ?? '');
check('rest.slot', '' !== $date && '' !== $time, "$date $time");
[$st, $body] = http('POST', '/api/rzv/v1/bookings', ['service_id' => $s, 'date' => $date, 'time' => $time, 'terms' => 1,
    'first_name' => 'Zip', 'last_name' => 'Test', 'email' => 'zip@example.test', 'phone' => '0905000000']);
$b = json_decode($body, true);
check('rest.booking', 200 === $st && true === ($b['ok'] ?? null) && '' !== ($b['token'] ?? ''), "status $st $body");
usleep(300000);
check('mail.sent', count(glob('/config/mailcatch/*.eml') ?: []) >= 2);
[$st, , $h] = http('GET', '/prenota-admin');
check('admin.redirect_login', 302 === $st && str_ends_with($h['location'] ?? '', '/login'), "status $st");
[$st] = http('GET', '/?rzv_ical=bad');
check('page.ical_404', 404 === $st, "status $st");
[$st, $body] = http('GET', '/user/plugins/prenota/assets/widget.js');
check('asset.widget_js', 200 === $st && strlen($body) > 1000, "status $st");
$log = (string) @file_get_contents('/app/www/public/logs/grav.log');
check('log.no_prenota_errors', !preg_match('/(CRITICAL|ERROR).*(Prenota|prenota)/', $log), substr($log, -300));
echo "\n$ok OK, $fail FAIL\n";
exit($fail ? 1 : 0);
PHP
podman exec -u abc "$C" php /tmp/zipcheck.php
