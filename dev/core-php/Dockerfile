# PHP pre kontrolu a testy jadra: composer:2 (PHP CLI) s PDO MySQL navyše.
# - pdo_sqlite už obraz má. pdo_mysql treba pre testy repozitárov nad MySQL.
# - Zostavenie: podman build -t prenota-core-php dev/core-php (dev/core.sh to urobí sám).
FROM docker.io/library/composer:2
RUN docker-php-ext-install pdo_mysql
