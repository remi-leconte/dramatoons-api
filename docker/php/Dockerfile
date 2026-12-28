FROM php:8.4-fpm-alpine3.24 AS base

RUN apk add --no-cache \
    icu-dev \
    libzip-dev \
    libpng-dev \
    su-exec

RUN docker-php-ext-install \
    intl \
    pcntl \
    pdo_mysql \
    zip \
    opcache

RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers \
    && pecl install apcu redis \
    && docker-php-ext-enable apcu redis \
    && apk del .build-deps

WORKDIR /var/www/html

FROM base AS dev

RUN apk add --no-cache git unzip openssh $PHPIZE_DEPS linux-headers \
    && pecl install xdebug \
    && docker-php-ext-enable xdebug \
    && apk del $PHPIZE_DEPS linux-headers

RUN echo "xdebug.mode=debug,coverage" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
    && echo "xdebug.client_host=host.docker.internal" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
    && echo "xdebug.client_port=9003" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
    && echo "xdebug.start_with_request=yes" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
    && echo "xdebug.log=/tmp/xdebug.log" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

USER www-data

EXPOSE 9000
CMD ["php-fpm"]

FROM base AS builder

RUN apk add --no-cache git unzip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./

RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY . .

RUN composer dump-autoload --optimize --classmap-authoritative --no-dev

FROM base AS prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# Configuration Sécurité & Limites PHP
RUN { \
    echo 'expose_php = Off'; \
    echo 'memory_limit = 512M'; \
    echo 'upload_max_filesize = 1M'; \
    echo 'post_max_size = 20M'; \
    echo 'session.cookie_httponly = 1'; \
    echo 'session.cookie_secure = 1'; \
    echo 'session.use_strict_mode = 1'; \
    } > /usr/local/etc/php/conf.d/custom-security.ini

# Configuration OPcache + JIT (PHP 8.4)
RUN { \
    echo 'opcache.enable=1'; \
    echo 'opcache.memory_consumption=256'; \
    echo 'opcache.interned_strings_buffer=16'; \
    echo 'opcache.max_accelerated_files=20000'; \
    echo 'opcache.revalidate_freq=0'; \
    echo 'opcache.validate_timestamps=0'; \
    echo 'opcache.jit=tracing'; \
    echo 'opcache.jit_buffer_size=128M'; \
    } > /usr/local/etc/php/conf.d/opcache-recommended.ini

# L'image officielle note chaque appel, toujours « /index.php » : les accès sont notés par le proxy
RUN { \
    echo '[www]'; \
    echo 'access.log = /dev/null'; \
    } > /usr/local/etc/php-fpm.d/zz-journal-acces.conf

COPY --from=builder /var/www/html /var/www/html

RUN mkdir -p /var/www/html/var /var/www/html/public/upload /var/www/html/config/jwt \
    && chown -R www-data:www-data /var/www/html/var /var/www/html/public/upload /var/www/html/config/jwt

COPY docker/php/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
RUN chmod +x /usr/local/bin/docker-entrypoint

# Version jointe aux erreurs signalées
ARG APP_VERSION=dev
ENV APP_VERSION=$APP_VERSION

ENTRYPOINT ["docker-entrypoint"]

EXPOSE 9000
CMD ["php-fpm"]