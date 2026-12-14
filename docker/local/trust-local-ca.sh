#!/bin/sh
# Adds the tls service's local CA to this container's trust store, so PHP's
# requests to APP_URL (the OAuth token exchange and provider status checks
# reach the embedded provider through Caddy) verify its certificate.
set -eu
root=/var/lib/vora-staging-tls/caddy/pki/authorities/local/root.crt
waited=0
while [ ! -s "$root" ]; do
    if [ "$waited" -ge 120 ]; then
        echo "The local CA did not appear at $root; is the tls service running?" >&2
        exit 1
    fi
    sleep 1
    waited=$((waited + 1))
done
cp "$root" /usr/local/share/ca-certificates/vora-local-staging.crt
update-ca-certificates > /dev/null
