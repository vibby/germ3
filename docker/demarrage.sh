#!/bin/sh
set -e
cd /var/www/html
mkdir -p var
if [ ! -f vendor/autoload_runtime.php ]; then
    composer install --no-interaction
fi
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
# Rend au développeur les fichiers créés en root (vendor, cache, base).
chown -R "${APACHE_RUN_USER#\#}:${APACHE_RUN_GROUP#\#}" var vendor 2>/dev/null || true
exec apache2-foreground
