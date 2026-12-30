# BotOfTheSpecter web container: Caddy + PHP 8.5 FPM.
# Runs on syd-core-01 bound to the Specter address 10.10.240.11.
# The web root is mounted from the host at /var/www so deploys copy
# files the same way they did on web1, and the Caddyfile roots and
# PHP socket path work unchanged.
#
# Build: docker compose -f web/container/compose.yaml build
# The LochStudios deploy script rebuilds and recreates this container
# when anything under web/container/ changes.

FROM caddy:2.11-builder AS caddy-build
RUN xcaddy build v2.11.4 \
    --with github.com/caddy-dns/cloudflare

FROM node:22-bookworm-slim AS node-build

FROM php:8.5-fpm

# System libraries for the PHP extensions the sites use.
RUN apt-get update && apt-get install -y --no-install-recommends \
        libfreetype-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libwebp-dev \
        libicu-dev \
        libzip-dev \
        libxml2-dev \
        libxslt1-dev \
        libssh2-1-dev \
        libonig-dev \
        curl \
        python3 \
        ca-certificates \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        ftp \
        gd \
        gettext \
        intl \
        mysqli \
        pcntl \
        pdo_mysql \
        shmop \
        sockets \
        sysvmsg \
        sysvsem \
        sysvshm \
        xsl \
        zip \
    && pecl install ssh2 \
    && docker-php-ext-enable ssh2 \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=caddy-build /usr/bin/caddy /usr/bin/caddy
# Node 22 for the dashboard and admin front-end builds during deploys.
COPY --from=node-build /usr/local/bin/node /usr/local/bin/node
COPY --from=node-build /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# PHP-FPM pool matching web1: same socket path the Caddyfile expects,
# same worker counts, sessions in the mounted volume.
COPY php-fpm-pool.conf /usr/local/etc/php-fpm.d/www.conf
COPY php.ini /usr/local/etc/php/conf.d/specter.ini
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p /run/php /var/www /data/caddy /config/caddy /var/lib/php/sessions \
    && chown -R www-data:www-data /run/php /var/lib/php/sessions

ENV XDG_DATA_HOME=/data \
    XDG_CONFIG_HOME=/config

EXPOSE 80 443
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
