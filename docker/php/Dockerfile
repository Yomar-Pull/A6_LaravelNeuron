# PHP 8.4 para la API, Horizon y el scheduler de A6.
#
# pdo_pgsql: la base. redis (phpredis): las colas, la caché y las sesiones. pcntl y posix: los workers
# de Horizon (señales, timeout de los jobs).
FROM php:8.4-cli-bookworm

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip git ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pcntl redis pdo_pgsql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
