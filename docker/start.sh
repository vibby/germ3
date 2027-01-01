#!/bin/sh
set -e
cd /var/www/html
mkdir -p var
# Also when composer.lock has changed since the last install (after a git pull).
if [ ! -f vendor/composer/installed.json ] || [ composer.lock -nt vendor/composer/installed.json ]; then
    composer install --no-interaction
    touch vendor/composer/installed.json
fi
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
# In development, a database without people receives the demo data (admin@example.com / password).
if [ "${APP_ENV:-dev}" = "dev" ]; then
    php bin/console germ:demo --if-empty --no-interaction
fi
# Gives the files created as root (vendor, cache) back to the developer.
chown -R "${APACHE_RUN_USER#\#}:${APACHE_RUN_GROUP#\#}" var vendor 2>/dev/null || true
exec apache2-foreground
