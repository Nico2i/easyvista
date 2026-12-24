# syntax=docker/dockerfile:1
#
# Calipso, sur l'image PHP 8.4 du Département (application dans /var/www, racine web /var/www/public)
#
#   Développement : make up                       (cible « dev », sources montées)
#   Production    : docker build -t calipso .     (cible « prod », dernière étape)
#
# Hors du réseau départemental : « make build-base » puis --build-arg BASE_IMAGE=local/calipso-php84
ARG BASE_IMAGE=harbor.cotesdarmor.dpt/base-images/php84

FROM ${BASE_IMAGE} AS base

# Autorités de certification internes supplémentaires (facultatif) : voir docker/certs/README.md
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

# L'image de base fournit PHP et ses extensions : on s'arrête tout de suite s'il en manque une
RUN php -r '$m = array_filter(["ctype", "dom", "iconv", "intl", "mbstring", "pdo_mysql"], fn ($e) => !extension_loaded($e)); if ($m) { fwrite(STDERR, "ERREUR : extensions PHP absentes de l image de base : ".implode(", ", $m)."\n"); exit(1); }'

# Pilote SQL Server, pour lire la base EasyVista (questionnaires, périmètres, « À traiter ») : WITH_SQLSRV=1.
# Installe le pilote ODBC Microsoft (msodbcsql18) : construire avec cette option vaut acceptation
# de sa licence (https://aka.ms/odbc18eula). Sans effet si l'image de base a déjà pdo_sqlsrv.
ARG WITH_SQLSRV=0
ARG INSECURE_DOWNLOADS=0
COPY docker/install-sqlsrv.sh /usr/local/bin/calipso-install-sqlsrv
RUN if [ "$WITH_SQLSRV" = "1" ]; then INSECURE_DOWNLOADS="$INSECURE_DOWNLOADS" sh /usr/local/bin/calipso-install-sqlsrv; fi

# Réglages PHP et Apache, quel que soit le mode d'installation dans l'image de base
COPY docker/php.ini docker/apache-security.conf /tmp/calipso/
RUN set -e; \
    for dir in /usr/local/etc/php/conf.d /etc/php/*/apache2/conf.d /etc/php/*/fpm/conf.d /etc/php/*/cli/conf.d; do \
        if [ -d "$dir" ]; then cp /tmp/calipso/php.ini "$dir/zz-calipso.ini"; fi; \
    done; \
    if [ -d /etc/apache2/conf-enabled ]; then cp /tmp/calipso/apache-security.conf /etc/apache2/conf-enabled/zz-calipso.conf; fi; \
    rm -rf /tmp/calipso

# Préparation au démarrage (service « init » de docker-compose). Ni ENTRYPOINT ni CMD ici :
# le serveur web démarre comme le prévoit l'image de base.
COPY docker/init.sh /usr/local/bin/calipso-init
RUN chmod +x /usr/local/bin/calipso-init

ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /var/www

# ---------------------------------------------------------------------------
# Développement : les sources sont montées par docker-compose.yml,
# les dépendances sont installées au premier démarrage.
FROM base AS dev
ENV APP_ENV=dev

# ---------------------------------------------------------------------------
# Production : image autonome, sans outils de développement.
FROM base AS prod
ENV APP_ENV=prod APP_DEBUG=0

COPY docker/php-prod.ini /tmp/php-prod.ini
RUN set -e; \
    for dir in /usr/local/etc/php/conf.d /etc/php/*/apache2/conf.d /etc/php/*/fpm/conf.d /etc/php/*/cli/conf.d; do \
        if [ -d "$dir" ]; then cp /tmp/php-prod.ini "$dir/zz-calipso-prod.ini"; fi; \
    done; \
    rm /tmp/php-prod.ini

COPY . /var/www

# Install app
RUN make install-prod
RUN chown -R www-data: var
