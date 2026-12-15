#!/bin/sh
# shellcheck shell=sh
# shellcheck disable=SC3043
#
# .install/scripts/install-signer.sh
#
# Installs the operation signer on the control-plane host: the one process that holds the key
# every operation sent to a node is signed with (agent/cmd/lesta-signer). Run as root from the
# panel's own checkout, after install-cp.sh:
#
#   sudo .install/scripts/install-signer.sh --apply [--panel-user lesta-panel] [--origin https://HOST[:PORT]]
#
# What it does, each step idempotent:
#   - creates the system user lesta-signer and the group lesta-signer-clients, and puts the panel's
#     user (the PHP-FPM pool, the queue worker and the scheduler all run as it) in that group;
#   - installs agent/dist/lesta-signer-linux-amd64 as /usr/local/lib/lesta-signer/lesta-signer
#     after checking it against its .sha256 file;
#   - creates /etc/lesta-signer (0700 lesta-signer) and the first key in it, unless one exists;
#   - takes the panel's origin from APP_URL in the checkout's .env (or --origin): passkeys confirm
#     destructive operations for that host only, and without an https origin none can be signed;
#   - writes, enables and starts lesta-signer.service, then restarts PHP-FPM and the queue worker
#     if they run, so they pick up the new group;
#   - prints the public keys (ID:HEX).
#
# Nodes pin these keys when they enroll; a node enrolled before needs a new enrollment token.
set -eu

SIGNER_USER="lesta-signer"
SIGNER_GROUP="lesta-signer-clients"
SIGNER_BIN_DIR="/usr/local/lib/lesta-signer"
SIGNER_BIN="${SIGNER_BIN_DIR}/lesta-signer"
SIGNER_KEY_DIR="/etc/lesta-signer"
SIGNER_UNIT="/etc/systemd/system/lesta-signer.service"

PANEL_USER=""
ORIGIN=""
APPLY=0

usage() {
    cat <<'USAGE'
Usage: install-signer.sh --apply [--panel-user <user>] [--origin https://HOST[:PORT]]

  --apply         Install or update the operation signer on this control-plane host.
  --panel-user    The user the panel runs as (PHP-FPM, queue worker, scheduler). Default lesta-panel
                  (install-panel-user.sh) when it exists, otherwise www-data.
  --origin        The panel's origin, for passkey confirmations. Default: APP_URL from .env.
USAGE
}

fail() {
    printf 'install-signer.sh: %s\n' "$1" >&2
    exit 1
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --apply) APPLY=1 ;;
        --panel-user)
            [ "$#" -ge 2 ] || fail "--panel-user requires a value"
            PANEL_USER="$2"
            shift
            ;;
        --origin)
            [ "$#" -ge 2 ] || fail "--origin requires a value"
            ORIGIN="$2"
            shift
            ;;
        --help | -h)
            usage
            exit 0
            ;;
        *)
            usage >&2
            exit 10
            ;;
    esac
    shift
done

[ "${APPLY}" = "1" ] || {
    usage >&2
    exit 10
}

[ "$(id -u)" = "0" ] || fail "must run as root"

repo_root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
binary="${repo_root}/agent/dist/lesta-signer-linux-amd64"

[ -f "${binary}" ] || fail "${binary} is missing; run this from the panel's own checkout"
[ -f "${binary}.sha256" ] || fail "${binary}.sha256 is missing"

expected=$(cut -d' ' -f1 "${binary}.sha256")
actual=$(sha256sum "${binary}" | cut -d' ' -f1)
[ "${expected}" = "${actual}" ] || fail "${binary} does not match its sha256 (${actual}, expected ${expected})"

if [ -z "${ORIGIN}" ] && [ -f "${repo_root}/.env" ]; then
    ORIGIN=$(sed -n 's/^APP_URL=//p' "${repo_root}/.env" | tail -n 1 | tr -d "\"'")
fi

# Only scheme, host and port; lower case, and the default port left out as browsers do.
ORIGIN=$(printf '%s' "${ORIGIN}" | tr '[:upper:]' '[:lower:]' | sed -E 's#^(https://[^/?#]+).*$#\1#; s#:443$##')

origin_flag=""
case "${ORIGIN}" in
    https://?*)
        case "${ORIGIN}" in
            *[!a-z0-9.:/-]*) fail "the origin ${ORIGIN} has characters a host name cannot" ;;
        esac
        origin_flag=" --origin ${ORIGIN}"
        ;;
    *)
        printf 'install-signer.sh: WARNING: no https origin (APP_URL in .env, or --origin), so no destructive operation\n' >&2
        printf 'install-signer.sh: (agent upgrade, service removal, opening ssh, key rotation, whole-node restore) can be confirmed\n' >&2
        ;;
esac

if [ -z "${PANEL_USER}" ]; then
    PANEL_USER="www-data"
    ! id -u lesta-panel >/dev/null 2>&1 || PANEL_USER="lesta-panel"
fi

panel_uid=$(id -u "${PANEL_USER}" 2>/dev/null) || fail "the panel user ${PANEL_USER} does not exist"
[ "${panel_uid}" != "0" ] || fail "the panel may not run as root"

getent group "${SIGNER_GROUP}" >/dev/null 2>&1 || groupadd --system "${SIGNER_GROUP}"

if ! id -u "${SIGNER_USER}" >/dev/null 2>&1; then
    useradd --system --gid "${SIGNER_GROUP}" --home-dir /nonexistent --no-create-home --shell /usr/sbin/nologin "${SIGNER_USER}"
fi

usermod -a -G "${SIGNER_GROUP}" "${PANEL_USER}"

install -d -m 0755 -o root -g root "${SIGNER_BIN_DIR}"
install -m 0755 -o root -g root "${binary}" "${SIGNER_BIN}.tmp"
mv -f "${SIGNER_BIN}.tmp" "${SIGNER_BIN}"

install -d -m 0700 -o "${SIGNER_USER}" -g "${SIGNER_GROUP}" "${SIGNER_KEY_DIR}"

if ! ls "${SIGNER_KEY_DIR}"/operation-signing-v*.key >/dev/null 2>&1; then
    runuser -u "${SIGNER_USER}" -- "${SIGNER_BIN}" keygen --key-dir "${SIGNER_KEY_DIR}" >/dev/null
    printf 'install-signer.sh: created the first operation signing key\n'
fi

cat > "${SIGNER_UNIT}.tmp" <<UNIT
[Unit]
Description=LESta operation signer (signs every operation the panel sends to a node)
After=local-fs.target

[Service]
Type=simple
User=${SIGNER_USER}
Group=${SIGNER_GROUP}
ExecStart=${SIGNER_BIN} serve --key-dir ${SIGNER_KEY_DIR} --socket /run/lesta-signer/signer.sock --socket-group ${SIGNER_GROUP} --allow-uid ${panel_uid}${origin_flag}
Restart=on-failure
RestartSec=2
# The socket's directory: the panel's group may enter it, nobody but the signer may write it.
# StateDirectory holds the passkeys that confirm destructive operations; ProtectSystem=strict leaves
# it writable.
RuntimeDirectory=lesta-signer
RuntimeDirectoryMode=0750
StateDirectory=lesta-signer
StateDirectoryMode=0700
UMask=0077

NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
PrivateNetwork=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
RestrictSUIDSGID=yes
RestrictRealtime=yes
RestrictNamespaces=yes
LockPersonality=yes
MemoryDenyWriteExecute=yes
SystemCallArchitectures=native
SystemCallFilter=@system-service
RestrictAddressFamilies=AF_UNIX
CapabilityBoundingSet=
AmbientCapabilities=
# The signer holds one small key and answers one request at a time per connection.
MemoryMax=64M

[Install]
WantedBy=multi-user.target
UNIT
chmod 0644 "${SIGNER_UNIT}.tmp"
mv -f "${SIGNER_UNIT}.tmp" "${SIGNER_UNIT}"

systemctl daemon-reload
systemctl enable lesta-signer.service >/dev/null 2>&1
systemctl restart lesta-signer.service

for _ in 1 2 3 4 5 6 7 8 9 10; do
    [ -S /run/lesta-signer/signer.sock ] && break
    sleep 0.5
done

systemctl is-active --quiet lesta-signer.service || fail "lesta-signer.service is not running; see journalctl -u lesta-signer"
[ -S /run/lesta-signer/signer.sock ] || fail "lesta-signer.service did not create its socket"

# The panel's processes only get the new group when they start again.
for unit in $(systemctl list-units --type=service --state=running --plain --no-legend 'php*-fpm.service' 'lesta-queue*.service' 2>/dev/null | awk '{print $1}'); do
    systemctl restart "${unit}" && printf 'install-signer.sh: restarted %s for the %s group\n' "${unit}" "${SIGNER_GROUP}"
done

printf 'install-signer.sh: lesta-signer is running. Operation keys (ID:HEX):\n'
runuser -u "${SIGNER_USER}" -- "${SIGNER_BIN}" public-keys --key-dir "${SIGNER_KEY_DIR}"
printf 'install-signer.sh: escrow the signer keys with the panel secrets (.install/scripts/escrow-panel-secrets.sh export) and keep the file offline.\n'
