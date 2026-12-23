# Development container for the API. Built by docker-compose.yml, which mounts the project at /app: the image only
# holds PHP, Composer and supervisord, and runs whatever code and vendor/ the project has (see supervisord.conf).
FROM php:8.5-cli-alpine

# pdo_mysql: Doctrine on MySQL. pcntl: queue timeouts and clean shutdown of the workers and Reverb.
# bcmath, intl, zip: used by dependencies and Composer. pdo_sqlite (the tests' database) ships with the image.
RUN apk add --no-cache icu-libs libzip supervisor \
    && apk add --no-cache --virtual .build-deps icu-dev libzip-dev \
    && docker-php-ext-install bcmath intl pcntl pdo_mysql zip \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY supervisord.conf /etc/supervisord.conf

# Runs as the host user (see `user` in docker-compose.yml), who has no home in the image: Composer and tinker
# (psysh) need a writable one.
ENV HOME=/tmp COMPOSER_HOME=/tmp/composer

WORKDIR /app
EXPOSE 8000 8080
CMD ["supervisord", "-c", "/etc/supervisord.conf"]
