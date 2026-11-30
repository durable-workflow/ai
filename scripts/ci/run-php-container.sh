#!/usr/bin/env bash
set -euo pipefail

command="${0##*/}"
case "$command" in php|composer) ;; *) exit 2 ;; esac
root="${AI_PHP_CI_ROOT:?}"
state="${AI_PHP_CI_STATE:?}"
image="${AI_PHP_CI_IMAGE:?}"
[[ "$image" =~ ^sha256:[0-9a-f]{64}$ && "$PWD" == "$root" ]]

options=(--rm --init --interactive --name "ai-php-ci-$command-$BASHPID"
    --cpus 2 --memory 2g --pids-limit 512 --cap-drop ALL --security-opt no-new-privileges
    --read-only --pull never --user "$(id -u):$(id -g)" --workdir "$root"
    --tmpfs /tmp:rw,nosuid,nodev,size=128m --env "HOME=$state/data/home"
    --mount "type=bind,source=$state/project,target=$root"
    --mount "type=bind,source=$state/data,target=$state/data")
if [[ -n "${GITHUB_ACTION_PATH:-}" ]]; then
    options+=(--mount "type=bind,source=$GITHUB_ACTION_PATH,target=$GITHUB_ACTION_PATH,readonly")
fi

declare -A mounted=()
for variable in SSL_CERT_FILE CURL_CA_BUNDLE GIT_SSL_CAINFO COMPOSER_CAFILE \
    REQUESTS_CA_BUNDLE PIP_CERT SSL_CERT_DIR GIT_SSL_CAPATH COMPOSER_CAPATH; do
    if [[ -n "${!variable:-}" ]]; then
        selected="${!variable}"
        if [[ -z "${mounted[$selected]:-}" ]]; then
            options+=(--mount "type=bind,source=$selected,target=$selected,readonly")
            mounted[$selected]=1
        fi
        options+=(--env "$variable")
    fi
done
for variable in COMPOSER_HOME COMPOSER_CACHE_DIR DW_CI_CA_SHA256 GITHUB_ACTIONS CI TMPDIR TZ; do
    options+=(--env "$variable")
done

arguments=()
for argument in "$@"; do
    if [[ "$argument" == "$state/bin/composer" ]]; then
        argument=/usr/local/bin/composer
    fi
    arguments+=("$argument")
done
exec docker run "${options[@]}" "$image" "$command" "${arguments[@]}"
