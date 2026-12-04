#!/bin/sh
set -eu
mkdir -p /var/lib/vora-staging storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
chown -R www-data:www-data /var/lib/vora-staging storage
if [ ! -f /var/lib/vora-staging/.initialized ]; then
    echo 'Waiting for explicit local SQLite initialization. See docker/local/README.md.'
fi
while [ ! -f /var/lib/vora-staging/.initialized ]; do sleep 1; done
# Laravel's development router resolves index.php and static files from getcwd().
# PHP_CLI_SERVER_WORKERS (Compose) lets the OAuth callback's token request reach
# the provider on this same server while the callback waits.
exec su -s /bin/sh www-data -c 'cd /app/public && exec php -S 0.0.0.0:18080 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
