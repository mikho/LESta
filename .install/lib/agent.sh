# shellcheck shell=sh
# dash (the only /bin/sh on Ubuntu 24.04/26.04) supports local; the single
# file-wide directive below (it appears before this file's first command)
# suppresses SC3043 for every `local` use in this file.
# shellcheck disable=SC3043
#
# .install/lib/agent.sh
#
# Installs the vendored agent binary into its one fixed production
# location, checksum-verified against node-health's own manifest.json
# artifacts[] entry. Shared by every leaf-service installer's own
# bootstrap_node_health phase: this file only covers the directory/
# checksum/copy portion, which has no capability-specific behavior at all.
# Each installer still runs its own capability-specific self-test
# afterward, and calls checkpoint_write itself once that self-test passes.
#
# AGENT_BINARY_DEST is installed mode 0755 (world-execute), not the more
# restrictive 0750 an earlier phase used: since Phase 21, each tenant
# account's cron jobs run as that account's own dedicated, per-node Linux
# system user (system.account-identity.v1), not the single shared
# `lesta-cron` identity every account used to share. Those per-account
# identities are never added to the shared `lesta` group -- doing so would
# let one tenant's own identity read another tenant's own cron sidecar/log
# files under /var/lib/lesta/cron/accounts/<other-account>, which are
# group-owned `root:<that-account's-own-group>`, precisely to keep that from
# happening (see internal/capability/cron/runner.go's own per-account
# directory layout). World-execute of a binary with no embedded secrets
# (every credential this binary ever touches lives in a root-owned,
# non-world-readable file it reads at runtime, never in the binary itself)
# is a standard, safe pattern for exactly this shape of requirement: any
# local user can invoke the binary, but none of them can read another
# account's own state through it, since the binary itself enforces no
# access beyond what its own root-owned config already grants.

AGENT_BINARY_DEST="/var/lib/lesta/agent/bin/lesta-agent"
AGENT_ARTIFACT_NAME="lesta-agent-linux-amd64"
# Where the node pins the release keys node.agent-upgrade.v1 verifies a release with: root-owned,
# in the appliers' directory, which the daemon's user cannot write (agent/internal/release).
AGENT_RELEASE_KEYS_PATH="/etc/lesta/applier/release-keys"
# The browser-held upgrade key agents before 1.0.101 trusted; removed on every run.
AGENT_LEGACY_UPGRADE_KEY_PATH="/etc/lesta/agent/upgrade-public-key"

# agent_release_keys_valid <file>
# The file holds 1 to 4 distinct lines of 64 lowercase hex digits, each ended by a line feed, and
# nothing else: the format the agent reads.
agent_release_keys_valid() {
    local file="$1" lines
    [ -s "${file}" ] || return 1
    [ "$(tail -c 1 "${file}" | od -An -c | tr -d ' ')" = '\n' ] || return 1
    lines=$(wc -l < "${file}" | tr -d ' ')
    [ "${lines}" -ge 1 ] && [ "${lines}" -le 4 ] || return 1
    [ "$(grep -Ec '^[0-9a-f]{64}$' "${file}")" = "${lines}" ] || return 1
    [ "$(sort -u "${file}" | wc -l | tr -d ' ')" = "${lines}" ]
}

# agent_downgrade_allowed
# True when the operator asked for it: --allow-downgrade on agent-daemon/install.sh or
# install-selected.sh, which export LESTA_ALLOW_DOWNGRADE=1 for every installer they run.
agent_downgrade_allowed() {
    [ "${LESTA_ALLOW_DOWNGRADE:-0}" = "1" ]
}

# agent_pin_release_keys
# Pins the release keys in this checkout's .install/pins/release-keys, so the first trust in an
# agent release comes from git, not from the panel. A checkout whose file lists no key pins nothing
# and leaves what the node has (a signed release may have rotated it since); the node then refuses
# agent upgrades from the panel until a key is pinned. Also removes the browser-held upgrade key.
#
# The node's own keys are never dropped by a plain run: the checkout's keys are added to them. An
# old checkout would otherwise put back a key a later release rotated away, or remove the new one.
# A key leaves the node through a signed release that no longer lists it, or with
# --allow-downgrade, which pins exactly the checkout's keys.
agent_pin_release_keys() {
    local source="${INSTALL_ROOT}/pins/release-keys" wanted

    if [ -f "${AGENT_LEGACY_UPGRADE_KEY_PATH}" ]; then
        rm -f "${AGENT_LEGACY_UPGRADE_KEY_PATH}"
        add_change node.health.v1 removed "${AGENT_LEGACY_UPGRADE_KEY_PATH}" "the browser-held upgrade key is no longer used"
    fi

    if [ ! -s "${source}" ]; then
        log_info "agent_pin_release_keys: ${source} lists no release key; agent upgrades from the panel stay refused"
        return 0
    fi

    agent_release_keys_valid "${source}" \
        || fail_step "${EXIT_VERIFICATION_FAILURE}" release_keys_invalid "${source}" "the release keys file must hold 1 to 4 distinct lines of 64 lowercase hex digits"

    if [ -f "${AGENT_RELEASE_KEYS_PATH}" ] && cmp -s "${source}" "${AGENT_RELEASE_KEYS_PATH}"; then
        return 0
    fi

    install -d -m 0700 -o root -g root /etc/lesta/applier || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed /etc/lesta/applier "failed to create /etc/lesta/applier"

    wanted="${AGENT_RELEASE_KEYS_PATH}.tmp"

    if [ -s "${AGENT_RELEASE_KEYS_PATH}" ] && ! agent_downgrade_allowed; then
        # The node's keys first, then the checkout's that it does not have yet.
        { cat "${AGENT_RELEASE_KEYS_PATH}"; grep -vxFf "${AGENT_RELEASE_KEYS_PATH}" "${source}" || true; } > "${wanted}" \
            || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${AGENT_RELEASE_KEYS_PATH}" "failed to write the release keys"

        if ! agent_release_keys_valid "${wanted}"; then
            rm -f "${wanted}"
            fail_step "${EXIT_VERIFICATION_FAILURE}" release_keys_conflict "${AGENT_RELEASE_KEYS_PATH}" "the node's release keys and this checkout's do not fit in one file of 4 keys; update the checkout, or pass --allow-downgrade to pin exactly this checkout's keys"
        fi

        if cmp -s "${wanted}" "${AGENT_RELEASE_KEYS_PATH}"; then
            rm -f "${wanted}"
            return 0
        fi

        chmod 0644 "${wanted}" || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${AGENT_RELEASE_KEYS_PATH}" "failed to set the mode of the release keys"
        chown root:root "${wanted}" || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${AGENT_RELEASE_KEYS_PATH}" "failed to make the release keys root-owned"
        mv -f "${wanted}" "${AGENT_RELEASE_KEYS_PATH}" \
            || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${AGENT_RELEASE_KEYS_PATH}" "failed to move the release keys into place"
        add_change node.health.v1 installed "${AGENT_RELEASE_KEYS_PATH}" "this checkout's release keys added to the ones the node pins; none removed"

        return 0
    fi

    install -m 0644 -o root -g root "${source}" "${wanted}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${AGENT_RELEASE_KEYS_PATH}" "failed to write the release keys"
    mv -f "${wanted}" "${AGENT_RELEASE_KEYS_PATH}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${AGENT_RELEASE_KEYS_PATH}" "failed to move the release keys into place"
    add_change node.health.v1 installed "${AGENT_RELEASE_KEYS_PATH}" "release keys for signed agent upgrades pinned from the checkout, mode 0644 root:root"
}

# agent_refuse_downgrade <node_health_manifest_file>
# Fails when the installed agent reports a newer version than the one this checkout installs,
# unless --allow-downgrade was given. An old checkout left on a node would otherwise put back an
# agent with holes fixed since. A binary that reports no version (before 1.0.101) is never newer.
agent_refuse_downgrade() {
    local manifest="$1" installed target

    installed=$("${AGENT_BINARY_DEST}" version 2>/dev/null | head -n 1 | tr -cd '0-9.')
    target=$(manifest_artifact_version "${manifest}" "${AGENT_ARTIFACT_NAME}")

    if [ -z "${installed}" ] || [ -z "${target}" ] || ! dpkg --compare-versions "${target}" lt "${installed}"; then
        return 0
    fi

    if agent_downgrade_allowed; then
        log_warn "agent_refuse_downgrade: replacing agent ${installed} with the older ${target}, as --allow-downgrade asks"
        return 0
    fi

    fail_step "${EXIT_VERIFICATION_FAILURE}" agent_downgrade_refused "${AGENT_BINARY_DEST}" "this checkout installs agent ${target}, the node runs the newer ${installed}; update the checkout (git pull), or pass --allow-downgrade to go back on purpose"
}

# agent_install_binary <agent_binary_src> <node_health_manifest_file>
# Ensures the four agent directories exist with correct ownership, then
# makes AGENT_BINARY_DEST match node_health_manifest_file's own artifacts[]
# expected sha256, generation-aware:
#   - AGENT_BINARY_DEST already matches expected_sha256: a true no-op, the
#     source is never even looked at, and returns early.
#   - AGENT_BINARY_DEST exists but differs from expected_sha256: a real
#     generation swap. The currently-installed binary is backed up to
#     AGENT_BINARY_DEST.previous FIRST (agent_rollback_binary's only source
#     of truth), before agent_binary_src is even checksum-verified, so a
#     rejected new generation (a failed verify just below, or a failed
#     self-test the caller's own bootstrap_node_health phase runs
#     afterward) can always be undone.
#   - AGENT_BINARY_DEST does not exist at all: a genuinely fresh install, no
#     backup is ever created.
# Does not call checkpoint_write and does not run any self-test.
agent_install_binary() {
    local agent_binary_src="$1" node_health_manifest="$2" expected_sha256 dest_sha256

    install -d -m 0750 -o root -g lesta /etc/lesta/agent || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed /etc/lesta/agent "failed to create /etc/lesta/agent"
    # /var/lib/lesta/agent itself needs the same other-execute (traversal)
    # bit as /var/lib/lesta (see every leaf installer's own
    # install -d .../var/lib/lesta): a per-account cron identity, not a
    # member of the `lesta` group, must still be able to traverse down into
    # its own child directory (bin) to exec AGENT_BINARY_DEST, even though
    # it can neither list nor read this directory's own contents (no
    # other-read bit).
    install -d -m 0751 -o root -g lesta /var/lib/lesta/agent || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed /var/lib/lesta/agent "failed to create /var/lib/lesta/agent"
    install -d -m 0750 -o root -g lesta /var/log/lesta/agent || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed /var/log/lesta/agent "failed to create /var/log/lesta/agent"
    # /var/lib/lesta/agent/bin itself is mode 0755, not 0750 like its
    # siblings: it holds nothing but the agent binary (no secrets, no
    # per-account state), and every per-account cron identity below needs to
    # traverse into it to exec AGENT_BINARY_DEST -- a 0750 directory would
    # make the binary's own 0755 mode moot, since a non-`lesta`-group
    # identity could never reach it in the first place.
    # Owned by root, not by the unprivileged lesta-agent user: sudo runs this binary as root (the
    # backup, cron, identity and files helper modes), so whoever can replace it owns the node.
    install -d -m 0755 -o root -g root /var/lib/lesta/agent/bin || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed /var/lib/lesta/agent/bin "failed to create /var/lib/lesta/agent/bin"
    add_change node.health.v1 ensured /var/lib/lesta/agent "agent directories present with correct ownership"

    agent_pin_release_keys

    expected_sha256=$(manifest_artifact_sha256 "${node_health_manifest}" "${AGENT_ARTIFACT_NAME}")
    if [ -z "${expected_sha256}" ]; then
        fail_step "${EXIT_VERIFICATION_FAILURE}" artifact_not_declared "${node_health_manifest}" "node-health manifest has no ${AGENT_ARTIFACT_NAME} artifacts[] entry"
    fi

    local generation_swap=0

    if [ -f "${AGENT_BINARY_DEST}" ]; then
        dest_sha256=$(compute_sha256 "${AGENT_BINARY_DEST}")

        # Installs from before the binary became root-owned still have it owned by lesta-agent.
        chown root:root "${AGENT_BINARY_DEST}" || fail_step "${EXIT_MUTATION_FAILURE}" chown_failed "${AGENT_BINARY_DEST}" "failed to make the agent binary root-owned"
        [ ! -f "${AGENT_BINARY_DEST}.previous" ] || chown root:root "${AGENT_BINARY_DEST}.previous" || fail_step "${EXIT_MUTATION_FAILURE}" chown_failed "${AGENT_BINARY_DEST}.previous" "failed to make the previous agent binary root-owned"

        if [ "${dest_sha256}" = "${expected_sha256}" ]; then
            log_info "agent_install_binary: ${AGENT_BINARY_DEST} already at the target generation (sha256 ${expected_sha256}); no-op"
            agent_ensure_rollback_units
            return 0
        fi

        agent_refuse_downgrade "${node_health_manifest}"

        generation_swap=1

        # A real generation swap, not a fresh install onto an empty
        # destination: back up the currently-installed binary first, using
        # the exact same atomic write-to-tmp-then-mv pattern used for the
        # main binary itself below, so a crash mid-backup never leaves a
        # half-written .previous file.
        cp "${AGENT_BINARY_DEST}" "${AGENT_BINARY_DEST}.previous.tmp" \
            || fail_step "${EXIT_MUTATION_FAILURE}" backup_failed "${AGENT_BINARY_DEST}.previous" "failed to copy the currently-installed agent binary (sha256 ${dest_sha256}) to ${AGENT_BINARY_DEST}.previous.tmp before installing a new generation"
        chmod 0755 "${AGENT_BINARY_DEST}.previous.tmp"
        chown root:root "${AGENT_BINARY_DEST}.previous.tmp" || fail_step "${EXIT_MUTATION_FAILURE}" chown_failed "${AGENT_BINARY_DEST}.previous" "failed to make the previous agent binary root-owned"
        mv -f "${AGENT_BINARY_DEST}.previous.tmp" "${AGENT_BINARY_DEST}.previous" \
            || fail_step "${EXIT_MUTATION_FAILURE}" backup_failed "${AGENT_BINARY_DEST}.previous" "failed to rename ${AGENT_BINARY_DEST}.previous.tmp into place"
        add_change node.health.v1 backed_up "${AGENT_BINARY_DEST}.previous" "previous agent binary generation (sha256 ${dest_sha256}) backed up before installing the new generation (sha256 ${expected_sha256})"
    fi

    if [ ! -f "${agent_binary_src}" ]; then
        fail_step "${EXIT_VERIFICATION_FAILURE}" artifact_missing "${agent_binary_src}" "vendored agent binary not found; run 'composer agent:build' before packaging a release"
    fi

    verify_sha256 "${agent_binary_src}" "${expected_sha256}" \
        || fail_step "${EXIT_VERIFICATION_FAILURE}" checksum_mismatch "${agent_binary_src}" "vendored agent binary sha256 does not match node-health manifest's artifacts[] entry"

    cp "${agent_binary_src}" "${AGENT_BINARY_DEST}.tmp" || fail_step "${EXIT_MUTATION_FAILURE}" copy_failed "${AGENT_BINARY_DEST}" "failed to copy agent binary into place"
    chmod 0755 "${AGENT_BINARY_DEST}.tmp"
    chown root:root "${AGENT_BINARY_DEST}.tmp" || fail_step "${EXIT_MUTATION_FAILURE}" chown_failed "${AGENT_BINARY_DEST}" "failed to make the agent binary root-owned"
    mv -f "${AGENT_BINARY_DEST}.tmp" "${AGENT_BINARY_DEST}"
    add_change node.health.v1 installed "${AGENT_BINARY_DEST}" "agent binary copied from ${agent_binary_src}, sha256 verified against manifest, mode 0755 root:root"

    # Every root applier instance runs this binary. Restart the installed ones now, so none keeps
    # running the old generation (an installer only restarts the instance of its own capabilities,
    # which left the others on the old code, and a new payload field was then refused by them).
    # Only on a real swap: a first install has nothing running yet, and units left over from an
    # earlier install may not be startable until their own installer has run.
    local applier_unit

    if [ "${generation_swap}" -eq 1 ]; then
        for applier_unit in lesta-service-helper lesta-applier lesta-applier-identity lesta-applier-tenant lesta-applier-backup lesta-applier-maintenance; do
            if systemctl is-active "${applier_unit}" >/dev/null 2>&1; then
                systemctl restart "${applier_unit}" >/dev/null 2>&1 || log_warn "agent_install_binary: could not restart ${applier_unit} onto the new agent generation"
            fi
        done
    fi

    if [ "${generation_swap}" -eq 1 ]; then
        agent_ensure_rollback_units agent_fail_selftest_with_rollback
    else
        agent_ensure_rollback_units
    fi
}

# agent_ensure_rollback_units
#
# Writes and enables lesta-agent-rollback.timer and its service, which roll back an agent upgrade
# from the panel that the new version did not confirm. The installed binary writes them, so the
# units always match the version that arms them.
#
# A binary that was just swapped in and cannot even do this is a rejected generation: the caller
# passes agent_fail_selftest_with_rollback, so the previous binary comes back and the message says so.
agent_ensure_rollback_units() {
    local fail_with="${1:-fail_step}"

    "${AGENT_BINARY_DEST}" rollback-units \
        || "${fail_with}" "${EXIT_MUTATION_FAILURE}" rollback_units_failed /etc/systemd/system/lesta-agent-rollback.timer "failed to install the agent upgrade rollback timer"
    add_change node.health.v1 ensured /etc/systemd/system/lesta-agent-rollback.timer "agent upgrade rollback timer installed and enabled"
}

# agent_rollback_binary
# Restores AGENT_BINARY_DEST.previous back over the live AGENT_BINARY_DEST,
# using the same atomic write-to-tmp-then-mv pattern agent_install_binary
# itself uses. Two distinct non-zero return codes let a caller tell "there
# was nothing to roll back to" (a fresh install has no prior generation, so
# a failed self-test there is an ordinary failed fresh install, not a
# rollback failure) apart from "a real prior generation existed but
# restoring it also failed" (the node's agent binary may now be in an
# inconsistent state and needs manual operator intervention):
#   0 - restored successfully.
#   1 - nothing to restore: AGENT_BINARY_DEST.previous does not exist.
#   2 - a prior generation existed but the restore attempt itself failed.
agent_rollback_binary() {
    if [ ! -f "${AGENT_BINARY_DEST}.previous" ]; then
        log_info "agent_rollback_binary: no ${AGENT_BINARY_DEST}.previous to restore"
        return 1
    fi

    cp "${AGENT_BINARY_DEST}.previous" "${AGENT_BINARY_DEST}.tmp" || {
        log_error "agent_rollback_binary: failed to copy ${AGENT_BINARY_DEST}.previous to ${AGENT_BINARY_DEST}.tmp"
        return 2
    }
    chmod 0755 "${AGENT_BINARY_DEST}.tmp"
    chown root:root "${AGENT_BINARY_DEST}.tmp" || {
        log_error "agent_rollback_binary: failed to make ${AGENT_BINARY_DEST}.tmp root-owned"
        return 2
    }
    mv -f "${AGENT_BINARY_DEST}.tmp" "${AGENT_BINARY_DEST}" || {
        log_error "agent_rollback_binary: failed to rename ${AGENT_BINARY_DEST}.tmp into place over ${AGENT_BINARY_DEST}"
        return 2
    }

    add_change node.health.v1 rolled_back "${AGENT_BINARY_DEST}" "restored ${AGENT_BINARY_DEST}.previous over ${AGENT_BINARY_DEST} after a health check failure against the newly installed generation"
    log_info "agent_rollback_binary: restored ${AGENT_BINARY_DEST}.previous over ${AGENT_BINARY_DEST}"
    return 0
}

# agent_fail_selftest_with_rollback <exit_code> <error_code> <path> <message>
# Drop-in replacement for a bare "add_error + emit_result_and_exit failed"
# (or fail_step) call at the exact point a leaf installer's own
# run_node_health_selftest has just determined the freshly (re)installed
# agent binary failed its self-test. Capability-agnostic: lives here rather
# than duplicated in each of the six installers, since none of this
# decision depends on which capability's own self-test failed.
#   - no AGENT_BINARY_DEST.previous exists (a genuinely fresh install, no
#     prior generation to fall back to): behaves exactly like a plain
#     fail_step with the same exit_code/error_code/path/message, since this
#     is an ordinary failed fresh install, not a rejected upgrade.
#   - a prior generation existed and agent_rollback_binary restored it:
#     still fails with the SAME exit_code the self-test failure would have
#     used before rollback support existed, but the message is extended to
#     say the node was rolled back and remains on its previous binary
#     version, so an operator reading the output understands the new
#     generation was rejected, not that everything just failed unexplained.
#   - a prior generation existed but the restore attempt itself failed:
#     fails with EXIT_ROLLBACK_FAILURE instead, since both the rejected new
#     generation and the previous one are now in question and operator
#     intervention is required.
agent_fail_selftest_with_rollback() {
    local exit_code="$1" error_code="$2" path="$3" message="$4" rollback_status=0

    if [ ! -f "${AGENT_BINARY_DEST}.previous" ]; then
        fail_step "${exit_code}" "${error_code}" "${path}" "${message}"
    fi

    agent_rollback_binary || rollback_status=$?

    if [ "${rollback_status}" -eq 0 ]; then
        # The root applier runs this same binary: it may have been started on the generation that
        # was just rejected, so it is restarted onto the restored one (best effort, the failure
        # below is reported either way).
        local applier_unit

        for applier_unit in lesta-service-helper lesta-applier lesta-applier-identity lesta-applier-tenant lesta-applier-backup lesta-applier-maintenance; do
            if systemctl is-enabled "${applier_unit}" >/dev/null 2>&1; then
                systemctl restart "${applier_unit}" >/dev/null 2>&1 || true
            fi
        done

        fail_step "${exit_code}" "${error_code}" "${path}" \
            "${message} -- rolled back to the previous working agent binary generation (${AGENT_BINARY_DEST}.previous restored over ${AGENT_BINARY_DEST}); this node remains on its prior binary version, the new generation was rejected"
    else
        fail_step "${EXIT_ROLLBACK_FAILURE}" rollback_failed "${AGENT_BINARY_DEST}" \
            "${message} -- automatic rollback to the previous agent binary generation ALSO failed after this health check failure; this node's agent binary may now be in an inconsistent state and requires manual operator intervention, inspect ${AGENT_BINARY_DEST} and ${AGENT_BINARY_DEST}.previous by hand"
    fi
}

# agent_restart_daemon_if_enabled <capability>
# Found deploying to a real node: agent_install_binary only ever swaps the
# on-disk AGENT_BINARY_DEST -- it never touches the real, separately
# running lesta-agent-daemon systemd service, which keeps executing
# whatever code it already loaded into memory at its own last start,
# completely unaffected by a newer file now sitting on disk under it. Every
# leaf installer's own self-test still passed regardless, since
# selftest_invoke_agent always execs a fresh one-shot process (which picks
# up the new file automatically) -- so this was invisible for as long as
# nothing ever compared the self-test's own verdict against what the real,
# persistent daemon was actually still running.
#
# Called only after a leaf installer's own run_node_health_selftest has
# already passed against the fresh on-disk binary: restarting only on
# success, never before, means a self-test failure's own rollback (see
# agent_fail_selftest_with_rollback above) restores the previous binary
# file while the daemon -- never yet restarted onto the bad generation --
# keeps running the last known-good one throughout, undisturbed.
#
# Silently a no-op if lesta-agent-daemon is not installed/enabled at all: a
# node that has never run agent-daemon/install.sh's own enrollment (e.g. a
# fresh node with only web.nginx.v1 installed so far, node.health.v1 still
# only "structurally installed") has no such service to restart yet, which
# is expected, not an error.
agent_restart_daemon_if_enabled() {
    local capability="$1"

    if ! systemctl is-enabled lesta-agent-daemon >/dev/null 2>&1; then
        return 0
    fi

    systemctl restart lesta-agent-daemon \
        || fail_step "${EXIT_HEALTH_FAILURE}" daemon_restart_failed "" "the real lesta-agent-daemon service is enabled but 'systemctl restart lesta-agent-daemon' failed after installing a new agent binary generation; the on-disk binary and the running daemon may now disagree -- restart it by hand and confirm before trusting this node's own capability reporting"
    add_change "${capability}" restarted "" "lesta-agent-daemon restarted so the real, persistent daemon picks up the agent binary generation just installed and self-tested (was previously left running whatever it already had in memory, undisturbed by an on-disk-only swap)"
}
