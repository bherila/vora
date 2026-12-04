#!/usr/bin/env bash
set -euo pipefail

deploy_path=$1
candidate_path=$2
php_binary=$3
expected_profile=$4
valid_relative_path() {
  [[ "$1" =~ ^[a-zA-Z0-9_.-]+(/[a-zA-Z0-9_.-]+)*$ && "$1" != . && "$1" != *..* && "$1" != */./* && "$1" != */. ]]
}
valid_relative_path "$deploy_path"
valid_relative_path "$candidate_path"
[[ "$php_binary" =~ ^/[a-zA-Z0-9_./-]+$ && "$php_binary" != *..* ]]
[[ "$candidate_path" == "$deploy_path.release-"* ]]
release_id=${candidate_path#"$deploy_path.release-"}
[[ "$release_id" =~ ^[0-9]+-[0-9]+$ ]]
[[ ! -L "$HOME/$candidate_path" ]]
live=$(cd "$HOME/$deploy_path" && pwd -P)
candidate=$(cd "$HOME/$candidate_path" && pwd -P)
release_home=$(cd "$HOME" && pwd -P)
case "$candidate/" in "$release_home/"*) ;; *) exit 1;; esac
case "$candidate/" in "$live/"*) exit 1;; esac
case "$live/" in "$candidate/"*) exit 1;; esac
[[ -f "$candidate/.vora-release-candidate" && ! -L "$candidate/.vora-release-candidate" ]]
[[ $(cat "$candidate/.vora-release-candidate") == "$release_id" ]]

# Failure must leave the live code, cache, environment and storage untouched.
# The preflight reads the live .env through the candidate's dotenv/config code;
# it never copies secrets into the candidate or boots the live application.
"$php_binary" "$candidate/scripts/preflight-instance.php" "$live" "$expected_profile"
rsync -a --delete --exclude='.env' --exclude='storage' --exclude='.vora-release-candidate' \
  "$candidate/" "$live/"
