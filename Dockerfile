# PHP 8.4 Alpine for development and tests.
FROM php:8.4-cli-alpine

RUN apk add --no-cache \
    git \
    unzip \
    bash \
    libzip-dev

RUN docker-php-ext-install -j$(nproc) zip

# PCOV for code coverage; APCu and pcntl for the usage spool tests (1.30: shared store, forked FPM-like processes)
RUN apk add --no-cache $PHPIZE_DEPS \
    && pecl install pcov apcu \
    && docker-php-ext-enable pcov apcu \
    && docker-php-ext-install -j$(nproc) pcntl \
    && echo 'apc.enable_cli=1' > /usr/local/etc/php/conf.d/zz-apcu-cli.ini \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN git config --global --add safe.directory /app

WORKDIR /app

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV PATH="/app/vendor/bin:${PATH}"
