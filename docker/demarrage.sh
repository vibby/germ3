#!/bin/sh
set -e
cd /var/www/html
mkdir -p var
# Aussi quand composer.lock a changé depuis la dernière installation (après un git pull).
if [ ! -f vendor/composer/installed.json ] || [ composer.lock -nt vendor/composer/installed.json ]; then
    composer install --no-interaction
    touch vendor/composer/installed.json
fi
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
# En développement, une base sans personne reçoit les données de démonstration (admin@example.com / password).
if [ "${APP_ENV:-dev}" = "dev" ]; then
    php bin/console germ:demo --si-vide --no-interaction
fi
# Rend au développeur les fichiers créés en root (vendor, cache).
chown -R "${APACHE_RUN_USER#\#}:${APACHE_RUN_GROUP#\#}" var vendor 2>/dev/null || true
exec apache2-foreground
