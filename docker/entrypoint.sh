#!/bin/sh
set -e

DATA_DIR="${TANKRADAR_DATA_DIR:-/data}"
mkdir -p "$DATA_DIR/cache" "$DATA_DIR/history" "$DATA_DIR/sessions"
chown -R www-data:www-data "$DATA_DIR"
chmod 700 "$DATA_DIR"

if [ "${1:-}" = "worker" ]; then
    # Hintergrund-Worker als www-data in einer Endlosschleife.
    exec setpriv --reuid=www-data --regid=www-data --init-groups /usr/local/bin/tankradar-worker-loop
fi

if [ "${1:-}" = "bot" ]; then
    # Telegram-Bot (Long Polling) als www-data.
    exec setpriv --reuid=www-data --regid=www-data --init-groups php /var/www/html/bin/telegram-bot.php
fi

exec docker-php-entrypoint "$@"
