FROM php:8.3-cli-alpine

RUN apk add --no-cache \
    libpq-dev \
    libzip-dev \
    unzip \
    git \
    bash \
    && docker-php-ext-install pdo_pgsql pgsql zip bcmath pcntl

RUN printf "upload_max_filesize=256M\npost_max_size=256M\nmemory_limit=256M\n" \
    > /usr/local/etc/php/conf.d/uploads.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

EXPOSE 8080
