#!/bin/sh
# shellcheck shell=sh
# dash, the /bin/sh of Ubuntu, supports local.
# shellcheck disable=SC3043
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
# from your passphrase (PBKDF2, SHA-256, 600 000 rounds), under a two-line header that holds an
# HMAC-SHA256 of the encrypted bytes (its key derived the same way with a salt of its own). A file
# changed after it was sealed is refused before anything is decrypted. The archive is piped from
# tar to OpenSSL: the secrets are never written anywhere in the clear, and verify hashes them as
# they come out of the pipe. The passphrase is read from the terminal, or from --passphrase-file,
# and reaches OpenSSL through a pipe, never on a command line or in a file. Keep the passphrase
# apart from the file. Export again after every APP_KEY rotation and every signer key change.
# unpack never writes over the live files: copy back what you need (see the admin guide,
# "Recovering the control plane's secrets"). A file sealed before the header existed still opens,
# with a warning that nothing vouches for it.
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

MAGIC="LESTA-ESCROW-2"
PASSPHRASE=""
BODY=""
PIPE_PID=""

work=$(mktemp -d)
chmod 0700 "${work}"

# The terminal gets its echo back and the work folder goes, however the script ends. A hang-up
# (a dropped ssh session) ends it like an interrupt does.
cleanup() {
    stty echo 2>/dev/null || true
    passphrase_pipe_done
    rm -rf "${work}"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# read_passphrase <confirm>: the passphrase into PASSPHRASE, from --passphrase-file or the terminal
# (twice when <confirm> is 1).
read_passphrase() {
    local second

    if [ -n "${PASSPHRASE}" ]; then
        return 0
    fi

    if [ -n "${PASSPHRASE_FILE}" ]; then
        [ -r "${PASSPHRASE_FILE}" ] || fail "cannot read ${PASSPHRASE_FILE}"
        IFS= read -r PASSPHRASE < "${PASSPHRASE_FILE}" || true
    else
        [ -t 0 ] || fail "no terminal to read the passphrase from; use --passphrase-file"
        printf 'Passphrase: ' >&2
        stty -echo 2>/dev/null || true
        IFS= read -r PASSPHRASE
        stty echo 2>/dev/null || true
        printf '\n' >&2

        if [ "$1" = "1" ]; then
            printf 'Passphrase again: ' >&2
            stty -echo 2>/dev/null || true
            IFS= read -r second
            stty echo 2>/dev/null || true
            printf '\n' >&2
            [ "${PASSPHRASE}" = "${second}" ] || fail "the passphrases differ"
            second=""
        fi
    fi

    [ "${#PASSPHRASE}" -ge 12 ] || fail "use a passphrase of at least 12 characters"
}

# passphrase_pipe: a named pipe that gives the passphrase once to the OpenSSL that opens it
# (-pass file:...). A pipe holds nothing on disk.
passphrase_pipe() {
    rm -f "${work}/pass"
    mkfifo -m 0600 "${work}/pass"
    printf '%s\n' "${PASSPHRASE}" > "${work}/pass" &
    PIPE_PID=$!
}

# passphrase_pipe_done: ends the writer when OpenSSL never opened the pipe, so no process is left
# waiting with the passphrase in its memory.
passphrase_pipe_done() {
    [ -z "${PIPE_PID}" ] || kill "${PIPE_PID}" 2>/dev/null || true
    PIPE_PID=""
}

# hex_to_escapes <hex> <xor>: the bytes of <hex>, each xored with <xor>, as printf octal escapes.
hex_to_escapes() {
    local hex="$1" mask="$2" out="" byte

    while [ -n "${hex}" ]; do
        byte="${hex%"${hex#??}"}"
        hex="${hex#??}"
        out="${out}$(printf '\\%03o' "$((0x${byte} ^ mask))")"
    done

    printf '%s' "${out}"
}

# mac_of <salt-hex> <file>: HMAC-SHA256, in hex, of the magic line followed by the file's bytes. The
# key is PBKDF2 of the passphrase with <salt-hex>. HMAC is built from two plain SHA-256 runs so the
# key is never an argument of a command.
mac_of() {
    local salt="$1" file="$2" key inner zeros="0000000000000000000000000000000000000000000000000000000000000000"

    passphrase_pipe
    # shellcheck disable=SC2086 # the cipher options are separate words
    key=$("${OPENSSL}" enc ${CIPHER_OPTIONS} -S "${salt}" -P -pass "file:${work}/pass" 2>/dev/null | sed -n 's/^key=//p' | tr 'A-F' 'a-f')
    passphrase_pipe_done
    [ "${#key}" = "64" ] || fail "OpenSSL could not derive the key that vouches for the file"

    # shellcheck disable=SC2059 # the escapes are the format
    inner=$({ printf "$(hex_to_escapes "${key}${zeros}" 54)"; printf '%s\n' "${MAGIC}"; cat "${file}"; } | "${OPENSSL}" dgst -sha256 -r | cut -c1-64)
    # shellcheck disable=SC2059
    { printf "$(hex_to_escapes "${key}${zeros}" 92)"; printf "$(hex_to_escapes "${inner}" 0)"; } | "${OPENSSL}" dgst -sha256 -r | cut -c1-64
}

# sealed_body: sets BODY to the path of the encrypted bytes of ${FILE}, after checking the HMAC in
# its header. A file from before the header is its own body.
sealed_body() {
    local salt mac

    [ -f "${FILE}" ] || fail "no file ${FILE}"
    read_passphrase 0

    if [ "$(head -c "${#MAGIC}" "${FILE}")" != "${MAGIC}" ]; then
        printf 'escrow-panel-secrets: %s was sealed by an older version: nothing vouches for it. Export a new one.\n' "${FILE}" >&2
        BODY="${FILE}"

        return 0
    fi

    salt=$(sed -n '2p' "${FILE}" | cut -d' ' -f1)
    mac=$(sed -n '2p' "${FILE}" | cut -d' ' -f2)
    printf '%s %s' "${salt}" "${mac}" | grep -Eq '^[0-9a-f]{16} [0-9a-f]{64}$' || fail "the header of ${FILE} is damaged"

    tail -n +3 "${FILE}" > "${work}/body"
    [ "$(mac_of "${salt}" "${work}/body")" = "${mac}" ] \
        || fail "the file does not match its seal (wrong passphrase, or changed after it was sealed)"

    BODY="${work}/body"
}

# decrypt <body>: the archive on standard output.
decrypt() {
    passphrase_pipe
    # shellcheck disable=SC2086
    "${OPENSSL}" enc -d ${CIPHER_OPTIONS} -in "$1" -pass "file:${work}/pass" 2>/dev/null || true
    passphrase_pipe_done
}

# check_sealed: opens ${FILE} through a pipe and compares every file with the SHA256SUMS in it. No
# secret is written anywhere. Leaves the list in ${work}/SHA256SUMS.sealed.
check_sealed() {
    sealed_body

    decrypt "${BODY}" | tar -xzOf - SHA256SUMS > "${work}/SHA256SUMS.sealed" 2>/dev/null || true
    [ -s "${work}/SHA256SUMS.sealed" ] || fail "the file could not be opened (wrong passphrase, or not an escrow file)"

    # shellcheck disable=SC2016 # tar runs the command; the variables are its own
    decrypt "${BODY}" | tar -xzf - --to-command='printf "%s  %s\n" "$(sha256sum | cut -c1-64)" "${TAR_FILENAME}"' \
        | grep -v '  SHA256SUMS$' | sort > "${work}/SHA256SUMS.seen"

    sort "${work}/SHA256SUMS.sealed" | cmp -s - "${work}/SHA256SUMS.seen" \
        || fail "a file in the archive does not match its checksum"
}

case "${COMMAND}" in
    export)
        [ -n "${OUT}" ] || fail "export needs --out FILE"
        [ ! -e "${OUT}" ] || fail "${OUT} exists; choose a new name"
        [ -f "${repo_root}/.env" ] || fail "${repo_root}/.env is not on this host: a file without APP_KEY recovers nothing"

        present=""
        for path in ${SECRET_PATHS}; do
            if [ -e "/${path}" ]; then
                present="${present} ${path}"
            else
                printf 'escrow-panel-secrets: /%s is not on this host, skipped\n' "${path}" >&2
            fi
        done

        # shellcheck disable=SC2086 # one word per path
        (cd / && find ${present} -type f -exec sha256sum {} +) > "${work}/SHA256SUMS"

        read_passphrase 1
        umask 077

        passphrase_pipe
        # shellcheck disable=SC2086
        tar -czf - -C / ${present} -C "${work}" SHA256SUMS \
            | "${OPENSSL}" enc -e -salt ${CIPHER_OPTIONS} -out "${work}/sealed" -pass "file:${work}/pass" \
            || fail "OpenSSL could not encrypt"
        passphrase_pipe_done

        salt=$("${OPENSSL}" rand -hex 8)
        { printf '%s\n%s %s\n' "${MAGIC}" "${salt}" "$(mac_of "${salt}" "${work}/sealed")"; cat "${work}/sealed"; } > "${OUT}"

        FILE="${OUT}"
        if ! (check_sealed) || ! sort "${work}/SHA256SUMS" | cmp -s - "${work}/SHA256SUMS.seen"; then
            rm -f "${OUT}"
            fail "the sealed file did not open again with every file in it; nothing was kept"
        fi

        printf 'escrow-panel-secrets: sealed %s file(s) into %s and opened it again to check.\n' "$(wc -l < "${work}/SHA256SUMS" | tr -d ' ')" "${OUT}"
        printf 'Move it off this host and keep the passphrase somewhere else.\n'
        ;;
    verify)
        [ -n "${FILE}" ] || fail "verify needs the file"
        check_sealed
        printf 'escrow-panel-secrets: %s opens and every file matches:\n' "${FILE}"
        sed 's/^[0-9a-f]*  /  \//' "${work}/SHA256SUMS.sealed"
        ;;
    unpack)
        [ -n "${FILE}" ] || fail "unpack needs the file"
        [ -n "${TO}" ] || fail "unpack needs --to DIR"
        [ ! -e "${TO}" ] || fail "${TO} exists; unpack goes into a new directory"
        check_sealed
        mkdir -m 0700 "${TO}"
        decrypt "${BODY}" | tar -xzf - -C "${TO}" || fail "the opened file is not a readable archive"
        (cd "${TO}" && sha256sum --quiet -c SHA256SUMS) || fail "a file in the archive does not match its checksum"
        printf 'escrow-panel-secrets: opened into %s (root only). Nothing live was changed.\n' "${TO}"
        ;;
    *)
        usage
        ;;
esac
