#!/bin/sh
set -eu
mkdir -p /var/lib/vora-staging storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
chown -R www-data:www-data /var/lib/vora-staging storage
if [ ! -f /var/lib/vora-staging/.initialized ]; then
    echo 'Waiting for explicit local SQLite initialization. See docker/local/README.md.'
fi
while [ ! -f /var/lib/vora-staging/.initialized ]; do sleep 1; done
sh /app/docker/local/trust-local-ca.sh
# The tls service (Caddy) serves https://127.0.0.1:18080 and forwards to this
# server, which listens only inside the shared network namespace. Laravel's
# development router, wrapped by https-router.php, resolves index.php and static
# files from getcwd(). PHP_CLI_SERVER_WORKERS (Compose) lets the OAuth callback's
# token request reach the provider on this same server while the callback waits.
exec su -s /bin/sh www-data -c 'cd /app/public && exec php -S 127.0.0.1:18081 ../docker/local/https-router.php'
