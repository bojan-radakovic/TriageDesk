FROM dunglas/frankenphp:1-php8.5 AS base
RUN install-php-extensions opcache pcntl pdo_mysql redis zip
WORKDIR /app
# Port 8080 needs no special rights, so the service does not run as root.
ENV SERVER_NAME=:8080 LOG_CHANNEL=stderr
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN mkdir -p bootstrap/cache storage/logs storage/framework/cache/data storage/framework/views
COPY composer.json composer.lock ./

# With the tools and the tests, for scripts/check.sh.
FROM base AS dev
# GitHub sometimes answers 429 for phpstan, and Composer gives up after some seconds. What was already
# downloaded is not downloaded again.
RUN for pause in 20 60 120 0; do \
        composer install --no-interaction --no-progress --no-scripts --no-autoloader && exit 0; \
        echo "The packages could not be installed, pause: $pause seconds"; sleep "$pause"; \
    done; exit 1
COPY . .
RUN composer dump-autoload --optimize

FROM base AS prod
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
ENV APP_ENV=production APP_DEBUG=false
RUN composer install --no-interaction --no-progress --no-scripts --no-autoloader --no-dev
COPY artisan ./
COPY app app
COPY bootstrap bootstrap
COPY config config
COPY database/migrations database/migrations
COPY public public
COPY routes routes
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && php artisan route:cache \
    && chown -R www-data:www-data bootstrap/cache storage /data /config
USER www-data
