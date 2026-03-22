FROM php:8.4-fpm-alpine

# Dépendances système
RUN apk add --no-cache \
    bash git curl unzip \
    icu-dev oniguruma-dev \
    libzip-dev postgresql-dev \
    poppler-utils \       
    tesseract-ocr \        
    tesseract-ocr-data-fra 

# Extensions PHP
RUN docker-php-ext-install -j$(nproc) \
    intl pdo pdo_pgsql zip opcache

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Config PHP
COPY docker/php/conf.d/app.ini /usr/local/etc/php/conf.d/app.ini

WORKDIR /var/www/html

# User non-root
RUN addgroup -g 1000 app && adduser -G app -g app -s /bin/sh -D -u 1000 app
