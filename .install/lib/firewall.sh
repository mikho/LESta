# shellcheck shell=sh
# dash (the only /bin/sh on Ubuntu 24.04/26.04) supports local; the single
# file-wide directive below (it appears before this file's first command)
# suppresses SC3043 for every `local` use in this file.
# shellcheck disable=SC3043
#
# .install/lib/firewall.sh
#
# The deny-by-default nftables baseline, shared by every leaf-service
# installer. Extracted out of nginx/install.sh's own original
# bootstrap_firewall_baseline (which rendered the entire `table inet lesta`
# from scratch every run, reading ports only from its own manifest): that
# behavior silently clobbers every other service's already-open ports the
# moment a second leaf-service installer runs its own firewall phase on the
# same node, since `nft -f` replaces a named table's entire content rather
# than merging it.
#
# The fix is an incrementally-updated per-service port registry
# (FIREWALL_PORTS_DIR/<service_id>.ports, one small fragment file per
# service ever bootstrapped on this node): each installer only ever writes
# its own fragment, then the render step unions every fragment currently on
# disk before regenerating the one shared nftables table. A rerun of any
# single installer only ever touches its own fragment; every other
# service's already-registered ports survive untouched.

FIREWALL_DIR="/etc/lesta/firewall"
FIREWALL_PORTS_DIR="${FIREWALL_DIR}/ports.d"
NFT_TABLE_PATH="${FIREWALL_DIR}/lesta.nft"
# Loaded by lesta-firewall.service when lesta.nft fails to load, so a broken
# rule set never leaves the node open at boot (audit A-36): SSH and replies only.
NFT_FALLBACK_PATH="${FIREWALL_DIR}/fallback.nft"
# Apache's backend in the "both" web profile (apache/install.sh). Only root and
# the web server user may connect to it: everything else on the node is a
# tenant, and the protected folders, IP rules and WAF live in nginx in front
# of it (audit A-14).
FIREWALL_APACHE_BACKEND_PORT=8080
# New SSH connections a minute from one address before further ones are dropped.
FIREWALL_SSH_RATE="30/minute burst 30 packets"
FIREWALL_UNIT_PATH="/etc/systemd/system/lesta-firewall.service"

# Remote database access: the agent (database.tenant.v1) keeps the addresses
# extra database users may connect from in two sets, db_remote_v4 and
# db_remote_v6, and writes them to this nft script after every change (see
# agent/internal/capability/mariadb/remote.go). The table below declares the
# sets and lets only them reach the tenant MariaDB port; re-rendering never
# empties them (a set declaration that already exists is a no-op), and the
# unit loads this script again after the table at boot.
FIREWALL_DB_REMOTE_PATH="${FIREWALL_DIR}/db-remote.nft"
FIREWALL_DB_REMOTE_PORT=3307

# manifest_extract_port_specs <file> -> "<protocol> <port>" lines, one per
# ports[] entry whose direction is "inbound". Mirrors
# manifest_artifact_sha256's own grep -o technique (lib/preflight.sh) for
# pulling individual {...} objects out of a single-line JSON array: every
# manifest.json in this repository declares its ports[] array on one line,
# with no nested braces inside an entry.
manifest_extract_port_specs() {
    local file="$1" array_line obj protocol port direction

    array_line=$(grep -o '"ports"[[:space:]]*:[[:space:]]*\[.*\]' "${file}" || true)
    [ -n "${array_line}" ] || return 0

    printf '%s' "${array_line}" | grep -o '{[^}]*}' | while IFS= read -r obj; do
        protocol=$(printf '%s' "${obj}" | sed -n 's/.*"protocol"[[:space:]]*:[[:space:]]*"\([a-z]*\)".*/\1/p')
        port=$(printf '%s' "${obj}" | sed -n 's/.*"port"[[:space:]]*:[[:space:]]*\([0-9]\{1,5\}\).*/\1/p')
        direction=$(printf '%s' "${obj}" | sed -n 's/.*"direction"[[:space:]]*:[[:space:]]*"\([a-z]*\)".*/\1/p')

        if [ "${direction}" = "inbound" ] && [ -n "${protocol}" ] && [ -n "${port}" ]; then
            printf '%s %s\n' "${protocol}" "${port}"
        fi
    done
}

# firewall_register_service_ports <service_id> <manifest_file>
# (Re)writes FIREWALL_PORTS_DIR/<service_id>.ports with this service's own
# port specs only, atomically (write to .tmp, mv). Never reads or touches
# any other service's fragment. Idempotent: re-running with an unchanged
# manifest produces byte-identical output.
firewall_register_service_ports() {
    local service_id="$1" manifest_file="$2" dest

    dest="${FIREWALL_PORTS_DIR}/${service_id}.ports"

    manifest_extract_port_specs "${manifest_file}" > "${dest}.tmp"
    chmod 0640 "${dest}.tmp"
    chown root:lesta "${dest}.tmp" 2>/dev/null || true
    mv -f "${dest}.tmp" "${dest}"
}

# firewall_render_and_apply
# Unions every *.ports fragment currently present under FIREWALL_PORTS_DIR
# (every service ever bootstrapped on this node), de-duplicates (preserving
# order of first appearance), groups by protocol, renders a
# `tcp dport { ... } accept;` line only when at least one tcp port is
# registered, a `udp dport { ... } accept;` line only when at least one udp
# port is registered (fixing the original renderer's TCP-only limitation),
# validates the resulting nft file with `nft -c`, then applies it with
# `nft -f`. Also (re)writes and enables the lesta-firewall.service systemd
# unit (idempotent, same content every run).
#
# The add_change message below reports a flat, protocol-agnostic list of
# every registered port (mirroring the original nginx-only renderer's own
# message exactly, byte for byte, when nginx is the only fragment
# registered), separate from the tcp/udp split used for the actual nft
# rule rendering.
firewall_render_and_apply() {
    local fragment protocol port
    local all_raw="" tcp_raw="" udp_raw=""
    local port_rules tcp_rendered="" udp_rendered="" out
    local ssh_ports backend_uids smtp_uids uid name

    if [ -d "${FIREWALL_PORTS_DIR}" ]; then
        for fragment in "${FIREWALL_PORTS_DIR}"/*.ports; do
            [ -f "${fragment}" ] || continue

            while IFS=' ' read -r protocol port; do
                if [ -z "${protocol}" ] || [ -z "${port}" ]; then
                    continue
                fi

                all_raw=$(append_line "${all_raw}" "${port}")
                case "${protocol}" in
                    tcp) tcp_raw=$(append_line "${tcp_raw}" "${port}") ;;
                    udp) udp_raw=$(append_line "${udp_raw}" "${port}") ;;
                esac
            done < "${fragment}"
        done
    fi

    all_raw=$(printf '%s\n' "${all_raw}" | awk '!seen[$0]++ && length($0) > 0')
    tcp_raw=$(printf '%s\n' "${tcp_raw}" | awk '!seen[$0]++ && length($0) > 0')
    udp_raw=$(printf '%s\n' "${udp_raw}" | awk '!seen[$0]++ && length($0) > 0')

    port_rules=$(printf '%s' "${all_raw}" | tr '\n' ',' | sed -e 's/,/, /g' -e 's/, $//')
    [ -n "${tcp_raw}" ] && tcp_rendered=$(printf '%s' "${tcp_raw}" | tr '\n' ',' | sed -e 's/,/, /g' -e 's/, $//')
    [ -n "${udp_raw}" ] && udp_rendered=$(printf '%s' "${udp_raw}" | tr '\n' ',' | sed -e 's/,/, /g' -e 's/, $//')

    ssh_ports=$(firewall_ssh_ports)

    # Users allowed to open a connection to Apache's loopback backend, and to send
    # mail out on port 25 (any other user is a tenant: its mail goes through Exim).
    backend_uids=0
    smtp_uids=0
    for name in www-data; do
        uid=$(id -u "${name}" 2>/dev/null) && backend_uids="${backend_uids}, ${uid}"
    done
    for name in Debian-exim lesta-panel; do
        uid=$(id -u "${name}" 2>/dev/null) && smtp_uids="${smtp_uids}, ${uid}"
    done

    # Declare the table+chain first (a no-op if they already exist with the
    # same type/hook/priority/policy, which this script always declares
    # identically), then explicitly flush the chain before adding the
    # current rule set. Without the flush, `nft -f` does not replace a
    # chain's content on repeat invocations, it only ever ADDS rules on
    # top of whatever the kernel already holds -- a real, previously
    # latent bug inherited unchanged from nginx's own original
    # bootstrap_firewall_baseline (Phase 4), never caught until this
    # phase's own explicit `nft list table inet lesta` CI verification
    # step actually looked at the rendered ruleset and found the accept
    # rules duplicated once per prior apply/re-apply in the same CI job
    # (nginx apply, nginx re-apply, bind9 apply: three copies). nft
    # evaluates one `-f` script as a single atomic transaction, so the
    # flush statement below validates and applies correctly even on a
    # completely fresh node where the table doesn't exist yet: it's
    # created by the first declaration earlier in this same file, then
    # flushed (a no-op on an already-empty chain), then repopulated.
    {
        printf 'table inet lesta {\n'
        printf '    set db_remote_v4 {\n'
        printf '        type ipv4_addr;\n'
        printf '    }\n'
        printf '    set db_remote_v6 {\n'
        printf '        type ipv6_addr;\n'
        printf '    }\n'
        printf '    set ssh_rate_v4 {\n'
        printf '        type ipv4_addr; flags dynamic, timeout; timeout 2m;\n'
        printf '    }\n'
        printf '    set ssh_rate_v6 {\n'
        printf '        type ipv6_addr; flags dynamic, timeout; timeout 2m;\n'
        printf '    }\n'
        printf '    chain input {\n'
        printf '        type filter hook input priority 0; policy drop;\n'
        printf '    }\n'
        printf '    chain output {\n'
        printf '        type filter hook output priority 0; policy accept;\n'
        printf '    }\n'
        printf '}\n'
        printf 'flush chain inet lesta input\n'
        printf 'flush chain inet lesta output\n'
        printf 'table inet lesta {\n'
        printf '    chain input {\n'
        printf '        ct state established,related accept;\n'
        printf '        iif lo accept;\n'
        printf '        icmp type echo-request accept;\n'
        # IPv6 needs these: neighbour and router discovery are not "related" to any connection, so
        # without them the node cannot even resolve its gateway's address over IPv6.
        printf '        icmpv6 type { echo-request, destination-unreachable, packet-too-big, time-exceeded, parameter-problem, nd-router-solicit, nd-router-advert, nd-neighbor-solicit, nd-neighbor-advert } accept;\n'
        printf '        tcp dport { %s } ct state new update @ssh_rate_v4 { ip saddr limit rate over %s } drop;\n' "${ssh_ports}" "${FIREWALL_SSH_RATE}"
        printf '        tcp dport { %s } ct state new update @ssh_rate_v6 { ip6 saddr limit rate over %s } drop;\n' "${ssh_ports}" "${FIREWALL_SSH_RATE}"
        printf '        tcp dport { %s } accept;\n' "${ssh_ports}"
        if [ -n "${tcp_rendered}" ]; then
            printf '        tcp dport { %s } accept;\n' "${tcp_rendered}"
        fi
        if [ -n "${udp_rendered}" ]; then
            printf '        udp dport { %s } accept;\n' "${udp_rendered}"
        fi
        printf '        ip saddr @db_remote_v4 tcp dport %s accept;\n' "${FIREWALL_DB_REMOTE_PORT}"
        printf '        ip6 saddr @db_remote_v6 tcp dport %s accept;\n' "${FIREWALL_DB_REMOTE_PORT}"
        printf '    }\n'
        printf '    chain output {\n'
        printf '        oif lo ip daddr 127.0.0.0/8 tcp dport %s meta skuid != { %s } reject with tcp reset;\n' "${FIREWALL_APACHE_BACKEND_PORT}" "${backend_uids}"
        printf '        oif lo ip6 daddr ::1 tcp dport %s meta skuid != { %s } reject with tcp reset;\n' "${FIREWALL_APACHE_BACKEND_PORT}" "${backend_uids}"
        printf '        oif != lo tcp dport 25 meta skuid != { %s } reject with tcp reset;\n' "${smtp_uids}"
        printf '    }\n'
        printf '}\n'
    } > "${NFT_TABLE_PATH}.tmp"
    chmod 0640 "${NFT_TABLE_PATH}.tmp"
    chown root:lesta "${NFT_TABLE_PATH}.tmp" 2>/dev/null || true

    if ! out=$(nft -c -f "${NFT_TABLE_PATH}.tmp" 2>&1); then
        rm -f "${NFT_TABLE_PATH}.tmp"
        add_error nft_validation_failed "${out}" "${NFT_TABLE_PATH}"
        emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi

    mv -f "${NFT_TABLE_PATH}.tmp" "${NFT_TABLE_PATH}"

    firewall_write_fallback "${ssh_ports}"

    if ! out=$(nft -f "${NFT_TABLE_PATH}" 2>&1); then
        add_error nft_apply_failed "${out}" "${NFT_TABLE_PATH}"
        emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi
    # Normally a no-op (the sets kept their addresses), but it puts them back if the table was
    # removed and recreated by hand.
    if [ -f "${FIREWALL_DB_REMOTE_PATH}" ] && ! out=$(nft -f "${FIREWALL_DB_REMOTE_PATH}" 2>&1); then
        add_error nft_apply_failed "${out}" "${FIREWALL_DB_REMOTE_PATH}"
        emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi
    add_change firewall.baseline.v1 applied "${NFT_TABLE_PATH}" "deny-by-default inet lesta table loaded (ssh ${ssh_ports} with a per-address rate limit, ${port_rules}; tcp ${FIREWALL_DB_REMOTE_PORT} only from the remote database access sets; loopback ${FIREWALL_APACHE_BACKEND_PORT} for uids ${backend_uids} only; outbound tcp 25 for uids ${smtp_uids} only)"

    {
        printf '[Unit]\n'
        printf 'Description=LESta firewall baseline (nftables)\n'
        # Like nftables.service: loaded before any network is configured, so no interface is ever up
        # without the rules.
        printf 'DefaultDependencies=no\n'
        printf 'Wants=network-pre.target\n'
        printf 'Before=network-pre.target shutdown.target\n'
        printf 'Conflicts=shutdown.target\n'
        printf '\n'
        printf '[Service]\n'
        printf 'Type=oneshot\n'
        # When the rule set does not load, the fallback (SSH and replies only) is loaded and the
        # unit still fails, so the dashboard shows it: never a node with no rules at all (A-36).
        printf 'ExecStart=/bin/sh -c '"'"'/usr/sbin/nft -f %s || { /usr/sbin/nft -f %s; exit 1; }'"'"'\n' "${NFT_TABLE_PATH}" "${NFT_FALLBACK_PATH}"
        # "-": the agent writes this file only once a database user is given remote access.
        printf 'ExecStart=-/usr/sbin/nft -f %s\n' "${FIREWALL_DB_REMOTE_PATH}"
        printf 'RemainAfterExit=yes\n'
        printf '\n'
        printf '[Install]\n'
        printf 'WantedBy=multi-user.target\n'
    } > "${FIREWALL_UNIT_PATH}.tmp"
    chmod 0644 "${FIREWALL_UNIT_PATH}.tmp"
    mv -f "${FIREWALL_UNIT_PATH}.tmp" "${FIREWALL_UNIT_PATH}"

    systemctl daemon-reload || fail_step "${EXIT_MUTATION_FAILURE}" systemctl_daemon_reload_failed "${FIREWALL_UNIT_PATH}" "systemctl daemon-reload failed"
    # --now as well: the rules were just loaded directly, and starting the unit (loading the same
    # file again, which is safe: it declares the table and flushes the chain) makes its state match,
    # so the admin dashboard does not show the firewall as down on a node that was never rebooted.
    systemctl enable --now lesta-firewall.service >/dev/null 2>&1 || fail_step "${EXIT_MUTATION_FAILURE}" systemctl_enable_failed "${FIREWALL_UNIT_PATH}" "systemctl enable --now lesta-firewall.service failed"
    add_change firewall.baseline.v1 enabled "${FIREWALL_UNIT_PATH}" "systemd oneshot unit installed, enabled for boot-time reload and started"
}

# firewall_ssh_ports prints the ports sshd listens on, comma separated, always
# including 22 (as before) so a node never loses the port it was reached on.
firewall_ssh_ports() {
    local ports

    ports=$( { printf '22\n'; sshd -T 2>/dev/null | awk '$1 == "port" && $2 ~ /^[0-9]+$/ { print $2 }'; } \
        | awk '!seen[$0]++' | tr '\n' ',' | sed -e 's/,$//' -e 's/,/, /g')
    printf '%s' "${ports}"
}

# firewall_write_fallback <ssh_ports> writes the rule set lesta-firewall.service
# loads when lesta.nft does not: the same table, input open only to SSH, replies,
# loopback and ICMP.
firewall_write_fallback() {
    local ssh_ports="$1" out

    {
        printf 'table inet lesta {\n'
        printf '    chain input {\n'
        printf '        type filter hook input priority 0; policy drop;\n'
        printf '    }\n'
        printf '}\n'
        printf 'flush table inet lesta\n'
        printf 'table inet lesta {\n'
        printf '    chain input {\n'
        printf '        type filter hook input priority 0; policy drop;\n'
        printf '        ct state established,related accept;\n'
        printf '        iif lo accept;\n'
        printf '        icmp type echo-request accept;\n'
        printf '        icmpv6 type { echo-request, destination-unreachable, packet-too-big, time-exceeded, parameter-problem, nd-router-solicit, nd-router-advert, nd-neighbor-solicit, nd-neighbor-advert } accept;\n'
        printf '        tcp dport { %s } accept;\n' "${ssh_ports}"
        printf '    }\n'
        printf '}\n'
    } > "${NFT_FALLBACK_PATH}.tmp"
    chmod 0640 "${NFT_FALLBACK_PATH}.tmp"
    chown root:lesta "${NFT_FALLBACK_PATH}.tmp" 2>/dev/null || true

    if ! out=$(nft -c -f "${NFT_FALLBACK_PATH}.tmp" 2>&1); then
        rm -f "${NFT_FALLBACK_PATH}.tmp"
        add_error nft_validation_failed "${out}" "${NFT_FALLBACK_PATH}"
        emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi

    mv -f "${NFT_FALLBACK_PATH}.tmp" "${NFT_FALLBACK_PATH}"
}

# bootstrap_firewall_baseline <service_id> <manifest_file>
# The shared entry point every installer calls: ensure FIREWALL_DIR and
# FIREWALL_PORTS_DIR exist (mode 0750 root:lesta), register this service's
# own ports, then render and apply the union of every service's ports.
# Callers still call checkpoint_write themselves after this returns
# (checkpoint behavior stays per-installer, unchanged).
bootstrap_firewall_baseline() {
    local service_id="$1" manifest_file="$2"

    log_info "bootstrap_firewall_baseline: rendering deny-by-default nftables table"

    install -d -m 0750 -o root -g lesta "${FIREWALL_DIR}" || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${FIREWALL_DIR}" "failed to create ${FIREWALL_DIR}"
    install -d -m 0750 -o root -g lesta "${FIREWALL_PORTS_DIR}" || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${FIREWALL_PORTS_DIR}" "failed to create ${FIREWALL_PORTS_DIR}"
    add_change firewall.baseline.v1 ensured "${FIREWALL_DIR}" "directory present, mode 0750 root:lesta"

    firewall_register_service_ports "${service_id}" "${manifest_file}"
    firewall_render_and_apply

    log_info "bootstrap_firewall_baseline complete"
}
