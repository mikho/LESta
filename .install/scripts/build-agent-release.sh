#!/bin/sh
# shellcheck shell=sh
# shellcheck disable=SC3043
#
# .install/scripts/build-agent-release.sh
#
# Turns a built agent binary into an unsigned release in agent/dist, for
# sign-agent-release.sh to sign offline. Run from the repository root:
#
#   .install/scripts/build-agent-release.sh --artifact DIR [--release-keys FILE]
#
# DIR holds what the agent CI job uploads as lesta-agent-release (or the same made by hand on a
# Linux build host):
#   lesta-agent-linux-amd64   the binary
#   VERSION                   what that binary's own "version" command printed
#   COMMIT                    the 40-hex commit it was built from
#
# It refuses unless VERSION, the agentVersion constant in agent/cmd/lesta-agent/main.go and the
# artifact version in .install/services/node-health/manifest.json are the same version, so a
# release can never be named for a version its binary does not report. Then it copies the binary
# to agent/dist/lesta-agent-linux-amd64, records its sha256 in the node-health manifest, writes
# agent/dist/lesta-agent-linux-amd64.manifest (format: agent/internal/release) and removes a
# signature left from an earlier release. --release-keys names the keys nodes pin after installing
# this release (default .install/pins/release-keys); a rotation lists the new key here first.
set -eu

FILE_NAME="lesta-agent-linux-amd64"
DIST_DIR="agent/dist"
MAIN_GO="agent/cmd/lesta-agent/main.go"
HEALTH_MANIFEST=".install/services/node-health/manifest.json"
ARTIFACT=""
RELEASE_KEYS=".install/pins/release-keys"

fail() {
    printf 'build-agent-release: %s\n' "$1" >&2
    exit 1
}

usage() {
    sed -n '3,24p' "$0" | sed 's/^# \{0,1\}//'
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --artifact)
            [ "$#" -ge 2 ] || fail "--artifact requires a directory"
            ARTIFACT="$2"
            shift 2
            ;;
        --release-keys)
            [ "$#" -ge 2 ] || fail "--release-keys requires a file"
            RELEASE_KEYS="$2"
            shift 2
            ;;
        --help | -h)
            usage
            exit 0
            ;;
        *) fail "unknown argument: $1" ;;
    esac
done

[ -n "${ARTIFACT}" ] || fail "--artifact DIR is required"
[ -f "${MAIN_GO}" ] && [ -f "${HEALTH_MANIFEST}" ] || fail "run this from the repository root"

sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | cut -d' ' -f1
    else
        shasum -a 256 "$1" | cut -d' ' -f1
    fi
}

binary="${ARTIFACT}/${FILE_NAME}"
[ -f "${binary}" ] || fail "${binary} is missing"
[ -f "${ARTIFACT}/VERSION" ] || fail "${ARTIFACT}/VERSION is missing"
[ -f "${ARTIFACT}/COMMIT" ] || fail "${ARTIFACT}/COMMIT is missing"

built_version=$(tr -d '\n' < "${ARTIFACT}/VERSION")
commit=$(tr -d '\n' < "${ARTIFACT}/COMMIT")
source_version=$(sed -n 's/^[[:space:]]*agentVersion = "\(.*\)"$/\1/p' "${MAIN_GO}")
manifest_version=$(grep "\"name\": \"${FILE_NAME}\"" "${HEALTH_MANIFEST}" | sed -n 's/.*"version": "\([^"]*\)".*/\1/p')

printf '%s' "${built_version}" | grep -Eq '^(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})$' \
    || fail "the binary reports version '${built_version}', which is not three numbers 0 to 99999 without leading zeros"
[ "${built_version}" = "${source_version}" ] \
    || fail "the binary reports ${built_version} but ${MAIN_GO} says agentVersion = ${source_version}"
[ "${built_version}" = "${manifest_version}" ] \
    || fail "the binary reports ${built_version} but ${HEALTH_MANIFEST} says ${manifest_version}"
printf '%s' "${commit}" | grep -Eq '^[0-9a-f]{40}$' || fail "COMMIT must be 40 lowercase hex digits"

[ -s "${RELEASE_KEYS}" ] || fail "${RELEASE_KEYS} lists no release key; do the key ceremony in the admin guide first"
lines=$(wc -l < "${RELEASE_KEYS}" | tr -d ' ')
[ "${lines}" -ge 1 ] && [ "${lines}" -le 4 ] \
    && [ "$(grep -Ec '^[0-9a-f]{64}$' "${RELEASE_KEYS}")" = "${lines}" ] \
    && [ "$(sort -u "${RELEASE_KEYS}" | wc -l | tr -d ' ')" = "${lines}" ] \
    && [ "$(tail -c 1 "${RELEASE_KEYS}" | od -An -c | tr -d ' ')" = '\n' ] \
    || fail "${RELEASE_KEYS} must hold 1 to 4 distinct lines of 64 lowercase hex digits"
release_keys=$(paste -sd, "${RELEASE_KEYS}")

size=$(wc -c < "${binary}" | tr -d ' ')
[ "${size}" -gt 0 ] && [ "${size}" -le 67108864 ] || fail "the binary must be 1 byte to 64 MiB"
sha256=$(sha256_of "${binary}")

if [ "$(cd "$(dirname "${binary}")" && pwd)/${FILE_NAME}" != "$(pwd)/${DIST_DIR}/${FILE_NAME}" ]; then
    cp "${binary}" "${DIST_DIR}/${FILE_NAME}.tmp"
    chmod 0755 "${DIST_DIR}/${FILE_NAME}.tmp"
    mv -f "${DIST_DIR}/${FILE_NAME}.tmp" "${DIST_DIR}/${FILE_NAME}"
fi

sed -E "/\"name\": \"${FILE_NAME}\"/ s/\"sha256\": \"[0-9a-f]{64}\"/\"sha256\": \"${sha256}\"/" "${HEALTH_MANIFEST}" > "${HEALTH_MANIFEST}.tmp"
mv -f "${HEALTH_MANIFEST}.tmp" "${HEALTH_MANIFEST}"
grep "\"name\": \"${FILE_NAME}\"" "${HEALTH_MANIFEST}" | grep -q "\"sha256\": \"${sha256}\"" \
    || fail "could not record the sha256 in ${HEALTH_MANIFEST}"

manifest="${DIST_DIR}/${FILE_NAME}.manifest"
{
    printf 'lesta-release-v1\n'
    printf 'component=agent\n'
    printf 'version=%s\n' "${built_version}"
    printf 'target=linux-amd64\n'
    printf 'commit=%s\n' "${commit}"
    printf 'file=%s\n' "${FILE_NAME}"
    printf 'size=%s\n' "${size}"
    printf 'sha256=%s\n' "${sha256}"
    printf 'release_keys=%s\n' "${release_keys}"
} > "${manifest}.tmp"
mv -f "${manifest}.tmp" "${manifest}"
rm -f "${DIST_DIR}/${FILE_NAME}.manifest.sig"

printf 'Release %s written to %s (unsigned).\n' "${built_version}" "${manifest}"
printf '  commit  %s\n  size    %s\n  sha256  %s\n' "${commit}" "${size}" "${sha256}"
printf 'Sign it offline with .install/scripts/sign-agent-release.sh --key-volume PATH.\n'
