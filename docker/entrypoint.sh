#!/bin/sh
set -e

cd /app

# Développement : dépendances installées au premier démarrage (volume « vendor »)
if [ "${APP_ENV:-dev}" != "prod" ] && [ ! -f vendor/autoload_runtime.php ]; then
    echo "Calipso : installation des dépendances Composer…"
    composer install --no-interaction --no-progress --prefer-dist
fi

# Apache (mod_php) ne transmet pas les variables d'environnement du conteneur à PHP :
# on déclare celles de l'application (docker run -e …, environment: dans compose.yaml).
: > /etc/apache2/conf-enabled/zz-calipso-env.conf
for name in $(env | sed -n 's/^\(APP_[A-Z0-9_]*\|EASYVISTA_[A-Z0-9_]*\|CALIPSO_[A-Z0-9_]*\|DATABASE_URL\|DEFAULT_URI\)=.*/\1/p'); do
    echo "PassEnv $name" >> /etc/apache2/conf-enabled/zz-calipso-env.conf
done

# Tables du back-office (sans risque si elles existent déjà ; un échec n'empêche pas le démarrage)
php bin/console calipso:db:init --no-interaction || echo "Calipso : base de données des réglages indisponible, valeurs par défaut utilisées."

# Dossiers d'exécution accessibles à Apache (dont la base SQLite de démonstration)
mkdir -p var/cache var/log var/mock var/data
chown -R www-data:www-data var

exec docker-php-entrypoint "$@"
