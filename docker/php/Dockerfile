FROM php:8.4-fpm-alpine AS base

RUN apk add --no-cache \
        icu-dev \
        libzip-dev \
        postgresql-dev \
        $PHPIZE_DEPS \
    && docker-php-ext-install -j"$(nproc)" \
        intl \
        opcache \
        pdo_pgsql \
        zip \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

FROM base AS dev

ENV APP_ENV=dev

CMD ["php-fpm", "-F"]

FROM base AS prod

ENV APP_ENV=prod

COPY composer.json composer.lock symfony.lock ./
RUN composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --optimize-autoloader

COPY . .

RUN composer dump-autoload --classmap-authoritative --no-dev \
    && php bin/console cache:clear --env=prod --no-debug

CMD ["php-fpm", "-F"]
