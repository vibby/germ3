# germ's development environment, close to the OVH Perso hosting:
# PHP 8.3 under Apache. The MySQL database is another container (compose.yaml).
FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev \
    && docker-php-ext-install intl zip opcache pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n</Directory>\n' > /etc/apache2/conf-available/germ.conf \
    && a2enconf germ

COPY docker/php.ini /usr/local/etc/php/conf.d/germ.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# On start: dependencies and database brought up to date, then Apache.
COPY docker/start.sh /usr/local/bin/germ-start
CMD ["germ-start"]
