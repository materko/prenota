#!/bin/sh
# Test F11 – snímka dnešného výstupu samostatných stránok (dev/tests/f11-pages.php).
# Spúšťa sa z koreňa repozitára: sh dev/tests/f11-pages.sh
# setup -> page <variant> (každý v samostatnom procese, zdieľajú DB) -> cleanup.

set -e
cd "$(dirname "$0")/../.."

WP="sh /tmp/cl_wpcli.sh eval-file /dev-scripts/tests/f11-pages.php"

echo "== setup"
$WP setup

for v in \
	voucher-active voucher-typed voucher-unpaid \
	rating-form rating-done rating-post-ok rating-post-err \
	qr-pending qr-paid qr-other qr-badsign \
	ical-valid ical-badshape ical-badtoken \
	shortcode-default shortcode-atts stars-html; do
	echo "== page $v"
	$WP page "$v"
done

echo "== cleanup"
$WP cleanup

echo "== dev/_pages/"
ls -la dev/_pages/
