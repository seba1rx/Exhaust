# Reference image for an Engeen/Exhaust app (Apache + PHP 8.4).
# Copy to the app root and adapt. Build: docker build -t my-app .
FROM php:8.4-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends supervisor unzip libzip-dev \
    && docker-php-ext-install pdo_mysql pcntl zip \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# public/ is the document root
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY . .
RUN composer install --no-dev --optimize-autoloader --no-interaction

# storage/ must be writable by the web server user (www-data), never chmod 777
RUN mkdir -p storage/cache storage/logs storage/templates_compile storage/templates_cache \
    && chown -R www-data:www-data storage

COPY stubs/docker/supervisord.conf /etc/supervisor/conf.d/app.conf
COPY stubs/docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["entrypoint.sh"]
CMD ["supervisord", "-n", "-c", "/etc/supervisor/supervisord.conf"]
