FROM composer:2.10.2 AS composer
FROM php:8.5.9-fpm-bookworm

ENV MAGICK_TEMPORARY_PATH=/app/storage/framework/tmp \
    TMPDIR=/app/storage/framework/tmp

RUN apt-get update \
    && apt-get install -y --no-install-recommends git imagemagick libfreetype6-dev libheif-dev libicu-dev libjpeg62-turbo-dev libmagickwand-dev libpng-dev libpq-dev libzip-dev nginx unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install gd intl pcntl pdo_pgsql zip \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
COPY docker/php/nginx.conf /etc/nginx/nginx.conf
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

RUN sed -i \
        -e 's|^[;[:space:]]*error_log[[:space:]]*=.*$|error_log = /tmp/php-fpm.log|' \
        -e 's|^[;[:space:]]*pid[[:space:]]*=.*$|pid = /tmp/php-fpm.pid|' \
        /usr/local/etc/php-fpm.conf \
    && sed -i 's/^listen = .*/listen = 127.0.0.1:9000/' /usr/local/etc/php-fpm.d/www.conf \
    && echo "clear_env = no" >> /usr/local/etc/php-fpm.d/www.conf \
    && echo "catch_workers_output = yes" >> /usr/local/etc/php-fpm.d/www.conf

WORKDIR /app
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
