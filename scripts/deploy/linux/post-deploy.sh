#!/usr/bin/env bash
# Candidate checks for host-profile linux, run by the shared deployment action
# after migrations and before the candidate is selected:
#   post-deploy.sh <candidate-path> <php> [stable-path]
# VORA_DEPLOY_PROFILE is prepended by the workflow. These are the checks the
# cPanel path runs around its migrations (scripts/deploy-instance-remote.sh).
# In embedded sign-in mode the action has already run the provider's own
# migrations (run-auth-manager-migrations) and proved none is pending, so the
# cutover check reads the same provider schema it does on cPanel.
set -euo pipefail

if [[ $# -lt 2 || $# -gt 3 ]]; then
    echo 'usage: post-deploy.sh <candidate-path> <php> [stable-path]' >&2
    exit 2
fi
candidate_path=$1
php_bin=$2
profile=${VORA_DEPLOY_PROFILE:-}

[[ "$candidate_path" =~ ^\.deployments/[A-Za-z0-9][A-Za-z0-9._-]*/releases/[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || {
    echo 'The post-deploy hook received an unsafe application path.' >&2
    exit 2
}
[[ "$php_bin" =~ ^/[A-Za-z0-9_./-]+$ && "$php_bin" != *..* ]] || {
    echo 'The post-deploy hook requires an absolute PHP path.' >&2
    exit 2
}
[[ "$profile" == vora || "$profile" == event ]] || {
    echo 'VORA_DEPLOY_PROFILE must be vora or event.' >&2
    exit 2
}

cd "$HOME/$candidate_path"
artisan() { "$php_bin" -d memory_limit=2G artisan "$@" --no-interaction; }
artisan ops:instance-profile --expect="$profile"
artisan bherila-auth:provider-identity-cutover check
# Fails when a column the persona models require is missing; /up cannot see that.
artisan schema:assert-persona
