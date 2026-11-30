#!/usr/bin/env bash
set -euo pipefail
umask 077

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
minor="${1:?Pass a reviewed PHP minor}"
[[ "$#" == 1 ]]
case "$minor" in
    8.2) image='php:8.2.36-cli-bookworm@sha256:0a5ed0098915c11e1db8729b81bdb9a1bf12a998cc5e5b2f9a640afb6104dbe1' ;;
    8.3) image='php:8.3.37-cli-bookworm@sha256:ab657f49471efd8ec265ce14ee20a855e19aee3f3ed3c55910528dab9fa3ffd8' ;;
    8.4) image='php:8.4.28-cli-bookworm@sha256:85da896b3eeb8bcd83fe612e51a529b7d5983a1fab92ef5f63c7ac6e2842fc46' ;;
    *) exit 2 ;;
esac

sdk_commit=30cff2e176aa75418d307bdc1c26fddcc1f6605e
apt_commit=18783be6bef737cc778e4c7282a8797e39daa61a
[[ "$(git -C "$root/.php-build-source" rev-parse HEAD)" == "$sdk_commit" ]]
[[ "$(git -C "$root/.fixed-apt-source" rev-parse HEAD)" == "$apt_commit" ]]

state="$(mktemp -d "${RUNNER_TEMP:?}/ai-php-ci.XXXXXXXX")"
mkdir -p "$state"/{build,project,bin,data/{home,tmp,composer-home/cache}}
# The SDK excludes Docker sources from release archives. Materialize only the build inputs.
mkdir -p "$state/build/docker/"{php-ci,brotli}
for input in docker/php-ci/{Dockerfile,verify-php-trust.php} \
    docker/brotli/{install-vendor.sh,verify-runtime.php,verify-system-brotli.c,version}; do
    git -C "$root/.php-build-source" show "$sdk_commit:$input" > "$state/build/$input"
done
apt="$state/build/.central-apt-source/docker/apt/require-fixed-bookworm-apt.sh"
mkdir -p "$(dirname "$apt")"
git -C "$root/.fixed-apt-source" show "$apt_commit:docker/apt/require-fixed-bookworm-apt.sh" > "$apt"
printf '%s  %s\n' 2a36a2417e8947357ea6f6cbc2f6c53a834f3c069f8013a34d6d861b7123d576 "$apt" | sha256sum --check --strict

tag="ai-php-ci:$minor-${GITHUB_RUN_ID:-local}-${GITHUB_RUN_ATTEMPT:-1}"
docker build --file "$state/build/docker/php-ci/Dockerfile" --build-arg "PHP_IMAGE=$image" --tag "$tag" "$state/build"
runtime="$(docker image inspect "$tag" --format '{{.Id}}')"
[[ "$runtime" =~ ^sha256:[0-9a-f]{64}$ ]]
docker run --rm --init --name "ai-php-ci-probe-$BASHPID" --cap-drop ALL --security-opt no-new-privileges \
    --network none --cpus 1 --memory 512m --pids-limit 64 --pull never --user "$(id -u):$(id -g)" \
    "$runtime" php -r '
        if (PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION !== $argv[1]) { throw new RuntimeException("Unexpected PHP minor"); }
        foreach (["curl", "dom", "mbstring", "pdo_sqlite", "posix", "xmlwriter", "zip"] as $extension) {
            if (!extension_loaded($extension)) { throw new RuntimeException("Missing extension: ".$extension); }
        }
        if (extension_loaded("xdebug") || extension_loaded("pcov")
            || php_ini_loaded_file() !== "/usr/local/etc/php/php.ini") {
            throw new RuntimeException("Expected the production INI without coverage");
        }
        echo "PHP ", PHP_VERSION, PHP_EOL;
    ' "$minor"

# Composer edits the manifest in an isolated copy. Host workflow code stays outside it.
git -C "$root" archive HEAD | tar -x -C "$state/project"
ln -s "$root/scripts/ci/run-php-container.sh" "$state/bin/php"
ln -s "$root/scripts/ci/run-php-container.sh" "$state/bin/composer"
{
    printf 'AI_PHP_CI_IMAGE=%s\nAI_PHP_CI_STATE=%s\nAI_PHP_CI_ROOT=%s\n' "$runtime" "$state" "$root"
    printf 'COMPOSER_HOME=%s\nCOMPOSER_CACHE_DIR=%s\nTMPDIR=%s\n' \
        "$state/data/composer-home" "$state/data/composer-home/cache" "$state/data/tmp"
} >> "${GITHUB_ENV:?}"
printf '%s\n' "$state/bin" >> "${GITHUB_PATH:?}"
