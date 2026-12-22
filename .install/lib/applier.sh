# shellcheck shell=sh
# shellcheck disable=SC3043
#
# .install/lib/applier.sh
#
# The root applier: the one process that renders and applies node configuration for the
# unprivileged lesta-agent-daemon (see agent/internal/applier and the vault's "Privileged Applier
# Split Plan"). A leaf installer whose capability has moved behind the applier calls, in order:
#
#   applier_install_unit                      once per node; idempotent
#   applier_apply_sandbox <capability>        the drop-ins lib/applier-sandbox.conf lists for it:
#                                             writable paths, Linux capabilities, system call
#                                             groups, socket families, setuid and setgid bits
#   applier_start                             enable and (re)start the unit
#
# What an instance may do is written in lib/applier-sandbox.conf and nowhere else; the
# applier_allow_* functions below are what applier_apply_sandbox calls, not for installers.
#
# and, after swapping in a new agent binary, agent_install_binary (lib/agent.sh) restarts every installed instance before any self-test, so
# the self-test runs against the new applier.
#
# The unit is sandboxed: it can write only the paths the capabilities that moved behind it name
# (one drop-in each), has no network beyond what the tools it runs need, and keeps only the
# capabilities it uses.

# The applier runs as one or more instances, each its own process with its own sandbox and socket
# (see agent/cmd/lesta-agent/applier.go). The default instance applies the capabilities that write
# configuration files; "identity" applies the one that edits the account database, whose sandbox
# must be able to write /etc. applier_select_instance chooses which one the functions below act on.

# applier_select_instance [name]: no name selects the default instance.
applier_select_instance() {
    if [ -z "${1:-}" ]; then
        APPLIER_UNIT_NAME="lesta-applier"
        APPLIER_EXEC_ARGS="applier"
        APPLIER_SOCKET="/run/lesta/applier.sock"
        APPLIER_STATE_NAME="default"
    else
        APPLIER_UNIT_NAME="lesta-applier-$1"
        APPLIER_EXEC_ARGS="applier $1"
        APPLIER_SOCKET="/run/lesta/applier-$1.sock"
        APPLIER_STATE_NAME="$1"
    fi

    APPLIER_UNIT_PATH="/etc/systemd/system/${APPLIER_UNIT_NAME}.service"
    APPLIER_DROPIN_DIR="/etc/systemd/system/${APPLIER_UNIT_NAME}.service.d"
}

applier_select_instance ""

# applier_render_unit: the selected instance's base unit on standard output. Changes nothing, so
# check-applier-units.sh can compare a node's unit with it.
applier_render_unit() {
        printf '[Unit]\nDescription=LESta privileged applier %s (applies node configuration for the agent daemon)\n' "${APPLIER_UNIT_NAME}"
        printf 'After=local-fs.target\nBefore=lesta-agent-daemon.service\n\n'
        printf '[Service]\nType=simple\n'
        cat <<'UNIT'
# No User=: a system service runs as root by default, and an explicit User=root makes systemd drop
# CAP_SETUID from the process even when the capability bounding set lists it, which breaks Exim
# (it changes user even for a configuration check).
UNIT
        printf 'ExecStart=/var/lib/lesta/agent/bin/lesta-agent %s\n' "${APPLIER_EXEC_ARGS}"
        cat <<'UNIT'
Restart=on-failure
RestartSec=2
# The instances share /run/lesta; one stopping must not remove the other's socket.
RuntimeDirectory=lesta
RuntimeDirectoryMode=0755
RuntimeDirectoryPreserve=yes
UMask=0022
UNIT
        # The instance's record of the signed operation IDs it ran (agent replayStorePath), writable
        # whatever the sandbox below allows.
        printf 'StateDirectory=lesta/applier/%s\nStateDirectoryMode=0700\n' "${APPLIER_STATE_NAME}"
        if [ "${APPLIER_UNSANDBOXED:-0}" = "1" ]; then
            cat <<'UNIT'

# No file-system sandbox: this instance only removes a LESta service (node.service-uninstall.v1),
# which purges packages and deletes configuration anywhere on the system. It can do nothing else.
ProtectHome=yes
PrivateTmp=yes

[Install]
WantedBy=multi-user.target
UNIT
        else
            cat <<'UNIT'

# Sandbox. ReadWritePaths is extended per capability by a drop-in (applier_allow_paths).
# Whatever a drop-in allows, these stay read-only (the more specific path wins): the agent binary,
# which every instance and the unsandboxed maintenance instance run as root, and the units and
# sudo rules that decide what runs as root. That closes the direct way out: an instance cannot
# rewrite its own unit, another unit or the binary to run unsandboxed on the next restart. It does
# not close the indirect ones: an instance still writes the configuration of services whose
# master runs as root (nginx, Apache, Exim, Dovecot, PHP-FPM), where a directive can have that
# service run a program or write a file as root at its next reload, and the identity instance
# writes the account database itself. What keeps those out is what the agent renders (its
# templates and the checks on their input), not this sandbox. /var/lib/lesta/agent (the binary,
# the upgrade marker and its confirmation) and /var/lib/lesta/applier (every instance's replay
# record and receipts) stay read-only too: an instance writes only its own StateDirectory below,
# which systemd keeps writable as the more specific path.
ReadOnlyPaths=-/var/lib/lesta/agent -/var/lib/lesta/applier -/etc/systemd -/etc/sudoers -/etc/sudoers.d -/etc/lesta/installer-root
# No way to systemd. Root that can reach the system bus or systemd's own sockets can have a unit
# started with no sandbox at all, and then this sandbox stops accidents but no attacker. The bus is
# hidden, and of /run/systemd only the journal and the resolver's files are left (a list of what
# stays, so a socket a later systemd adds is hidden too). What a capability needs of systemd, a
# reload or a restart of a named service, it asks of lesta-service-helper (applier_service_helper_unit).
InaccessiblePaths=-/run/dbus
TemporaryFileSystem=/run/systemd:ro
BindReadOnlyPaths=-/run/systemd/journal -/run/systemd/resolve
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
RestrictSUIDSGID=yes
RestrictRealtime=yes
RestrictNamespaces=yes
LockPersonality=yes
SystemCallArchitectures=native
SystemCallFilter=@system-service
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6
CapabilityBoundingSet=CAP_CHOWN CAP_FOWNER CAP_DAC_OVERRIDE CAP_DAC_READ_SEARCH CAP_KILL

[Install]
WantedBy=multi-user.target
UNIT
        fi
}

applier_install_unit() {
    # An earlier version listed the capabilities the daemon handed to the applier; every capability an
    # instance hosts is applied there now, so the list is gone.
    rm -f /etc/lesta/applier-capabilities

    applier_render_unit > "${APPLIER_UNIT_PATH}.tmp"
    chmod 0644 "${APPLIER_UNIT_PATH}.tmp"
    chown root:root "${APPLIER_UNIT_PATH}.tmp"
    mv -f "${APPLIER_UNIT_PATH}.tmp" "${APPLIER_UNIT_PATH}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${APPLIER_UNIT_PATH}" "failed to write the applier unit"
}

# applier_allow_paths <capability> <path>…
# Lets the applier write the given paths while it applies <capability>.
applier_allow_paths() {
    local capability="$1"

    shift

    install -d -m 0755 -o root -g root "${APPLIER_DROPIN_DIR}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${APPLIER_DROPIN_DIR}" "failed to create the applier drop-in directory"

    # Each path is prefixed with "-", which systemd reads as "ignore it if it does not exist". Without
    # it a path that is gone (a package purged, a directory removed) stops the whole applier with
    # 226/NAMESPACE, and with it every capability that runs there.
    local paths=""
    local path

    for path in "$@"; do
        paths="${paths} -${path}"
    done

    printf '[Service]\nReadWritePaths=%s\n' "${paths# }" > "${APPLIER_DROPIN_DIR}/${capability}.conf.tmp"
    chmod 0644 "${APPLIER_DROPIN_DIR}/${capability}.conf.tmp"
    chown root:root "${APPLIER_DROPIN_DIR}/${capability}.conf.tmp"
    mv -f "${APPLIER_DROPIN_DIR}/${capability}.conf.tmp" "${APPLIER_DROPIN_DIR}/${capability}.conf" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${APPLIER_DROPIN_DIR}/${capability}.conf" "failed to write the applier drop-in for ${capability}"
}

# applier_protect_paths <capability> <path>…
# Keeps the given paths read-only while the applier applies <capability>, inside a directory
# applier_allow_paths made writable (identity needs /etc for useradd, but never /etc/cron.d).
applier_protect_paths() {
    local capability="$1"

    shift

    install -d -m 0755 -o root -g root "${APPLIER_DROPIN_DIR}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${APPLIER_DROPIN_DIR}" "failed to create the applier drop-in directory"

    local paths=""
    local path

    for path in "$@"; do
        paths="${paths} -${path}"
    done

    printf '[Service]\nReadOnlyPaths=%s\n' "${paths# }" > "${APPLIER_DROPIN_DIR}/${capability}-protected.conf.tmp"
    chmod 0644 "${APPLIER_DROPIN_DIR}/${capability}-protected.conf.tmp"
    chown root:root "${APPLIER_DROPIN_DIR}/${capability}-protected.conf.tmp"
    mv -f "${APPLIER_DROPIN_DIR}/${capability}-protected.conf.tmp" "${APPLIER_DROPIN_DIR}/${capability}-protected.conf" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${APPLIER_DROPIN_DIR}/${capability}-protected.conf" "failed to write the applier drop-in for ${capability}"
}

# applier_allow_capabilities <capability> <linux capability>…
# Adds Linux capabilities to what the applier keeps while it applies <capability> (the unit starts
# with a small set). nginx -t binds the listening ports, so nginx needs CAP_NET_BIND_SERVICE.
applier_allow_capabilities() {
    local capability="$1"

    shift

    install -d -m 0755 -o root -g root "${APPLIER_DROPIN_DIR}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${APPLIER_DROPIN_DIR}" "failed to create the applier drop-in directory"

    printf '[Service]\nCapabilityBoundingSet=%s\n' "$*" > "${APPLIER_DROPIN_DIR}/${capability}-capabilities.conf.tmp"
    chmod 0644 "${APPLIER_DROPIN_DIR}/${capability}-capabilities.conf.tmp"
    chown root:root "${APPLIER_DROPIN_DIR}/${capability}-capabilities.conf.tmp"
    mv -f "${APPLIER_DROPIN_DIR}/${capability}-capabilities.conf.tmp" "${APPLIER_DROPIN_DIR}/${capability}-capabilities.conf" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${APPLIER_DROPIN_DIR}/${capability}-capabilities.conf" "failed to write the applier capabilities drop-in for ${capability}"
}

# applier_allow_address_families <capability> <AF_…>…
# Adds socket address families to what the applier may open while it applies <capability> (the unit
# starts with AF_UNIX AF_INET AF_INET6). nft talks to the kernel over netlink, so the tenant database
# needs AF_NETLINK to load the remote access sets.
applier_allow_address_families() {
    local capability="$1"

    shift

    install -d -m 0755 -o root -g root "${APPLIER_DROPIN_DIR}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${APPLIER_DROPIN_DIR}" "failed to create the applier drop-in directory"

    printf '[Service]\nRestrictAddressFamilies=%s\n' "$*" > "${APPLIER_DROPIN_DIR}/${capability}-families.conf.tmp"
    chmod 0644 "${APPLIER_DROPIN_DIR}/${capability}-families.conf.tmp"
    chown root:root "${APPLIER_DROPIN_DIR}/${capability}-families.conf.tmp"
    mv -f "${APPLIER_DROPIN_DIR}/${capability}-families.conf.tmp" "${APPLIER_DROPIN_DIR}/${capability}-families.conf" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${APPLIER_DROPIN_DIR}/${capability}-families.conf" "failed to write the applier address family drop-in for ${capability}"
}

# applier_allow_syscalls <capability> <syscall group>…
# Adds system call groups to the applier's filter while it applies <capability> (the unit starts
# with @system-service, which leaves out the privileged calls: setuid, setgid and the like). Exim
# drops to its own user even for a configuration check, so mail needs @privileged.
applier_allow_syscalls() {
    local capability="$1"

    shift

    install -d -m 0755 -o root -g root "${APPLIER_DROPIN_DIR}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${APPLIER_DROPIN_DIR}" "failed to create the applier drop-in directory"

    printf '[Service]\nSystemCallFilter=%s\n' "$*" > "${APPLIER_DROPIN_DIR}/${capability}-syscalls.conf.tmp"
    chmod 0644 "${APPLIER_DROPIN_DIR}/${capability}-syscalls.conf.tmp"
    chown root:root "${APPLIER_DROPIN_DIR}/${capability}-syscalls.conf.tmp"
    mv -f "${APPLIER_DROPIN_DIR}/${capability}-syscalls.conf.tmp" "${APPLIER_DROPIN_DIR}/${capability}-syscalls.conf" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${APPLIER_DROPIN_DIR}/${capability}-syscalls.conf" "failed to write the applier system call drop-in for ${capability}"
}

# applier_allow_setid_modes <capability>
# Lets the applier set the setuid and setgid bits while it applies <capability> (the unit starts with
# RestrictSUIDSGID=yes, which makes chmod with those bits fail with "operation not permitted" even for
# root). Cron's per-account directories are setgid 2750 on purpose, and a restore gives back the modes
# that a backup recorded.
applier_allow_setid_modes() {
    local capability="$1"

    install -d -m 0755 -o root -g root "${APPLIER_DROPIN_DIR}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${APPLIER_DROPIN_DIR}" "failed to create the applier drop-in directory"

    printf '[Service]\nRestrictSUIDSGID=no\n' > "${APPLIER_DROPIN_DIR}/${capability}-setid.conf.tmp"
    chmod 0644 "${APPLIER_DROPIN_DIR}/${capability}-setid.conf.tmp"
    chown root:root "${APPLIER_DROPIN_DIR}/${capability}-setid.conf.tmp"
    mv -f "${APPLIER_DROPIN_DIR}/${capability}-setid.conf.tmp" "${APPLIER_DROPIN_DIR}/${capability}-setid.conf" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${APPLIER_DROPIN_DIR}/${capability}-setid.conf" "failed to write the applier setid drop-in for ${capability}"
}

# applier_deny_ip_network <drop-in>
# Takes IP networking away from the instance (IPAddressDeny=any); unix sockets stay. For an instance
# whose capabilities never open a network connection, so that root code there cannot reach the
# network if it is ever turned (audit A-35).
applier_deny_ip_network() {
    local capability="$1"

    install -d -m 0755 -o root -g root "${APPLIER_DROPIN_DIR}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${APPLIER_DROPIN_DIR}" "failed to create the applier drop-in directory"

    printf '[Service]\nIPAddressDeny=any\n' > "${APPLIER_DROPIN_DIR}/${capability}-network.conf.tmp"
    chmod 0644 "${APPLIER_DROPIN_DIR}/${capability}-network.conf.tmp"
    chown root:root "${APPLIER_DROPIN_DIR}/${capability}-network.conf.tmp"
    mv -f "${APPLIER_DROPIN_DIR}/${capability}-network.conf.tmp" "${APPLIER_DROPIN_DIR}/${capability}-network.conf" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${APPLIER_DROPIN_DIR}/${capability}-network.conf" "failed to write the applier network drop-in for ${capability}"
}

# The one list of what each instance may do beyond the base unit (see the file's own header).
APPLIER_SANDBOX_MANIFEST="${APPLIER_SANDBOX_MANIFEST:-${INSTALL_ROOT:-}/lib/applier-sandbox.conf}"

# applier_instance_unsandboxed <instance>: true when the manifest marks it unsandboxed.
applier_instance_unsandboxed() {
    grep -Eq "^${1}[[:space:]]+[^[:space:]]+[[:space:]]+unsandboxed[[:space:]]*\$" "${APPLIER_SANDBOX_MANIFEST}"
}

# applier_apply_sandbox <drop-in>
# Writes the drop-ins the manifest lists for <drop-in> in the selected instance. An installer calls
# this in place of applier_allow_* with paths of its own, so a node's sandbox and the manifest
# cannot drift apart.
applier_apply_sandbox() {
    local dropin="$1" found=0 instance name setting values

    [ -r "${APPLIER_SANDBOX_MANIFEST}" ] \
        || fail_step "${EXIT_VERIFICATION_FAILURE}" applier_manifest_missing "${APPLIER_SANDBOX_MANIFEST}" "the applier sandbox manifest is not readable"

    while read -r instance name setting values; do
        if [ "${instance}" != "${APPLIER_STATE_NAME}" ] || [ "${name}" != "${dropin}" ]; then
            continue
        fi

        found=1

        # shellcheck disable=SC2086 # one word per value
        case "${setting}" in
            paths) applier_allow_paths "${dropin}" ${values} ;;
            protect) applier_protect_paths "${dropin}" ${values} ;;
            capabilities) applier_allow_capabilities "${dropin}" ${values} ;;
            syscalls) applier_allow_syscalls "${dropin}" ${values} ;;
            families) applier_allow_address_families "${dropin}" ${values} ;;
            setid) applier_allow_setid_modes "${dropin}" ;;
            nonetwork) applier_deny_ip_network "${dropin}" ;;
            unsandboxed) ;;
            *) fail_step "${EXIT_VERIFICATION_FAILURE}" applier_manifest_invalid "${APPLIER_SANDBOX_MANIFEST}" "unknown setting ${setting} for ${instance} ${dropin}" ;;
        esac
    done <<MANIFEST
$(grep -Ev '^[[:space:]]*(#|$)' "${APPLIER_SANDBOX_MANIFEST}")
MANIFEST

    [ "${found}" -eq 1 ] \
        || fail_step "${EXIT_VERIFICATION_FAILURE}" applier_manifest_invalid "${APPLIER_SANDBOX_MANIFEST}" "the manifest has no line for instance ${APPLIER_STATE_NAME}, drop-in ${dropin}"
}

SERVICE_HELPER_UNIT_NAME="lesta-service-helper"
SERVICE_HELPER_UNIT_PATH="/etc/systemd/system/${SERVICE_HELPER_UNIT_NAME}.service"
SERVICE_HELPER_SOCKET="/run/lesta/service-helper.sock"

# applier_service_helper_unit: the service helper's unit on standard output. The helper is the one
# process the sandboxed appliers ask to reload, restart, start or stop a service, from a fixed list
# (agent/internal/servicehelper); it talks to systemd, so it is the one LESta unit beside the
# maintenance applier that can. It writes nothing but its socket, keeps no Linux capability and
# opens no network socket.
applier_service_helper_unit() {
    cat <<'UNIT'
[Unit]
Description=LESta service helper (reloads and restarts named services for the sandboxed appliers)
After=local-fs.target
Before=lesta-applier.service lesta-applier-identity.service lesta-applier-tenant.service lesta-applier-backup.service

[Service]
Type=simple
ExecStart=/var/lib/lesta/agent/bin/lesta-agent service-helper
Restart=on-failure
RestartSec=2
# Shared with the applier instances; one stopping must not remove the others' sockets.
RuntimeDirectory=lesta
RuntimeDirectoryMode=0755
RuntimeDirectoryPreserve=yes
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
RestrictSUIDSGID=yes
RestrictRealtime=yes
RestrictNamespaces=yes
LockPersonality=yes
MemoryDenyWriteExecute=yes
SystemCallArchitectures=native
SystemCallFilter=@system-service
RestrictAddressFamilies=AF_UNIX
CapabilityBoundingSet=

[Install]
WantedBy=multi-user.target
UNIT
}

# applier_ensure_service_helper: writes the helper's unit when it is missing or differs, and makes
# sure it runs and listens. Called before any applier instance starts, so a sandboxed instance
# never runs without the one thing that reloads services for it.
applier_ensure_service_helper() {
    local waited=0 changed=0

    applier_service_helper_unit > "${SERVICE_HELPER_UNIT_PATH}.tmp"

    if [ -f "${SERVICE_HELPER_UNIT_PATH}" ] && cmp -s "${SERVICE_HELPER_UNIT_PATH}.tmp" "${SERVICE_HELPER_UNIT_PATH}"; then
        rm -f "${SERVICE_HELPER_UNIT_PATH}.tmp"
    else
        chmod 0644 "${SERVICE_HELPER_UNIT_PATH}.tmp"
        chown root:root "${SERVICE_HELPER_UNIT_PATH}.tmp"
        mv -f "${SERVICE_HELPER_UNIT_PATH}.tmp" "${SERVICE_HELPER_UNIT_PATH}" \
            || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${SERVICE_HELPER_UNIT_PATH}" "failed to write the service helper unit"
        changed=1
        systemctl_daemon_reload_retry >/dev/null || agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" systemctl_failed "" "systemctl daemon-reload failed"
    fi

    if [ "${changed}" -eq 1 ] || ! systemctl is-active "${SERVICE_HELPER_UNIT_NAME}" >/dev/null 2>&1 || [ ! -S "${SERVICE_HELPER_SOCKET}" ]; then
        systemctl reset-failed "${SERVICE_HELPER_UNIT_NAME}" >/dev/null 2>&1 || true
        systemctl enable "${SERVICE_HELPER_UNIT_NAME}" >/dev/null 2>&1 || agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" systemctl_enable_failed "${SERVICE_HELPER_UNIT_PATH}" "systemctl enable ${SERVICE_HELPER_UNIT_NAME} failed"
        systemctl restart "${SERVICE_HELPER_UNIT_NAME}" || agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" service_helper_start_failed "${SERVICE_HELPER_UNIT_PATH}" "systemctl restart ${SERVICE_HELPER_UNIT_NAME} failed with the agent binary just installed"
    fi

    while [ ! -S "${SERVICE_HELPER_SOCKET}" ]; do
        waited=$((waited + 1))

        if [ "${waited}" -gt 50 ]; then
            agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" service_helper_socket_missing "${SERVICE_HELPER_SOCKET}" "the service helper started but its socket did not appear within five seconds"
        fi

        sleep 0.1
    done
}

# applier_start enables the unit and restarts it so it runs the binary and drop-ins now on disk.
applier_start() {
    applier_ensure_service_helper

    # A failure here is a failed health check of the agent binary just installed (the applier is
    # that binary), so it rolls the binary back like a failed self-test does.
    systemctl_daemon_reload_retry >/dev/null || agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" systemctl_failed "" "systemctl daemon-reload failed"
    # A unit restarted by several installers in quick succession can hit systemd's start rate limit
    # ("start of the service was attempted too often"); this clears the counter.
    systemctl reset-failed "${APPLIER_UNIT_NAME}" >/dev/null 2>&1 || true
    systemctl enable "${APPLIER_UNIT_NAME}" >/dev/null 2>&1 || agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" systemctl_enable_failed "${APPLIER_UNIT_PATH}" "systemctl enable ${APPLIER_UNIT_NAME} failed"
    systemctl restart "${APPLIER_UNIT_NAME}" || agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" applier_start_failed "${APPLIER_UNIT_PATH}" "systemctl restart ${APPLIER_UNIT_NAME} failed with the agent binary just installed"

    local waited=0

    while [ ! -S "${APPLIER_SOCKET}" ]; do
        waited=$((waited + 1))

        if [ "${waited}" -gt 50 ]; then
            agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" applier_socket_missing "${APPLIER_SOCKET}" "the applier started but its socket did not appear within five seconds"
        fi

        sleep 0.1
    done
}

# applier_refresh_units [skip…]: writes the base unit of every applier instance this node has again
# and restarts it, keeping its drop-ins. An instance set up by another installer (the default one,
# backup) gets a change to the sandbox above only when its unit is written again, so the agent-daemon
# installer, the one the upgrade steps name, calls this. The instances named are left alone (the
# caller has just written them).
applier_refresh_units() {
    local unit
    local name

    for unit in /etc/systemd/system/lesta-applier.service /etc/systemd/system/lesta-applier-*.service; do
        [ -f "${unit}" ] || continue

        name=$(basename "${unit}" .service)
        name=${name#lesta-applier}
        name=${name#-}

        case " $* " in
            *" ${name:-default} "*) continue ;;
        esac

        applier_select_instance "${name}"

        if applier_instance_unsandboxed "${name:-default}"; then
            APPLIER_UNSANDBOXED=1
        fi

        applier_install_unit
        APPLIER_UNSANDBOXED=0
        applier_start
        add_change "${AGENT_DAEMON_CAPABILITY:-agent.daemon.v1}" installed "${APPLIER_UNIT_PATH}" "applier instance ${name:-default} refreshed and restarted"
    done

    applier_select_instance ""
}

# applier_setup_maintenance_instance installs and starts the "maintenance" instance, the one root
# instance without a file-system sandbox. It applies only node.service-uninstall.v1: removing one
# LESta service, asked for in the panel, by running this installer's own remove mode. The installer
# root it runs is recorded in /etc/lesta/installer-root (root-only writable) so a --dest install is
# found; the capability refuses an installer that anyone but root could have changed.
applier_setup_maintenance_instance() {
    install -d -m 0755 -o root -g root /etc/lesta 2>/dev/null || true
    printf '%s\n' "${INSTALL_ROOT}" > /etc/lesta/installer-root.tmp
    chmod 0644 /etc/lesta/installer-root.tmp
    chown root:root /etc/lesta/installer-root.tmp
    mv -f /etc/lesta/installer-root.tmp /etc/lesta/installer-root \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed /etc/lesta/installer-root "failed to record the installer root"

    applier_select_instance maintenance
    APPLIER_UNSANDBOXED=1
    applier_install_unit
    APPLIER_UNSANDBOXED=0
    applier_start
    applier_select_instance ""
}

# applier_setup_tenant_instance installs and starts the "tenant" instance, which applies what works
# on the tenants' own data: the file manager, cron and the usage measurement. It writes
# /var/lib/lesta and /etc/cron.d, reads the tenants' files, and changes its filesystem identity to the
# account's own (system calls in @privileged, CAP_SETUID and CAP_SETGID). Shared by the installers
# whose capability it applies; the caller enables its own capabilities afterwards.
applier_setup_tenant_instance() {
    applier_select_instance tenant
    applier_install_unit
    applier_apply_sandbox tenant
    applier_start
    applier_select_instance ""
}

# applier_setup_backup_instance installs and starts the "backup" instance. It reads all tenant data
# and, unlike the tenant instance, may reach the network (a copy to the owner's storage, a download
# to the control plane), which is why the two are separate processes.
applier_setup_backup_instance() {
    applier_select_instance backup
    applier_install_unit
    applier_apply_sandbox backup
    applier_start
    applier_select_instance ""
}
