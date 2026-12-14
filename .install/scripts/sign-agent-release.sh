#!/bin/sh
# shellcheck shell=sh
# shellcheck disable=SC3043
#
# .install/scripts/sign-agent-release.sh
#
# Signs an agent release with the offline release key. Run on the offline signing machine, from a
# copy of the repository (or of agent/dist and .install/pins), with the USB volume that holds the
# encrypted key mounted:
#
#   .install/scripts/sign-agent-release.sh --key-volume PATH [--release DIR] [--key-file NAME]
#
# --release is where build-agent-release.sh wrote the release (default agent/dist); --key-file is
# the key's name on the volume (default lesta-release-key.pem). Needs OpenSSL 3 or newer; set OPENSSL to its
# path where openssl is another version (macOS: /opt/homebrew/opt/openssl@3/bin/openssl).
#
# It checks the manifest against the binary next to it (size and sha256), prints version, commit
# and sha256 for you to compare with the CI run, asks before signing, reads the key's passphrase
# from the terminal and gives it to OpenSSL on standard input (never on a command line), writes
# lesta-agent-linux-amd64.manifest.sig (the raw 64-byte Ed25519 signature over the exact manifest
# bytes) and verifies it.
set -eu

FILE_NAME="lesta-agent-linux-amd64"
RELEASE_DIR="agent/dist"
KEY_VOLUME=""
KEY_FILE="lesta-release-key.pem"
OPENSSL="${OPENSSL:-openssl}"

fail() {
    printf 'sign-agent-release: %s\n' "$1" >&2
    exit 1
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --key-volume)
            [ "$#" -ge 2 ] || fail "--key-volume requires a path"
            KEY_VOLUME="$2"
            shift 2
            ;;
        --release)
            [ "$#" -ge 2 ] || fail "--release requires a directory"
            RELEASE_DIR="$2"
            shift 2
            ;;
        --key-file)
            [ "$#" -ge 2 ] || fail "--key-file requires a name"
            KEY_FILE="$2"
            shift 2
            ;;
        --help | -h)
            sed -n '3,21p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *) fail "unknown argument: $1" ;;
    esac
done

[ -n "${KEY_VOLUME}" ] || fail "--key-volume PATH is required"
key="${KEY_VOLUME}/${KEY_FILE}"
binary="${RELEASE_DIR}/${FILE_NAME}"
manifest="${RELEASE_DIR}/${FILE_NAME}.manifest"
signature="${RELEASE_DIR}/${FILE_NAME}.manifest.sig"

[ -f "${key}" ] || fail "${key} is missing"
[ -f "${binary}" ] || fail "${binary} is missing"
[ -f "${manifest}" ] || fail "${manifest} is missing; run build-agent-release.sh first"
"${OPENSSL}" version 2>/dev/null | grep -Eq '^OpenSSL ([3-9]|[1-9][0-9])\.' || fail "${OPENSSL} is not OpenSSL 3 or newer; set OPENSSL to its path"

sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | cut -d' ' -f1
    else
        shasum -a 256 "$1" | cut -d' ' -f1
    fi
}

field() {
    sed -n "s/^$1=//p" "${manifest}"
}

[ "$(head -n 1 "${manifest}")" = "lesta-release-v1" ] || fail "${manifest} is not a lesta-release-v1 manifest"
[ "$(wc -l < "${manifest}" | tr -d ' ')" = "9" ] || fail "${manifest} must have exactly 9 lines"
! grep -q "$(printf '\r')" "${manifest}" || fail "${manifest} contains a carriage return"
[ "$(field file)" = "${FILE_NAME}" ] || fail "the manifest names another file"
[ "$(field size)" = "$(wc -c < "${binary}" | tr -d ' ')" ] || fail "the binary is not the size the manifest says"
[ "$(field sha256)" = "$(sha256_of "${binary}")" ] || fail "the binary's sha256 is not the one the manifest says"

printf 'Release to sign:\n'
printf '  version       %s\n' "$(field version)"
printf '  commit        %s\n' "$(field commit)"
printf '  sha256        %s\n' "$(field sha256)"
printf '  release_keys  %s\n' "$(field release_keys)"
printf 'Compare version, commit and sha256 with the CI run before you go on.\n'
printf 'Sign it? [y/N] '
read -r answer
[ "${answer}" = "y" ] || fail "not signed"

printf 'Passphrase for %s: ' "${key}"
stty -echo 2>/dev/null || true
read -r passphrase
stty echo 2>/dev/null || true
printf '\n'

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT

printf '%s\n' "${passphrase}" | "${OPENSSL}" pkeyutl -sign -rawin -inkey "${key}" -passin stdin -in "${manifest}" -out "${work}/sig" \
    || fail "OpenSSL could not sign (wrong passphrase?)"
printf '%s\n' "${passphrase}" | "${OPENSSL}" pkey -in "${key}" -passin stdin -pubout -out "${work}/public.pem" \
    || fail "OpenSSL could not read the public key"
passphrase=""

[ "$(wc -c < "${work}/sig" | tr -d ' ')" = "64" ] || fail "the signature is not 64 bytes"
"${OPENSSL}" pkeyutl -verify -rawin -pubin -inkey "${work}/public.pem" -in "${manifest}" -sigfile "${work}/sig" >/dev/null \
    || fail "the signature does not verify"

public_hex=$("${OPENSSL}" pkey -pubin -in "${work}/public.pem" -outform DER | tail -c 32 | od -An -tx1 | tr -d ' \n')
if [ -f .install/pins/release-keys ] && ! grep -qx "${public_hex}" .install/pins/release-keys; then
    printf 'Warning: the key %s is not in .install/pins/release-keys, so nodes installed from this checkout do not pin it.\n' "${public_hex}" >&2
fi

mv -f "${work}/sig" "${signature}"
printf 'Signed with %s: %s\n' "${public_hex}" "${signature}"
