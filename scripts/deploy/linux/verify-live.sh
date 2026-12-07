#!/usr/bin/env bash
# Application-specific live verification for host-profile linux. The shared
# deployment action runs it on the runner after `artisan up` and its own /up
# check, with DEPLOY_SSH_TARGET and DEPLOY_SITE_URL set; VORA_DEPLOY_SIGN_IN
# (provider or embedded) comes from the job. A failure here returns the release
# to maintenance, so it asks only the host's own web server (ORIGIN_URL, under
# the site's name) and never a CDN in front of it; the workflow checks the
# public path separately afterwards.
#
# Proves that the web server can read the renamed-in public directory (a built
# asset and robots.txt), that Laravel renders the home page, and that sign-in
# hands off to the identity provider: an external one in provider mode, or, in
# embedded mode, the provider mounted on this site, whose own sign-in page must
# then render.
set -euo pipefail

: "${DEPLOY_SSH_TARGET:?}"
: "${DEPLOY_SITE_URL:?}"
origin=${ORIGIN_URL:-https://127.0.0.1}
retry_delay=${VERIFY_RETRY_DELAY_SECONDS:-3}
sign_in=${VORA_DEPLOY_SIGN_IN:-}

[[ "$DEPLOY_SITE_URL" =~ ^https://([A-Za-z0-9.-]+)/?$ ]] || {
    echo 'DEPLOY_SITE_URL must be an https origin without a path.' >&2
    exit 2
}
site_host=${BASH_REMATCH[1]}
[[ "$origin" =~ ^https://([0-9]{1,3}(\.[0-9]{1,3}){3})(:([0-9]{1,5}))?/?$ ]] || {
    echo 'ORIGIN_URL must be https:// followed by an IPv4 address and optional port.' >&2
    exit 2
}
origin_address=${BASH_REMATCH[1]}
origin_port=${BASH_REMATCH[4]:-443}
[[ "$retry_delay" =~ ^[0-9]{1,2}$ ]] || {
    echo 'VERIFY_RETRY_DELAY_SECONDS must be a whole number of seconds below 100.' >&2
    exit 2
}
[[ "$sign_in" == provider || "$sign_in" == embedded ]] || {
    echo 'VORA_DEPLOY_SIGN_IN must be provider or embedded.' >&2
    exit 2
}

# shellcheck disable=SC2029 # arguments are validated above and expand on the runner
ssh "$DEPLOY_SSH_TARGET" "nohup bash -s -- $(printf '%q ' "$site_host" "$origin_address" "$origin_port" "$retry_delay" "$sign_in")" <<'REMOTE'
set -euo pipefail
site_host=$1
address=$2
port=$3
retry_delay=$4
sign_in=$5
# Embedded sign-in sends /login to <mount>/oauth/authorize on this same site.
embedded_authorize='^https://[^/?#]+((/[A-Za-z0-9._-]+)+)/oauth/authorize([?#]|$)'
provider_mount=

# Prints "<status> <redirect-url>" for one request. --insecure: this is the host
# talking to itself on loopback; the certificate is for the CDN, not for clients.
probe() {
    local result
    result=$(curl --silent --insecure --noproxy '*' --max-time 15 --output /dev/null \
        --resolve "$site_host:$port:$address" \
        --write-out '%{http_code} %{redirect_url}' "https://$site_host:$port$1") || result='000 '
    printf '%s\n' "$result"
}

expect() {
    local path=$1 want=$2 attempt result status location host
    for attempt in 1 2 3; do
        result=$(probe "$path")
        status=${result%% *}
        location=${result#* }
        host=
        [[ "$location" =~ ^https://([^/:?#]+) ]] && host=${BASH_REMATCH[1]}
        case $want in
            200) [ "$status" = 200 ] && { echo "Origin $path: HTTP 200"; return 0; } ;;
            provider)
                if [[ "$status" =~ ^30[12378]$ && -n "$host" && "$host" != "$site_host" ]]; then
                    echo "Origin $path: HTTP $status to the identity provider"
                    return 0
                fi ;;
            embedded)
                if [[ "$status" =~ ^30[12378]$ && "$host" == "$site_host" && "$location" =~ $embedded_authorize ]]; then
                    provider_mount=${BASH_REMATCH[1]}
                    echo "Origin $path: HTTP $status to the embedded identity provider"
                    return 0
                fi ;;
        esac
        [ "$attempt" -lt 3 ] && sleep "$retry_delay"
    done
    echo "Origin $path answered HTTP $status; expected $want." >&2
    return 1
}

expect /build/manifest.json 200
expect /robots.txt 200
expect / 200
expect /login "$sign_in"
if [ "$sign_in" = embedded ]; then
    # The mounted provider renders its own sign-in page, from its own routes and tables.
    expect "$provider_mount/login" 200
fi
REMOTE
