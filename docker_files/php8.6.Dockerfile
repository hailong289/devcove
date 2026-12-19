ARG BASE_REGISTRY=public.ecr.aws/docker/library
FROM ${BASE_REGISTRY}/composer:2 AS composer
FROM ${BASE_REGISTRY}/php:8.6-fpm-alpine

# Composer from the official image: cached as its own layer, no installer download.
COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# PHP 8.6 official images dropped PEAR/PECL; bundle PIE (PHP Installer for Extensions)
# both for this build and for runtime extension installs in Manager.
COPY --from=ghcr.io/php/pie:bin /pie /usr/local/bin/pie

# Runtime libraries stay. Compilers are installed in a virtual package and removed
# in this same layer, so they are not part of the image.
# Note: PHP 8.6 official images also no longer bundle mbstring by default.
RUN apk add --no-cache \
        bash git curl unzip supervisor \
        freetype libjpeg-turbo libpng libzip libxml2 oniguruma \
    && apk add --no-cache --virtual .php-build \
        $PHPIZE_DEPS \
        libtool \
        freetype-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libzip-dev \
        libxml2-dev \
        oniguruma-dev \
        linux-headers \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mysqli gd zip sockets pcntl mbstring \
    && pie install -n phpredis/phpredis:^6.4@RC \
    && apk del .php-build \
    && rm -rf /tmp/pear /root/.pie /root/.composer \
    && docker-php-source delete

EXPOSE 9000

CMD ["php-fpm"]
