# syntax=docker/dockerfile:1

FROM composer:2 AS vendor

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --ignore-platform-req=ext-ldap

FROM php:8.3-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libldap2-dev libonig-dev \
    && docker-php-ext-configure ldap \
    && docker-php-ext-install -j"$(nproc)" ldap pdo_mysql mbstring \
    && rm -rf /var/lib/apt/lists/*

COPY docker/php/adis.ini /usr/local/etc/php/conf.d/adis.ini
COPY docker/php/entrypoint.sh /usr/local/bin/adis-entrypoint
RUN chmod 755 /usr/local/bin/adis-entrypoint

WORKDIR /var/www/adis

COPY --from=vendor /app/vendor ./vendor
COPY composer.json composer.lock ./
COPY config ./config
COPY src ./src
COPY cli ./cli
COPY public ./public

RUN mkdir -p storage/logs storage/sessions storage/cache storage/tmp

ENV LDAPTLS_REQCERT=never

EXPOSE 8080

ENTRYPOINT ["adis-entrypoint"]
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public"]
