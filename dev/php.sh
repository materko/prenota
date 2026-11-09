#!/bin/sh
# Spustí príkaz v PHP kontajneri nad koreňom projektu (phpcs, phpcbf, phpstan, composer).
#   sh dev/php.sh composer check      sh dev/php.sh vendor/bin/phpcbf
exec docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app composer:2 "$@"
