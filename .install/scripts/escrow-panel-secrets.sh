#!/bin/sh
# shellcheck shell=sh
#
# .install/scripts/escrow-panel-secrets.sh
#
# Seals the control plane's root secrets into one encrypted file you keep offline, and opens it
# again after a loss. Without these secrets every backup is unreadable (a backup's key is encrypted
# with APP_KEY), every node refuses operations (they pin the signer's keys) and passkey sign-in
# breaks (PASSKEYS_USER_HANDLE_SECRET). Run as root on the panel host:
#
#   escrow-panel-secrets.sh export --out FILE      seal the secrets into FILE
#   escrow-panel-secrets.sh verify FILE            open FILE and check every file in it
#   escrow-panel-secrets.sh unpack FILE --to DIR   open FILE into the new directory DIR
#
# The sealed file holds:
#   - the panel's .env (APP_KEY, APP_PREVIOUS_KEYS, the database password,
#     PASSKEYS_USER_HANDLE_SECRET);
#   - /etc/lesta/mariadb-control-plane-app.env;
#   - /etc/lesta-signer (the operation signer's private keys);
#   - /var/lib/lesta-signer (the passkeys that confirm destructive operations).
#
# It is a gzip tar with a SHA256SUMS of its files, encrypted with AES-256-CBC under a key derived
# from your passphrase (PBKDF2, SHA-256, 600 000 rounds). The passphrase is read from the terminal,
# or from --passphrase-file, and reaches OpenSSL on standard input, never on a command line. Keep
# the passphrase apart from the file. Export again after every APP_KEY rotation and every signer
# key change. unpack never writes over the live files: copy back what you need (see the admin
# guide, "Recovering the control plane's secrets").
set -eu

script_dir=$(cd "$(dirname "$0")" && pwd)
repo_root=$(cd "${script_dir}/../.." && pwd)

SECRET_PATHS="${repo_root#/}/.env etc/lesta/mariadb-control-plane-app.env etc/lesta-signer var/lib/lesta-signer"
OPENSSL="${OPENSSL:-openssl}"
CIPHER_OPTIONS="-aes-256-cbc -pbkdf2 -iter 600000 -md sha256"

COMMAND=""
FILE=""
OUT=""
TO=""
PASSPHRASE_FILE=""

fail() {
    printf 'escrow-panel-secrets: %s\n' "$1" >&2
    exit 1
}

usage() {
    sed -n '11,13p' "$0" | sed 's/^# *//'
    exit 2
}

[ "$#" -ge 1 ] || usage
COMMAND="$1"
shift

while [ "$#" -gt 0 ]; do
    case "$1" in
        --out)
            [ "$#" -ge 2 ] || fail "--out requires a path"
            OUT="$2"
            shift 2
            ;;
        --to)
            [ "$#" -ge 2 ] || fail "--to requires a path"
            TO="$2"
            shift 2
            ;;
        --passphrase-file)
            [ "$#" -ge 2 ] || fail "--passphrase-file requires a path"
            PASSPHRASE_FILE="$2"
            shift 2
            ;;
        -h | --help)
            usage
            ;;
        -*)
            fail "unknown option $1"
            ;;
        *)
            [ -z "${FILE}" ] || fail "only one file"
            FILE="$1"
            shift
            ;;
    esac
done

[ "$(id -u)" = "0" ] || fail "run as root: the secrets are readable by root only"
"${OPENSSL}" version >/dev/null 2>&1 || fail "openssl is not installed"

work=$(mktemp -d)
chmod 0700 "${work}"
trap 'rm -rf "${work}"' EXIT INT TERM

# read_passphrase <confirm>: the passphrase into ${work}/passphrase, from --passphrase-file or the
# terminal (twice when <confirm> is 1).
read_passphrase() {
    if [ -n "${PASSPHRASE_FILE}" ]; then
        [ -r "${PASSPHRASE_FILE}" ] || fail "cannot read ${PASSPHRASE_FILE}"
        head -n 1 "${PASSPHRASE_FILE}" > "${work}/passphrase"
    else
        [ -t 0 ] || fail "no terminal to read the passphrase from; use --passphrase-file"
        printf 'Passphrase: ' >&2
        stty -echo 2>/dev/null || true
        read -r first
        stty echo 2>/dev/null || true
        printf '\n' >&2

        if [ "$1" = "1" ]; then
            printf 'Passphrase again: ' >&2
            stty -echo 2>/dev/null || true
            read -r second
            stty echo 2>/dev/null || true
            printf '\n' >&2
            [ "${first}" = "${second}" ] || fail "the passphrases differ"
            second=""
        fi

        printf '%s\n' "${first}" > "${work}/passphrase"
        first=""
    fi

    [ "$(wc -c < "${work}/passphrase")" -ge 13 ] || fail "use a passphrase of at least 12 characters"
}

# open_into <dir>: decrypts ${FILE} into <dir> and checks every file against SHA256SUMS.
open_into() {
    [ -f "${FILE}" ] || fail "no file ${FILE}"
    read_passphrase 0

    # shellcheck disable=SC2086 # the cipher options are separate words
    "${OPENSSL}" enc -d ${CIPHER_OPTIONS} -in "${FILE}" -pass stdin < "${work}/passphrase" > "${work}/escrow.tar.gz" 2>/dev/null \
        || fail "the file could not be opened (wrong passphrase, or not an escrow file)"
    tar -xzf "${work}/escrow.tar.gz" -C "$1" || fail "the opened file is not a readable archive"
    [ -f "$1/SHA256SUMS" ] || fail "the archive has no SHA256SUMS"
    (cd "$1" && sha256sum --quiet -c SHA256SUMS) || fail "a file in the archive does not match its checksum"
}

case "${COMMAND}" in
    export)
        [ -n "${OUT}" ] || fail "export needs --out FILE"
        [ ! -e "${OUT}" ] || fail "${OUT} exists; choose a new name"

        present=""
        for path in ${SECRET_PATHS}; do
            if [ -e "/${path}" ]; then
                present="${present} ${path}"
            else
                printf 'escrow-panel-secrets: /%s is not on this host, skipped\n' "${path}" >&2
            fi
        done
        [ -n "${present}" ] || fail "none of the secrets are on this host"

        # shellcheck disable=SC2086 # one word per path
        (cd / && find ${present} -type f -exec sha256sum {} +) > "${work}/SHA256SUMS"
        # shellcheck disable=SC2086
        tar -czf "${work}/escrow.tar.gz" -C / ${present} -C "${work}" SHA256SUMS

        read_passphrase 1
        umask 077
        # shellcheck disable=SC2086
        "${OPENSSL}" enc -e -salt ${CIPHER_OPTIONS} -in "${work}/escrow.tar.gz" -out "${OUT}" -pass stdin < "${work}/passphrase" \
            || fail "OpenSSL could not encrypt"

        mkdir "${work}/check"
        FILE="${OUT}"
        PASSPHRASE_FILE="${work}/passphrase.keep"
        cp "${work}/passphrase" "${PASSPHRASE_FILE}"
        open_into "${work}/check"

        printf 'escrow-panel-secrets: sealed %s file(s) into %s and opened it again to check.\n' "$(wc -l < "${work}/SHA256SUMS" | tr -d ' ')" "${OUT}"
        printf 'Move it off this host and keep the passphrase somewhere else.\n'
        ;;
    verify)
        [ -n "${FILE}" ] || fail "verify needs the file"
        mkdir "${work}/check"
        open_into "${work}/check"
        printf 'escrow-panel-secrets: %s opens and every file matches:\n' "${FILE}"
        sed 's/^[0-9a-f]*  /  \//' "${work}/check/SHA256SUMS"
        ;;
    unpack)
        [ -n "${FILE}" ] || fail "unpack needs the file"
        [ -n "${TO}" ] || fail "unpack needs --to DIR"
        [ ! -e "${TO}" ] || fail "${TO} exists; unpack goes into a new directory"
        mkdir -m 0700 "${TO}"
        open_into "${TO}"
        printf 'escrow-panel-secrets: opened into %s (root only). Nothing live was changed.\n' "${TO}"
        ;;
    *)
        usage
        ;;
esac
