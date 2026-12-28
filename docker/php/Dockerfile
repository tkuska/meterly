FROM php:8.6.1-fpm-alpine AS base

RUN apk add --no-cache \
        freetype \
        icu-libs \
        libjpeg-turbo \
        libpng \
        libpq \
        libzip \
        oniguruma \
    && apk add --no-cache --virtual .php-build-deps \
        freetype-dev \
        icu-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libpq-dev \
        libzip-dev \
        oniguruma-dev \
        $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        gd \
        intl \
        mbstring \
        pdo_pgsql \
        zip \
    && apk del .php-build-deps

RUN apk upgrade --no-cache

COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /app
ENTRYPOINT ["entrypoint.sh"]

FROM base AS dev

ENV APP_ENV=dev

CMD ["php-fpm", "-F"]

FROM base AS release

ENV APP_ENV=prod APP_DEBUG=0

COPY composer.json composer.lock symfony.lock ./
RUN composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --optimize-autoloader

COPY importmap.php ./
COPY assets/ ./assets/
COPY bin/ ./bin/
COPY config/ ./config/
COPY migrations/ ./migrations/
COPY public/ ./public/
COPY src/ ./src/
COPY templates/ ./templates/
COPY translations/ ./translations/

# Symfony loads .env on startup. Actual production settings come from Compose.
RUN touch .env \
    && composer dump-autoload --classmap-authoritative --no-dev \
    && php bin/console importmap:install --env=prod --no-debug \
    && php bin/console asset-map:compile --env=prod --no-debug \
    && DATABASE_URL='postgresql://localhost/meterly?serverVersion=16' php bin/console cache:clear --env=prod --no-debug

CMD ["php-fpm", "-F"]

FROM caddy:2.11.9-alpine AS web
COPY --from=release /app/public /app/public
COPY docker/caddy/Caddyfile /etc/caddy/Caddyfile

FROM release AS prod
