#!/bin/sh
# shellcheck shell=sh
# dash, the /bin/sh of Ubuntu, supports local.
# shellcheck disable=SC3043
#
# .install/scripts/check-applier-units.sh
#
# Compares the root applier units on this node with what this checkout would write: the base unit
# of every instance (lib/applier.sh) and its drop-ins (lib/applier-sandbox.conf). Run as root on a
# node, after the installers:
#
#   check-applier-units.sh
#
# It changes nothing. It prints one line an instance and exits 1 when a unit or a drop-in differs,
# a drop-in is missing, or the node has a drop-in or an instance the manifest does not list. A
# node that differs was installed from another checkout, or was changed by hand: run the
# agent-daemon installer and the service's own installer again.
set -u

SCRIPT_DIR=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
INSTALL_ROOT=$(CDPATH='' cd -- "${SCRIPT_DIR}/.." && pwd)
UNIT_DIR="${LESTA_UNIT_DIR:-/etc/systemd/system}"

[ "$(id -u)" = "0" ] || { printf 'check-applier-units: run as root\n' >&2; exit 2; }

# What lib/applier.sh expects from the installer libraries; here a failure only ends the check.
# shellcheck disable=SC2034 # read by lib/applier.sh
EXIT_MUTATION_FAILURE=2
# shellcheck disable=SC2034
EXIT_VERIFICATION_FAILURE=2
fail_step() {
    printf 'check-applier-units: %s\n' "$4" >&2
    exit 2
}

# shellcheck source=../lib/applier.sh
. "${INSTALL_ROOT}/lib/applier.sh"

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

failures=0

differs() {
    printf '  %s\n' "$1"
    failures=$((failures + 1))
}

found=0

for unit in "${UNIT_DIR}/lesta-applier.service" "${UNIT_DIR}"/lesta-applier-*.service; do
    [ -f "${unit}" ] || continue
    found=1

    name=$(basename "${unit}" .service)
    name=${name#lesta-applier}
    name=${name#-}
    instance="${name:-default}"
    before="${failures}"

    printf '%s (%s)\n' "$(basename "${unit}")" "${instance}"

    if ! grep -Eq "^${instance}[[:space:]]" "${APPLIER_SANDBOX_MANIFEST}"; then
        differs "the manifest lists no instance ${instance}"
        continue
    fi

    # The base unit, written again into the work folder.
    applier_select_instance "${name}"
    APPLIER_UNIT_PATH="${work}/${instance}.service"
    APPLIER_DROPIN_DIR="${work}/${instance}.d"
    # shellcheck disable=SC2034 # read by applier_render_unit
    APPLIER_UNSANDBOXED=0

    if applier_instance_unsandboxed "${instance}"; then
        # shellcheck disable=SC2034
        APPLIER_UNSANDBOXED=1
    fi

    applier_render_unit > "${APPLIER_UNIT_PATH}"
    cmp -s "${APPLIER_UNIT_PATH}" "${unit}" || differs "the unit differs from lib/applier.sh"

    # Its drop-ins: every manifest drop-in whose paths file the node has, written again.
    mkdir -p "${APPLIER_DROPIN_DIR}"

    for dropin in $(awk -v instance="${instance}" '$1 == instance && $3 == "paths" { print $2 }' "${APPLIER_SANDBOX_MANIFEST}"); do
        if [ -f "${unit}.d/${dropin}.conf" ]; then
            applier_apply_sandbox "${dropin}"
        fi
    done

    for expected in "${APPLIER_DROPIN_DIR}"/*.conf; do
        [ -f "${expected}" ] || continue
        file=$(basename "${expected}")

        if [ ! -f "${unit}.d/${file}" ]; then
            differs "drop-in ${file} is missing"
        elif ! cmp -s "${expected}" "${unit}.d/${file}"; then
            differs "drop-in ${file} differs from lib/applier-sandbox.conf"
        fi
    done

    for present in "${unit}.d"/*.conf; do
        [ -f "${present}" ] || continue
        file=$(basename "${present}")
        [ -f "${APPLIER_DROPIN_DIR}/${file}" ] || differs "drop-in ${file} is not in the manifest"
    done

    [ "${failures}" -ne "${before}" ] || printf '  matches\n'
done

if [ "${found}" -eq 0 ]; then
    printf 'check-applier-units: no applier unit in %s\n' "${UNIT_DIR}" >&2
    exit 2
fi

if [ "${failures}" -ne 0 ]; then
    printf 'check-applier-units: %s difference(s)\n' "${failures}" >&2
    exit 1
fi

printf 'check-applier-units: every applier unit matches this checkout\n'
