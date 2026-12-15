FROM php:8.4-cli AS base

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        libicu-dev \
        libpq-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" \
        intl \
        pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer

WORKDIR /app

FROM base AS app

COPY composer.json composer.lock ./
RUN composer install --no-interaction --prefer-dist --no-progress

COPY bin ./bin
COPY public ./public
COPY docker/php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
COPY src ./src
COPY tests ./tests
COPY sample ./sample
COPY phpunit.xml phpcs.xml ./

RUN chmod +x /app/bin/sync

CMD ["php", "bin/sync", "create-schema"]
