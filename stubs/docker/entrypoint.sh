#!/bin/sh
# Container entrypoint: prepares storage, optionally migrates, then starts the CMD.
#   RUN_MIGRATIONS=1   run "php bin/engeen migrate" before starting (once per deploy, not per request)
#   CACHE_CONFIG=1     run "php bin/engeen config:cache"
set -e
cd /var/www/html

mkdir -p storage/cache storage/logs storage/templates_compile storage/templates_cache
chown -R www-data:www-data storage

if [ "${RUN_MIGRATIONS:-0}" = "1" ]; then
    su -s /bin/sh www-data -c "php bin/engeen migrate"
fi

if [ "${CACHE_CONFIG:-0}" = "1" ]; then
    su -s /bin/sh www-data -c "php bin/engeen config:cache"
fi

exec "$@"
