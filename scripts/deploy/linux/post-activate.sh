#!/usr/bin/env bash
# Stable-path permissions for host-profile linux, run by the shared deployment
# action after selection and cache rebuild, while the release is still down:
#   post-activate.sh <stable-path> <php> <candidate-path>
# The selected directory was renamed in from the release tree, so it carries
# that tree's mode. The web server reaches public/ through the account home's
# own traversal grant; keep the application directory traversable without being
# listable, and keep secrets owner-only, as the cPanel path does.
# Must not run `artisan up` or start cron or workers.
set -euo pipefail

if [[ $# -ne 3 ]]; then
    echo 'usage: post-activate.sh <stable-path> <php> <candidate-path>' >&2
    exit 2
fi
stable_path=$1

[[ "$stable_path" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || {
    echo 'The post-activation hook received an unsafe application path.' >&2
    exit 2
}

stable="$HOME/$stable_path"
[[ -d "$stable" && ! -L "$stable" && -f "$stable/artisan" ]] || {
    echo 'The selected application is not a real Laravel directory.' >&2
    exit 1
}
[[ -f "$stable/.env" && ! -L "$stable/.env" ]] || {
    echo 'The selected application has no private .env.' >&2
    exit 1
}

chmod 711 "$stable"
chmod 600 "$stable/.env"
if [[ -e "$stable/bootstrap/cache/config.php" || -L "$stable/bootstrap/cache/config.php" ]]; then
    [[ -f "$stable/bootstrap/cache/config.php" && ! -L "$stable/bootstrap/cache/config.php" ]] || {
        echo 'The cached configuration is not a regular file.' >&2
        exit 1
    }
    chmod 600 "$stable/bootstrap/cache/config.php"
fi
echo 'Selected application directory is traversable; .env and cached configuration are owner-only.'
