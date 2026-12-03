# syntax=docker/dockerfile:1
#
# Calipso : PHP 8.4 + Apache
#
#   Développement : docker compose up            (cible « dev », sources montées)
#   Production    : docker build --target prod -t calipso .
#
FROM php:8.4-apache AS base

# Autorités de certification de l'entreprise (proxy qui inspecte le HTTPS) : à déposer dans docker/certs/
# au format PEM. Indispensable avant tout téléchargement HTTPS (curl, pecl, composer). Voir docker/certs/README.md
COPY docker/certs/ /tmp/calipso-certs/
RUN set -e; n=0; \
    for f in /tmp/calipso-certs/*.crt /tmp/calipso-certs/*.cer /tmp/calipso-certs/*.pem; do \
        [ -f "$f" ] || continue; \
        if grep -q "BEGIN CERTIFICATE" "$f"; then \
            cp "$f" "/usr/local/share/ca-certificates/calipso-$(basename "${f%.*}").crt"; n=$((n+1)); \
        else \
            echo "ERREUR : $f n'est pas au format PEM/Base64 (exporter en « X.509 encodé en base 64 »)" >&2; exit 1; \
        fi; \
    done; \
    rm -rf /tmp/calipso-certs; \
    if [ "$n" -gt 0 ]; then update-ca-certificates; echo "Calipso : $n certificat(s) d'autorité ajouté(s)"; fi

# Extensions PHP : intl (normalisation des textes), opcache, zip (Composer),
# pdo_mysql (base MariaDB des réglages du back-office)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libzip-dev unzip git \
    && docker-php-ext-install -j"$(nproc)" intl opcache zip pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

# Pilote SQL Server, pour lire la base EasyVista (questionnaires des services, EASYVISTA_DATABASE_URL) :
#   $env:WITH_SQLSRV=1; docker compose up -d --build
# Installe le pilote ODBC Microsoft (msodbcsql18) : construire avec cette option vaut acceptation
# de sa licence (https://aka.ms/odbc18eula).
ARG WITH_SQLSRV=0
RUN if [ "$WITH_SQLSRV" = "1" ]; then \
        apt-get update \
        && apt-get install -y --no-install-recommends gnupg curl unixodbc-dev \
        && curl -fsSL https://packages.microsoft.com/keys/microsoft.asc | gpg --dearmor -o /usr/share/keyrings/microsoft-prod.gpg \
        && curl -fsSL "https://packages.microsoft.com/config/debian/$(. /etc/os-release && echo "$VERSION_ID")/prod.list" > /etc/apt/sources.list.d/mssql-release.list \
        && apt-get update \
        && ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18 \
        && pecl install sqlsrv pdo_sqlsrv \
        && docker-php-ext-enable sqlsrv pdo_sqlsrv \
        && rm -rf /var/lib/apt/lists/* /tmp/pear; \
    fi

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Apache : racine web sur public/, toutes les URL vers index.php
RUN a2enmod rewrite headers \
    && echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-calipso.ini
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/calipso-entrypoint

WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1

ENTRYPOINT ["calipso-entrypoint"]
CMD ["apache2-foreground"]

# ---------------------------------------------------------------------------
# Développement : les sources sont montées par compose.yaml,
# les dépendances sont installées au premier démarrage.
FROM base AS dev
ENV APP_ENV=dev
RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# ---------------------------------------------------------------------------
# Production : image autonome, sans outils de développement.
FROM base AS prod
ENV APP_ENV=prod APP_DEBUG=0
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php-prod.ini /usr/local/etc/php/conf.d/zz-calipso-prod.ini

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress

COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && composer dump-env prod \
    && php bin/console cache:warmup \
    && chown -R www-data:www-data var
