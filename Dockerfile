# Environnement de développement de germ, proche de l'hébergement OVH Perso :
# PHP 8.3 sous Apache, SQLite, pas de serveur de base de données.
FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev \
    && docker-php-ext-install intl zip opcache \
    && rm -rf /var/lib/apt/lists/*

# pdo_sqlite est déjà compilé dans l'image officielle.
RUN a2enmod rewrite \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n</Directory>\n' > /etc/apache2/conf-available/germ.conf \
    && a2enconf germ

COPY docker/php.ini /usr/local/etc/php/conf.d/germ.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Au démarrage : dépendances et base de données à jour, puis Apache.
COPY docker/demarrage.sh /usr/local/bin/germ-demarrage
CMD ["germ-demarrage"]
