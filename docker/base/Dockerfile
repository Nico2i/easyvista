# Équivalent public de harbor.cotesdarmor.dpt/base-images/php84, uniquement pour construire
# et tester Calipso hors du réseau départemental :
#   make build-base     (docker build -f docker/base/Dockerfile -t local/calipso-php84 .)
FROM php:8.4-apache-bookworm

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git make unzip libicu-dev libzip-dev; \
    docker-php-ext-install -j"$(nproc)" intl opcache pdo_mysql zip; \
    a2enmod headers; \
    rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/base/apache-vhost.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www
