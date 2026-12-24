#!/bin/sh
# Préparation avant le démarrage du portail (service « init » de docker-compose) :
# dépendances en développement, tables du back-office, droits de var/.
set -e
cd /var/www

# Développement : dépendances installées au premier démarrage (volume « app_vendor »)
if [ "${APP_ENV:-dev}" != "prod" ] && [ ! -f vendor/autoload_runtime.php ]; then
    echo "Calipso : installation des dépendances Composer…"
    make install
fi

# Tables du back-office (sans risque si elles existent déjà ; un échec n'empêche pas le démarrage)
php bin/console calipso:db:init --no-interaction || echo "Calipso : base de données des réglages indisponible, valeurs par défaut utilisées."

# Dossiers d'exécution accessibles au serveur web
mkdir -p var/cache var/log var/mock var/data
chown -R www-data: var
