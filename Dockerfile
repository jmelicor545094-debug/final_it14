FROM php:8.2-apache-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates unzip libpq-dev libzip-dev libonig-dev libxml2-dev libicu-dev \
    libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 pdo_pgsql pdo_mysql bcmath gd zip mbstring xml intl fileinfo opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY . .
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /tmp/apache2 \
    && composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
    && composer check-platform-reqs --no-dev \
    && chown -R www-data:www-data storage bootstrap/cache /tmp/apache2 \
    && chmod -R ug+rwX storage bootstrap/cache \
    && sed -i 's/\r$//' docker/entrypoint.sh docker/apache-envvars.sh \
    && chmod 755 docker/entrypoint.sh

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/ports.conf /etc/apache2/ports.conf
COPY docker/prefork.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY docker/php-production.ini /usr/local/etc/php/conf.d/medcare-production.ini
ENV PORT=10000 APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr \
    APACHE_ENVVARS=/var/www/html/docker/apache-envvars.sh PGCONNECT_TIMEOUT=5
USER www-data
EXPOSE 10000
ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]
