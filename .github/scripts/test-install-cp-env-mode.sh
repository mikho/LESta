#!/bin/sh
# Regression test for install-cp.sh's secure_env_file: the .env (APP_KEY, database password) and
# storage/ must not be readable by other local users, however the file was written before.
# Usage: .github/scripts/test-install-cp-env-mode.sh  (from the repo root)
set -eu

REPO=$(pwd)
WORK=$(mktemp -d)
trap 'rm -rf "${WORK}"' EXIT

for fn in restrict_env_mode secure_env_file env_quote set_env_value refuse_checkout_links; do
    awk -v fn="${fn}" '$0 ~ "^" fn "\\(\\) \\{" {p=1} p{print} p&&/^\}/{exit}' "${REPO}/install-cp.sh" >> "${WORK}/fn.sh"
    grep -q "^${fn}() {" "${WORK}/fn.sh" || { echo "FAIL: ${fn} not found in install-cp.sh" >&2; exit 1; }
done

# The frontend build runs "php artisan wayfinder:generate", which starts the application: on a new
# host it failed while APP_KEY was still empty. main must make the key before it builds.
order=$(awk '/^main\(\) \{/{p=1} p && /^    (ensure_app_key|build_frontend)$/{printf "%s ", $1}' "${REPO}/install-cp.sh")
[ "${order}" = "ensure_app_key build_frontend " ] || { echo "FAIL: install-cp.sh must run ensure_app_key before build_frontend (found: ${order})" >&2; exit 1; }

# Run as root, everything root does to .env and storage/ happens while the checkout's top folder is
# root's (lock_checkout), never while the build user can put a link there (scan F10).
order=$(awk '/^main\(\) \{/{p=1} p && /^    (lock_checkout|unlock_checkout|configure_env_file|secure_env_file|give_checkout_to_build_user)$/{printf "%s ", $1} p && /^\}/{exit}' "${REPO}/install-cp.sh")
[ "${order}" = "lock_checkout configure_env_file secure_env_file unlock_checkout give_checkout_to_build_user lock_checkout secure_env_file unlock_checkout " ] || { echo "FAIL: install-cp.sh must lock the checkout around every root step on .env and storage/ (found: ${order})" >&2; exit 1; }

# Composer runs as root for the platform check: never with plugins or scripts from the checkout (scan F34).
grep -q 'composer --no-plugins --no-scripts --no-interaction check-platform-reqs' "${REPO}/install-cp.sh" || { echo "FAIL: install-cp.sh must run check-platform-reqs with --no-plugins --no-scripts --no-interaction" >&2; exit 1; }

cd "${WORK}"
mkdir -p storage/logs
: > .env
: > storage/logs/laravel.log
chmod 0644 .env storage/logs/laravel.log
chmod 0755 storage storage/logs

# shellcheck disable=SC2034
ENV_FILE=".env"
fail_mutation() { echo "FAIL: $*" >&2; exit 1; }

# shellcheck disable=SC1091
. "${WORK}/fn.sh"
secure_env_file

mode() { stat -c '%a' "$1" 2>/dev/null || stat -f '%Lp' "$1"; }

[ "$(mode .env)" = "640" ] || { echo "FAIL: .env mode is $(mode .env), want 640" >&2; exit 1; }
[ "$(mode storage)" = "750" ] || { echo "FAIL: storage mode is $(mode storage), want 750" >&2; exit 1; }
[ "$(mode storage/logs/laravel.log)" = "640" ] || { echo "FAIL: log mode is $(mode storage/logs/laravel.log), want 640" >&2; exit 1; }

# Rewriting a value must never leave the .env readable by others, not even for a moment: the new
# file gets its mode before it replaces the old one.
chmod 0644 .env
set_env_value APP_KEY "base64:secret"
[ "$(mode .env)" = "640" ] || { echo "FAIL: .env mode after set_env_value is $(mode .env), want 640" >&2; exit 1; }
grep -qx 'APP_KEY=base64:secret' .env || { echo "FAIL: set_env_value did not write the value" >&2; exit 1; }

# A value with a space, # or quotes is quoted so the application reads it back whole (audit A-46).
set_env_value DB_PASSWORD "it's a #secret"
grep -qx 'DB_PASSWORD="it'"'"'s a #secret"' .env || { echo "FAIL: set_env_value did not quote the value: $(grep '^DB_PASSWORD=' .env)" >&2; exit 1; }
# shellcheck disable=SC2016 # the value holds a literal $1, which must not expand.
set_env_value DB_PASSWORD 'p@ss word$1'
grep -qx "DB_PASSWORD='p@ss word\$1'" .env || { echo "FAIL: set_env_value did not single-quote the value: $(grep '^DB_PASSWORD=' .env)" >&2; exit 1; }

# A .env.tmp link the build user planted is removed, never written through (scan F10).
: > target
ln -s "${WORK}/target" .env.tmp
set_env_value APP_URL "http://example.test"
[ ! -s target ] || { echo "FAIL: set_env_value wrote through a .env.tmp link" >&2; exit 1; }
[ ! -e .env.tmp ] || { echo "FAIL: set_env_value left .env.tmp behind" >&2; exit 1; }
grep -qx 'APP_URL=http://example.test' .env || { echo "FAIL: set_env_value did not write APP_URL" >&2; exit 1; }

# refuse_checkout_links refuses a link at any name root works on, and a .env with a second hard link.
(refuse_checkout_links) || { echo "FAIL: refuse_checkout_links refused a checkout without links" >&2; exit 1; }
for planted in .env.tmp storage bootstrap/cache; do
    mkdir -p bootstrap
    if [ "${planted}" = "storage" ]; then
        mv storage storage.real
    fi
    ln -s / "${planted}"
    if (refuse_checkout_links) 2>/dev/null; then
        echo "FAIL: refuse_checkout_links accepted a link at ${planted}" >&2
        exit 1
    fi
    rm -f "${planted}"
    if [ "${planted}" = "storage" ]; then
        mv storage.real storage
    fi
done
mv .env env.real
ln -s "${WORK}/env.real" .env
if (refuse_checkout_links) 2>/dev/null; then
    echo "FAIL: refuse_checkout_links accepted a link at .env" >&2
    exit 1
fi
rm -f .env
mv env.real .env
ln .env env.second
if (refuse_checkout_links) 2>/dev/null; then
    echo "FAIL: refuse_checkout_links accepted a .env with a second hard link" >&2
    exit 1
fi
rm -f env.second

echo "ok: .env is 0640, storage/ has no access for others, and no link in the checkout is followed"
