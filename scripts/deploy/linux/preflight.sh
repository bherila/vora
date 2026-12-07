#!/usr/bin/env bash
# Read-only preflight for host-profile linux, run by the shared deployment action
# after upload and before maintenance, cron pause or any database change:
#   preflight.sh <candidate-path> <php> <stable-path>
# Paths are relative to the account home. VORA_DEPLOY_PROFILE (vora or event)
# and VORA_DEPLOY_SIGN_IN (provider or embedded) are prepended by the workflow,
# because hooks only receive these three arguments.
#
# Without env-source the action copies the selected release's .env into the
# candidate, so the incoming code's dotenv parser and configuration are checked
# against exactly that file. Nothing is printed from it.
set -euo pipefail

if [[ $# -ne 3 ]]; then
    echo 'usage: preflight.sh <candidate-path> <php> <stable-path>' >&2
    exit 2
fi
candidate_path=$1
php_bin=$2
stable_path=$3
profile=${VORA_DEPLOY_PROFILE:-}
sign_in=${VORA_DEPLOY_SIGN_IN:-}

[[ "$candidate_path" =~ ^\.deployments/[A-Za-z0-9][A-Za-z0-9._-]*/releases/[A-Za-z0-9][A-Za-z0-9._-]*$ \
    && "$stable_path" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ \
    && "$candidate_path" == ".deployments/$stable_path/releases/"* ]] || {
    echo 'The preflight hook received an unsafe application path.' >&2
    exit 2
}
[[ "$php_bin" =~ ^/[A-Za-z0-9_./-]+$ && "$php_bin" != *..* && -x "$php_bin" ]] || {
    echo 'The preflight hook requires an absolute, executable PHP path.' >&2
    exit 2
}
[[ "$profile" == vora || "$profile" == event ]] || {
    echo 'VORA_DEPLOY_PROFILE must be vora or event.' >&2
    exit 2
}
[[ "$sign_in" == provider || "$sign_in" == embedded ]] || {
    echo 'VORA_DEPLOY_SIGN_IN must be provider or embedded.' >&2
    exit 2
}

candidate="$HOME/$candidate_path"
stable="$HOME/$stable_path"
[[ -f "$candidate/artisan" && -f "$candidate/scripts/preflight-instance.php" ]] || {
    echo 'The uploaded candidate is missing artisan or its preflight script.' >&2
    exit 1
}
[[ -f "$stable/.env" && ! -L "$stable/.env" ]] || {
    echo 'The selected release has no private .env to carry forward.' >&2
    exit 1
}

version=$("$php_bin" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
[[ "$version" == 8.5 ]] || {
    echo "Host CLI PHP is $version, expected 8.5." >&2
    exit 1
}

# The sign-in mode must be this environment's, and APP_PROFILE must match its
# deployment profile. In embedded mode the provider's signing keys must already
# be in place (they usually live outside the application, so no release brings
# them). The script never boots Laravel or connects to a database, and its
# failures quote neither the environment file nor a key path.
"$php_bin" "$candidate/scripts/preflight-instance.php" "$stable" "$profile" "$sign_in"
echo "Host CLI PHP $version; incoming release accepts the selected environment."
