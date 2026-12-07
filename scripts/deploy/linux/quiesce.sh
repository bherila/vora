#!/usr/bin/env bash
# Quiescence hook for host-profile linux:
#   quiesce.sh <candidate-path> <php> <stable-path>
# The shared deployment action has already removed the host's cron gate marker
# and put the selected release in maintenance, so no new scheduler run starts.
# Wait for the scheduler and anything it started (queue:work, media:* commands,
# runInBackground tasks) to exit before the database-risk boundary. A timeout
# fails here, before any migration, and the action restores the selected release.
#
# The account runs only this application, so every Artisan process it owns is
# this application's.
set -euo pipefail

if [[ $# -ne 3 ]]; then
    echo 'usage: quiesce.sh <candidate-path> <php> <stable-path>' >&2
    exit 2
fi
candidate_path=$1
stable_path=$3
timeout_seconds=${VORA_QUIESCE_TIMEOUT_SECONDS:-1800}
poll_seconds=${VORA_QUIESCE_POLL_SECONDS:-5}
pgrep_bin=${VORA_QUIESCE_PGREP_BIN:-pgrep}

[[ "$candidate_path" =~ ^\.deployments/[A-Za-z0-9][A-Za-z0-9._-]*/releases/[A-Za-z0-9][A-Za-z0-9._-]*$ \
    && "$stable_path" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || {
    echo 'The quiescence hook received an unsafe application path.' >&2
    exit 2
}
[[ "$timeout_seconds" =~ ^[1-9][0-9]*$ && "$poll_seconds" =~ ^[1-9][0-9]*$ ]] || {
    echo 'The quiescence timeout and poll interval must be positive whole seconds.' >&2
    exit 2
}

deadline=$((SECONDS + timeout_seconds))
while true; do
    status=0
    # The bracket keeps pgrep from matching its own command line.
    count=$("$pgrep_bin" -c -u "$(id -u)" -f '[a]rtisan') || status=$?
    case $status in
        1)
            echo 'No Artisan process remains; the application is quiescent.'
            exit 0
            ;;
        0) ;;
        *)
            echo 'Could not inspect the account processes.' >&2
            exit 1
            ;;
    esac
    if ((SECONDS >= deadline)); then
        echo "${count} Artisan process(es) still running after ${timeout_seconds}s; refusing to migrate." >&2
        exit 1
    fi
    echo "Waiting for ${count} Artisan process(es) to finish."
    sleep "$poll_seconds"
done
