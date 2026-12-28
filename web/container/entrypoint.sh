#!/bin/sh
# Start PHP-FPM, then run Caddy in the foreground.
# Caddyfile and its environment come from the mounted web root and
# the host env file, the same arrangement web1 used.
set -e

mkdir -p /run/php /var/lib/php/sessions
chown www-data:www-data /run/php /var/lib/php/sessions

php-fpm --daemonize

exec caddy run --config /var/www/web/Caddyfile --adapter caddyfile
