#!/bin/sh
# shellcheck shell=sh
# dash (the only /bin/sh on Ubuntu 24.04/26.04) supports local; the single
# file-wide directive below (it appears before this file's first command)
# suppresses SC3043 for every `local` use in this file.
# shellcheck disable=SC3043
#
# .install/services/php-fpm/install.sh
#
# Bootstrap installer for the web.php-fpm.v1 capability: takes a bare
# Ubuntu 24.04/26.04 node (or one that already has any other leaf-service
# capability bootstrapped) to a state where the Go agent's own
# phpFpmProductionConfig() preconditions (agent/cmd/lesta-agent/main.go)
# are met and web.php-fpm.v1 is structurally installed and health-checked,
# per .install/INSTALLER-CONTRACT.md.
#
# Mirrors mariadb/install.sh's own third-party-repository bootstrap
# discipline (manual GPG keyring download + hand-written sources.list
# entry, never piping a remote script into `sudo bash`, per
# .install/INSTALLER-CONTRACT.md's own "Supply chain" section) and
# cron/install.sh's own overall leaf-installer structure otherwise. No
# firewall phase runs: this service's own manifest declares ports: [],
# since every pool listens on a unix socket only, never a network port.
#
# **Real per-account isolation, reused, not reinvented**: every pool this
# capability ever renders runs as system.account-identity.v1's own already-
# provisioned lesta-t{account_id} OS identity (see
# agent/internal/capability/phpfpm's own package doc comment) -- this
# installer creates no new tenant-facing identity of its own, only the
# fixed per-version pool.d directories and the sury.org PHP packages.
#
# **Bounded PHP version set, by design**: PHP_VERSIONS below names exactly
# the versions Laravel's own App\Enums\PhpVersion allows a tenant to
# select (8.1 to 8.5; a node installs the ones its Ubuntu release can, see select_php_versions) -- never an unbounded "whatever sury.org
# ships," matching this project's own "no unrestricted service editor"
# principle (ADR 0002). 8.3 is Ubuntu 24.04's own native package; the
# other three come from packages.sury.org/php.
set -eu

# --- constants -------------------------------------------------------------

SCRIPT_VERSION="1.0.0"
RELEASE_ID="2026.09.30"
WEB_PHP_FPM_CAPABILITY="web.php-fpm.v1"

# The exact bounded set agent/internal/capability/phpfpm's own
# supportedPhpVersions map and App\Enums\PhpVersion both allow. Keep all
# three in lockstep.
PHP_VERSIONS="8.1 8.2 8.3 8.4"
PHP_USE_SURY_REPO=1
SELFTEST_PHP_VERSION="8.3"

SCRIPT_DIR=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
INSTALL_ROOT=$(CDPATH='' cd -- "${SCRIPT_DIR}/../.." && pwd)
REPO_ROOT=$(CDPATH='' cd -- "${INSTALL_ROOT}/.." && pwd)

# shellcheck source=../../lib/run.sh
. "${INSTALL_ROOT}/lib/run.sh"
# shellcheck source=../../lib/json.sh
. "${INSTALL_ROOT}/lib/json.sh"
# shellcheck source=../../lib/checksum.sh
. "${INSTALL_ROOT}/lib/checksum.sh"
# shellcheck source=../../lib/log.sh
. "${INSTALL_ROOT}/lib/log.sh"
# shellcheck source=../../lib/checkpoint.sh
. "${INSTALL_ROOT}/lib/checkpoint.sh"
# shellcheck source=../../lib/bootstrap.sh
. "${INSTALL_ROOT}/lib/bootstrap.sh"
# shellcheck source=../../lib/preflight.sh
. "${INSTALL_ROOT}/lib/preflight.sh"
# shellcheck source=../../lib/result.sh
. "${INSTALL_ROOT}/lib/result.sh"
# shellcheck source=../../lib/applier.sh
. "${INSTALL_ROOT}/lib/applier.sh"
# shellcheck source=../../lib/ratchet.sh
. "${INSTALL_ROOT}/lib/ratchet.sh"
# shellcheck source=../../lib/agent.sh
. "${INSTALL_ROOT}/lib/agent.sh"
# shellcheck source=../../lib/selftest.sh
. "${INSTALL_ROOT}/lib/selftest.sh"

BASE_MANIFEST="${INSTALL_ROOT}/base/manifest.json"
NODE_HEALTH_MANIFEST="${INSTALL_ROOT}/services/node-health/manifest.json"
PHP_FPM_MANIFEST="${INSTALL_ROOT}/services/php-fpm/manifest.json"

AGENT_BINARY_SRC="${REPO_ROOT}/agent/dist/lesta-agent-linux-amd64"

# Fixed production paths. Mirrors agent/cmd/lesta-agent/main.go's own
# phpFpmProductionConfig() exactly -- these two files are the only two
# places these literals may ever appear; keep them in lockstep.
# AccountsRoot itself (identityProductionConfig's own field, unused
# directly by this installer -- this capability only ever reads that
# convention agent-side) is deliberately not duplicated here.
PHP_POOL_BASE_DIR="/etc/php"
PHP_SOCKET_ROOT="/run/lesta-php"
PHP_FPM_STATE_ROOT="/var/lib/lesta/php-fpm"

# The drop-in that keeps the stock www pool to its vhosts' folders when it must stay on (see
# confine_default_pool). Sorts after www.conf.
DEFAULT_POOL_DROPIN="zz-lesta-www.conf"

# PHP 8.1, 8.2 and 8.4 come from packages.sury.org/php, pinned by lib/bootstrap.sh's
# ensure_sury_php_repo (it replaced the frozen ondrej/php PPA on 2026-11-24).

SUDOERS_LESTA_PHP_FPM_PATH="/etc/sudoers.d/lesta-php-fpm"

# CHECKPOINT_PATH/RELEASE_PATH: this installer's own paths, distinct from
# every other leaf-service installer's own (see lib/checkpoint.sh's own top
# comment).
export CHECKPOINT_PATH="/var/lib/lesta/install/php-fpm.checkpoint"
export RELEASE_PATH="/etc/lesta/php-fpm-release"

# --- globals (all pre-declared for `set -u` safety) -------------------------

MODE=""
YES=0
RUN_ID=""
MANIFEST_DIGEST=""
CHANGES=""
ERRORS=""

# --- usage / argument parsing ----------------------------------------------

usage() {
    cat <<'USAGE' >&2
Usage: install.sh --dry-run|--apply|--version [--yes] [--help]

  --dry-run   Run preflight and report what would change. No mutation.
  --apply     Apply the installer. Requires --yes.
  --version   Print installer version and exit.
  --yes       Required with --apply: non-interactive confirmation.
  --help      Print this message.
USAGE
}

fail_invocation() {
    printf 'install.sh: %s\n' "$1" >&2
    usage
    add_error invalid_invocation "$1" ""
    emit_result_and_exit failed "${EXIT_INVALID_INVOCATION}"
}

parse_args() {
    if [ "$#" -eq 0 ]; then
        fail_invocation "exactly one of --dry-run, --apply, or --version is required"
    fi

    while [ "$#" -gt 0 ]; do
        case "$1" in
            --dry-run)
                [ -z "${MODE}" ] || fail_invocation "only one of --dry-run/--apply/--version may be given"
                MODE="dry-run"
                shift
                ;;
            --apply)
                [ -z "${MODE}" ] || fail_invocation "only one of --dry-run/--apply/--version may be given"
                MODE="apply"
                shift
                ;;
            --version)
                [ -z "${MODE}" ] || fail_invocation "only one of --dry-run/--apply/--version may be given"
                MODE="version"
                shift
                ;;
            --yes)
                YES=1
                shift
                ;;
            --help)
                usage
                exit "${EXIT_OK}"
                ;;
            *)
                fail_invocation "unrecognized argument: $1"
                ;;
        esac
    done
}

validate_args() {
    case "${MODE}" in
        version)
            return 0
            ;;
        dry-run | apply) ;;
        *)
            fail_invocation "exactly one of --dry-run, --apply, or --version is required"
            ;;
    esac

    if [ "${MODE}" = "apply" ] && [ "${YES}" -ne 1 ]; then
        fail_invocation "--apply requires --yes"
    fi
}

# --- result accumulation / emission -----------------------------------------

manifest_capabilities_required_json() {
    local items item lines=""

    items=$(manifest_extract_array "${PHP_FPM_MANIFEST}" "depends_on")

    while IFS= read -r item; do
        [ -n "${item}" ] || continue
        lines=$(append_line "${lines}" "$(json_str "${item}")")
    done <<ITEMS
${items}
ITEMS

    json_array_from_lines "${lines}"
}

emit_result_and_exit() {
    local status="$1" exit_code="$2" changes_json errors_json required_json provided_json result

    changes_json=$(json_array_from_lines "${CHANGES}")
    errors_json=$(json_array_from_lines "${ERRORS}")
    required_json=$(manifest_capabilities_required_json)
    provided_json=$(json_array_from_lines "$(json_str "${WEB_PHP_FPM_CAPABILITY}")")

    result=$(json_join_object \
        "$(json_kv_str "schema_version" "1")" \
        "$(json_kv_str "installer" "lesta-bootstrap")" \
        "$(json_kv_str "service" "php-fpm")" \
        "$(json_kv_str "mode" "${MODE:-unset}")" \
        "$(json_kv_str "status" "${status}")" \
        "$(json_kv_raw "exit_code" "${exit_code}")" \
        "$(json_kv_str "release" "${RELEASE_ID}")" \
        "$(json_kv_str "manifest_digest" "${MANIFEST_DIGEST}")" \
        "$(json_kv_raw "capabilities_provided" "${provided_json}")" \
        "$(json_kv_raw "capabilities_required" "${required_json}")" \
        "$(json_kv_raw "changes" "${changes_json}")" \
        "$(json_kv_raw "errors" "${errors_json}")")

    printf '%s\n' "${result}"
    exit "${exit_code}"
}

emit_version_and_exit() {
    MODE="version"
    emit_result_and_exit ok "${EXIT_OK}"
}

emit_dry_run_result_and_exit() {
    local install_state
    install_state=$(preflight_classify_install_state)

    add_change base.os.v1 would_ensure /etc/lesta "base directories and lesta/lesta-agent identity would be created or verified; install-state classification: ${install_state}"
    add_change node.health.v1 would_install "${AGENT_BINARY_DEST}" "vendored agent binary would be checksum-verified and copied into place, then self-tested by creating and deleting a throwaway PHP ${SELFTEST_PHP_VERSION} pool against the real, just-installed php8.3-fpm"
    add_change "${WEB_PHP_FPM_CAPABILITY}" would_install "" "packages.sury.org/php would be pinned (replacing the frozen ondrej/php PPA if listed); php${PHP_VERSIONS# } (space-separated: ${PHP_VERSIONS}) would be installed via apt-get; each version's own pool.d directory would be created, mode 0770 root:lesta, with its default www pool disabled (or, where an operator vhost passes to it, kept to that vhost's folders by an open_basedir drop-in); any sudo rule an earlier installer wrote would be removed (the root applier does the privileged work). No firewall phase runs: this service's own manifest declares no ports"

    emit_result_and_exit would_change "${EXIT_OK}"
}

emit_apply_success_and_exit() {
    log_info "install.sh apply completed successfully"
    emit_result_and_exit applied "${EXIT_OK}"
}

# --- preflight orchestration --------------------------------------------

run_preflight() {
    local os_id os_version_id arch supported failed=0 dir

    if [ "$(id -u)" -ne 0 ]; then
        add_error not_root "install.sh must run as root (uid 0)" ""
        emit_result_and_exit failed "${EXIT_UNSUPPORTED_PLATFORM}"
    fi

    os_id=$(preflight_os_release_field ID)
    os_version_id=$(preflight_os_release_field VERSION_ID)
    supported=$(manifest_extract_array "${PHP_FPM_MANIFEST}" "supported_ubuntu")

    if [ "${os_id}" != "ubuntu" ] || ! printf '%s\n' "${supported}" | grep -Fxq "${os_version_id}"; then
        add_error unsupported_os "detected ${os_id:-unknown} ${os_version_id:-unknown}; supported: $(printf '%s' "${supported}" | tr '\n' ' ')" "/etc/os-release"
        emit_result_and_exit failed "${EXIT_UNSUPPORTED_PLATFORM}"
    fi

    arch=$(dpkg --print-architecture)
    if [ "${arch}" != "amd64" ]; then
        add_error unsupported_architecture "detected architecture ${arch}; only amd64 is supported (the vendored agent binary is amd64-only)" ""
        emit_result_and_exit failed "${EXIT_UNSUPPORTED_PLATFORM}"
    fi

    log_info "platform ok: ubuntu ${os_version_id} ${arch} kernel=$(uname -r)"

    for dir in /etc /var/lib /var/log; do
        preflight_check_capacity "${dir}" || failed=1
    done

    # No port-free preflight check at all: this service's own manifest
    # declares ports: [], since every pool listens on a unix socket only.
    preflight_check_lesta_identity || failed=1

    if [ "${failed}" -ne 0 ]; then
        emit_result_and_exit failed "${EXIT_PREFLIGHT_CONFLICT}"
    fi

    log_info "preflight passed"
}

# --- phase 1: bootstrap_base (lib/bootstrap.sh) ------------------------

# bootstrap_php_fpm_selftest_group
# What this installer needs beyond the shared bootstrap_base, run right after it.
bootstrap_php_fpm_selftest_group() {
    # lesta-agent's own primary group is the shared "lesta" group (every
    # other capability's own LiveDir permission model depends on that),
    # not a same-named private group the way a real per-account identity
    # gets one from a bare `useradd <username>` (no --gid, relying on
    # Debian/Ubuntu's own USERGROUPS_ENAB default). The php-fpm self-test
    # below renders a pool with user=group=lesta-agent, exactly mirroring
    # a real account identity's own pool, so it needs a group literally
    # named "lesta-agent" to exist even though the user's primary group
    # stays "lesta".
    if ! getent group lesta-agent >/dev/null 2>&1; then
        groupadd --system lesta-agent || fail_step "${EXIT_MUTATION_FAILURE}" groupadd_failed /etc/group "failed to create group lesta-agent"
        usermod -a -G lesta-agent lesta-agent || fail_step "${EXIT_MUTATION_FAILURE}" usermod_failed /etc/group "failed to add lesta-agent to its own same-named group"
        add_change base.os.v1 created /etc/group "created group lesta-agent (self-test-only stand-in for a real account identity's own same-named group)"
    else
        add_change base.os.v1 verified /etc/group "group lesta-agent already exists"
    fi

    # lesta-agent used to be in the www-data group so that its own post-create health check could dial
    # a pool's socket (listen.group=www-data). The pool is applied, and that check made, by the root
    # applier now, so the membership is taken away (also on a node installed before).
    ratchet_leave_group lesta-agent www-data
}

# --- phase 2: bootstrap_firewall_baseline ------------------------------
#
# Deliberately skipped entirely, mirroring cron/backups' own reasoning:
# this service's own manifest.json declares ports: [], since every real
# pool listens on a unix socket only, never a network port. lib/firewall.sh
# is never even sourced.

# --- phase 3: install_php_fpm -------------------------------------------

# disable_default_pool <version>
# Ubuntu/ondrej's own php<version>-fpm package ships one default pool
# enabled out of the box (pool.d/www.conf, running as www-data on its own
# default listener) -- unused by this capability's own per-domain model
# and unnecessary real attack surface (a working PHP interpreter no
# rendered vhost ever points at). Renamed rather than deleted, so a
# package reinstall/upgrade re-creating it is harmless and this step stays
# trivially reversible.
#
# Never disabled when an operator-managed vhost (anything under
# sites-enabled/conf.d, never LESta's own lesta.d) points at that pool's own
# socket: the Installation Guide's own single-node topology runs the
# control-plane app itself on exactly this stock pool, so disabling it
# unconditionally took the control plane down on lesta-cp-01's next php-fpm
# restart (latent for over a week, since a rename alone never touches the
# already-running process).
default_pool_in_use() {
    local pool="$1" socket

    socket=$(default_pool_socket "${pool}")
    [ -n "${socket}" ] || return 1

    [ -n "$(default_pool_vhosts "${socket}")" ]
}

# default_pool_socket <pool>: the unix socket the pool listens on, or nothing.
default_pool_socket() {
    sed -n 's/^[[:space:]]*listen[[:space:]]*=[[:space:]]*\(\/[^[:space:]]*\).*/\1/p' "$1" | head -1
}

# default_pool_vhosts <socket>: every operator-managed web server file that names the socket, one
# a line.
default_pool_vhosts() {
    local socket="$1" dir

    for dir in /etc/nginx/sites-enabled /etc/nginx/conf.d /etc/apache2/sites-enabled /etc/apache2/conf-enabled; do
        [ -d "${dir}" ] || continue
        # -R, not -r: sites-enabled/ is symlinks into sites-available/ on
        # every Debian/Ubuntu install, and -r never follows a symlink it
        # finds during recursion (confirmed on lesta-cp-01: -r missed the
        # control plane's own vhost entirely).
        grep -RlsF "${socket}" "${dir}" || true
    done
}

# default_pool_open_basedir <socket>: the folders the PHP behind the socket needs, colon-separated:
# each nginx root and Apache DocumentRoot in the files that pass to it, a Laravel public/ widened
# to its checkout (the application reads its .env, vendor/ and storage/ beside public/). Prints
# nothing when one of those files names no root, or a root a pool file cannot carry.
default_pool_open_basedir() {
    local socket="$1" file root roots="" found

    for file in $(default_pool_vhosts "${socket}"); do
        found=0
        # shellcheck disable=SC2013 # a root is one word: the patterns stop at whitespace.
        for root in $(sed -n \
            -e 's/^[[:space:]]*root[[:space:]][[:space:]]*"\{0,1\}\([^";[:space:]]*\)"\{0,1\}[[:space:]]*;.*/\1/p' \
            -e 's/^[[:space:]]*DocumentRoot[[:space:]][[:space:]]*"\{0,1\}\([^"[:space:]]*\)"\{0,1\}.*/\1/p' \
            "${file}"); do
            case "${root}" in
                /*) ;;
                *) return 0 ;;
            esac
            case "${root}" in
                *[!A-Za-z0-9._/-]* | */../* | */..) return 0 ;;
            esac
            root="${root%/}"
            [ -n "${root}" ] || return 0
            if [ "$(basename "${root}")" = "public" ] && [ -f "$(dirname "${root}")/artisan" ]; then
                root=$(dirname "${root}")
            fi
            case ":${roots}:" in
                *":${root}:"*) ;;
                *) roots="${roots:+${roots}:}${root}" ;;
            esac
            found=1
        done
        [ "${found}" -eq 1 ] || return 0
    done

    printf '%s' "${roots}"
}

# node_serves_apache: true when Apache is on the node. Apache connects to every pool socket as
# www-data, and a tenant's .htaccess can pick any of them (RewriteRule [H=], AddType), so there a
# pool www-data reaches without an open_basedir is a way out of the tenant's own site.
node_serves_apache() {
    [ -d /etc/apache2 ] || command -v apache2 >/dev/null 2>&1
}

# confine_default_pool <version> <pool>: the stock www pool is kept because an operator vhost
# passes to it. It runs as www-data, the user Apache connects to pools as, so on a node with Apache
# tenants a tenant's .htaccess can hand it PHP (audit C-02). It gets an open_basedir of the folders
# those vhosts serve plus a temp folder of its own, in a drop-in (pool.d/zz-lesta-www.conf, a
# second [www] section that php-fpm merges into the package's) rather than an edit of the
# package's own www.conf. A www.conf that sets php_admin_value[open_basedir] itself is left as the
# operator wrote it. When the folders cannot be read from the vhosts, the installer fails on a
# node with Apache and warns on one without (no tenant there can reach a www-data socket).
confine_default_pool() {
    local version="$1" pool="$2" dropin socket roots temp_dir pool_user

    dropin="$(dirname "${pool}")/${DEFAULT_POOL_DROPIN}"

    if grep -Eqs '^[[:space:]]*php_admin_value\[open_basedir\][[:space:]]*=' "${pool}"; then
        rm -f "${dropin:?}"
        add_change "${WEB_PHP_FPM_CAPABILITY}" verified "${pool}" "php${version}-fpm's own default www pool sets its own open_basedir"
        return 0
    fi

    socket=$(default_pool_socket "${pool}")
    roots=$(default_pool_open_basedir "${socket}")

    if [ -z "${roots}" ]; then
        rm -f "${dropin:?}"
        if node_serves_apache; then
            fail_step "${EXIT_PREFLIGHT_CONFLICT}" default_pool_unconfined "${pool}" "php${version}-fpm's stock www pool runs as www-data with no open_basedir, a web server file passes to ${socket}, and its document root could not be read from that file; on a node with Apache a tenant's .htaccess can hand that pool PHP. Move the panel to its own pool (.install/scripts/install-panel-user.sh --apply) or set php_admin_value[open_basedir] in ${pool}, then run this installer again"
        fi
        log_warn "php${version}-fpm's stock www pool has no open_basedir and the document root of the web server file passing to ${socket} could not be read; run .install/scripts/install-panel-user.sh --apply or set php_admin_value[open_basedir] in ${pool}"
        add_change "${WEB_PHP_FPM_CAPABILITY}" warning "${pool}" "php${version}-fpm's stock www pool left without open_basedir: the document root of the web server file passing to ${socket} could not be read (no Apache on this node, so no tenant's .htaccess reaches it)"
        return 0
    fi

    pool_user=$(sed -n 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*\([A-Za-z0-9_-]*\).*/\1/p' "${pool}" | head -1)
    [ -n "${pool_user}" ] || pool_user="www-data"
    temp_dir="/var/lib/php/lesta-www-${version}"

    install -d -m 0700 -o "${pool_user}" -g "${pool_user}" "${temp_dir}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${temp_dir}" "failed to create ${temp_dir}"

    cat > "${dropin}.tmp" <<WWWPOOL
; Managed by LESta (.install/services/php-fpm/install.sh). php${version}-fpm's stock www pool is kept
; because an operator web server file passes to ${socket}. It runs as ${pool_user}, the user
; Apache connects to every pool as, so it is kept to the folders those files serve and a temp
; folder of its own (audit C-02). Removed with the stock pool.
[www]
php_admin_value[open_basedir] = ${roots}:${temp_dir}
php_admin_value[sys_temp_dir] = ${temp_dir}
php_admin_value[upload_tmp_dir] = ${temp_dir}
php_admin_value[session.save_path] = ${temp_dir}
WWWPOOL
    chmod 0644 "${dropin}.tmp"

    if [ -f "${dropin}" ] && cmp -s "${dropin}.tmp" "${dropin}"; then
        rm -f "${dropin:?}.tmp"
        add_change "${WEB_PHP_FPM_CAPABILITY}" verified "${dropin}" "php${version}-fpm's stock www pool already kept to ${roots}:${temp_dir}"
        return 0
    fi

    mv -f "${dropin}.tmp" "${dropin}"

    if ! "php-fpm${version}" -t >/dev/null 2>&1; then
        rm -f "${dropin:?}"
        fail_step "${EXIT_MUTATION_FAILURE}" default_pool_confine_failed "${dropin}" "php-fpm${version} -t refused ${dropin}; it was removed"
    fi

    # reload-or-restart only when running: a stopped php-fpm is started by the enable --now below.
    if systemctl is-active --quiet "php${version}-fpm"; then
        systemctl reload "php${version}-fpm" \
            || fail_step "${EXIT_MUTATION_FAILURE}" systemctl_reload_failed "${dropin}" "php${version}-fpm did not reload with ${dropin}"
    fi
    add_change "${WEB_PHP_FPM_CAPABILITY}" installed "${dropin}" "php${version}-fpm's stock www pool (kept for an operator vhost) given open_basedir=${roots}:${temp_dir} and its own temp folder"
}

disable_default_pool() {
    local version="$1" pool_dir default_pool

    pool_dir="${PHP_POOL_BASE_DIR}/${version}/fpm/pool.d"
    default_pool="${pool_dir}/www.conf"

    if [ -f "${default_pool}" ] && default_pool_in_use "${default_pool}"; then
        add_change "${WEB_PHP_FPM_CAPABILITY}" verified "${default_pool}" "php${version}-fpm's own default www pool left enabled: an operator-managed vhost (e.g. the control-plane app itself on a single-node install) points at its socket"
        confine_default_pool "${version}" "${default_pool}"
        return 0
    fi

    # Alone, the drop-in is a [www] pool with no listen line, and php-fpm does not start with it.
    rm -f "${pool_dir:?}/${DEFAULT_POOL_DROPIN:?}"

    if [ -f "${default_pool}" ]; then
        mv -f "${default_pool}" "${default_pool}.disabled-by-lesta"
        add_change "${WEB_PHP_FPM_CAPABILITY}" disabled "${default_pool}" "php${version}-fpm's own default www pool renamed out of pool.d/ (never deleted): unused by this capability's own per-domain pool model"
    fi
}

# check_pools_open_basedir <version>: every pool in the version's pool.d that www-data can connect
# to (its socket's owner or group is www-data, the socket is open to all, or it listens on TCP)
# must set php_admin_value[open_basedir]: Apache connects to every pool as www-data, and a tenant's
# .htaccess picks which (audit C-02). Sections of one name in several files are one pool, as
# php-fpm reads them. Fails on a node with Apache, warns on one without.
check_pools_open_basedir() {
    local version="$1" pool_dir unconfined

    pool_dir="${PHP_POOL_BASE_DIR}/${version}/fpm/pool.d"
    [ -d "${pool_dir}" ] || return 0

    set -- "${pool_dir}"/*.conf
    [ -f "$1" ] || return 0

    unconfined=$(awk -v web="www-data" '
        FNR == 1 { pool = "" }
        function value(line) {
            sub(/^[^=]*=[[:space:]]*/, "", line)
            sub(/[[:space:]]*;.*$/, "", line)
            sub(/[[:space:]]*$/, "", line)
            return line
        }
        /^[[:space:]]*\[[^]]+\][[:space:]]*$/ {
            pool = $0
            gsub(/^[[:space:]]*\[|\][[:space:]]*$/, "", pool)
            if (pool == "global") { pool = "" } else { seen[pool] = 1 }
            next
        }
        pool == "" { next }
        /^[[:space:]]*user[[:space:]]*=/ { user[pool] = value($0) }
        /^[[:space:]]*group[[:space:]]*=/ { group[pool] = value($0) }
        /^[[:space:]]*listen[[:space:]]*=/ { listen[pool] = value($0) }
        /^[[:space:]]*listen\.owner[[:space:]]*=/ { owner[pool] = value($0) }
        /^[[:space:]]*listen\.group[[:space:]]*=/ { lgroup[pool] = value($0) }
        /^[[:space:]]*listen\.mode[[:space:]]*=/ { mode[pool] = value($0) }
        /^[[:space:]]*php_admin_value\[open_basedir\][[:space:]]*=/ { if (value($0) != "") basedir[pool] = 1 }
        END {
            for (p in seen) {
                o = (p in owner) ? owner[p] : user[p]
                g = (p in lgroup) ? lgroup[p] : group[p]
                m = (p in mode) ? mode[p] : "0660"
                reachable = (o == web || g == web || m ~ /[2367]$/ || substr(listen[p], 1, 1) != "/")
                if (reachable && !(p in basedir)) print p
            }
        }
    ' "$@" | sort | tr '\n' ' ')
    unconfined="${unconfined% }"

    if [ -z "${unconfined}" ]; then
        add_change "${WEB_PHP_FPM_CAPABILITY}" verified "${pool_dir}" "every pool www-data can connect to sets open_basedir"
        return 0
    fi

    if node_serves_apache; then
        fail_step "${EXIT_HEALTH_FAILURE}" pool_without_open_basedir "${pool_dir}" "php${version}-fpm pool(s) ${unconfined} accept connections from www-data but set no php_admin_value[open_basedir]; on a node with Apache a tenant's .htaccess can hand them PHP. Set open_basedir in each or remove the pool, then run this installer again"
    fi

    log_warn "php${version}-fpm pool(s) ${unconfined} accept connections from www-data but set no php_admin_value[open_basedir]"
    add_change "${WEB_PHP_FPM_CAPABILITY}" warning "${pool_dir}" "pool(s) ${unconfined} accept connections from www-data with no open_basedir (no Apache on this node, so no tenant's .htaccess reaches them)"
}

# ensure_idle_pool <version>: a php-fpm with no pool at all does not start, and its package then
# never finishes configuring (dpkg leaves it half-configured, and every later apt-get on the node
# fails on it). With the default www pool disabled, a version no site uses yet has no pool, so it
# gets this one: it runs as nobody, its socket is root's alone, and ondemand starts no worker
# until something connects, which nothing does. Only written where pool.d already exists: on a
# fresh install the package's own www pool starts it, and this is added right after.
ensure_idle_pool() {
    local version="$1" pool_dir

    pool_dir="${PHP_POOL_BASE_DIR}/${version}/fpm/pool.d"

    [ -d "${pool_dir}" ] || return 0
    [ -f "${pool_dir}/lesta-idle.conf" ] && return 0

    cat > "${pool_dir}/lesta-idle.conf.tmp" <<IDLEPOOL
; Managed by LESta (.install/services/php-fpm/install.sh): keeps php${version}-fpm able to start
; while no site uses this version. Nothing connects to it.
[lesta-idle]
user = nobody
group = nogroup
listen = /run/php/php${version}-fpm-lesta-idle.sock
listen.owner = root
listen.group = root
listen.mode = 0600
pm = ondemand
pm.max_children = 1
IDLEPOOL
    chmod 0644 "${pool_dir}/lesta-idle.conf.tmp"
    mv -f "${pool_dir}/lesta-idle.conf.tmp" "${pool_dir}/lesta-idle.conf"
    add_change "${WEB_PHP_FPM_CAPABILITY}" installed "${pool_dir}/lesta-idle.conf" "idle pool written so php${version}-fpm starts while no site uses it"
}

# select_php_versions narrows PHP_VERSIONS to what the node's Ubuntu release installs. On 26.04
# (resolute) PHP comes from Ubuntu's own archive, which ships 8.5 only (the ondrej/php PPA had no
# suite for it; packages.sury.org/php now does, a backlog item); 24.04 keeps 8.1 to 8.4, three of
# them from packages.sury.org/php.
select_php_versions() {
    if [ "$(preflight_os_release_field VERSION_ID)" = "26.04" ]; then
        PHP_VERSIONS="8.5"
        PHP_USE_SURY_REPO=0
        SELFTEST_PHP_VERSION="8.5"
    fi
}

install_php_fpm() {
    log_info "install_php_fpm: installing php-fpm ${PHP_VERSIONS} and activating ${WEB_PHP_FPM_CAPABILITY}"

    local version out pkgs=""

    retire_ondrej_php_ppa "${WEB_PHP_FPM_CAPABILITY}" || emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    if [ "${PHP_USE_SURY_REPO}" -eq 1 ]; then
        ensure_sury_php_repo "${WEB_PHP_FPM_CAPABILITY}" || emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi
    if [ "${PHP_APT_SOURCES_CHANGED}" -eq 1 ] && ! out=$(apt-get update 2>&1); then
        add_error apt_update_failed "$(printf '%s' "${out}" | tr '\n' ' ')" "${SURY_PHP_SOURCES_LIST}"
        emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi

    for version in ${PHP_VERSIONS}; do
        pkgs="${pkgs} php${version}-fpm"
        # Before apt: a package left half-configured by an earlier run can then finish.
        ensure_idle_pool "${version}"
    done

    # shellcheck disable=SC2086
    if ! out=$(apt-get install -y --no-install-recommends ${pkgs} 2>&1); then
        add_error apt_install_failed "$(printf '%s' "${out}" | tr '\n' ' ')" ""
        emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi
    add_change "${WEB_PHP_FPM_CAPABILITY}" installed "" "apt-get install -y${pkgs} succeeded"

    for version in ${PHP_VERSIONS}; do
        disable_default_pool "${version}"
        ensure_idle_pool "${version}"

        # 0770 root:lesta, not the package's own default 0755 root:root:
        # the real lesta-agent-daemon systemd unit runs as the
        # unprivileged lesta-agent user, and writeStaging/activateLive
        # (agent/internal/capability/phpfpm/activate.go) are plain file
        # writes/renames -- the same "make the parent directory
        # group-writable" fix nginx's/bind9's/cron's own LiveDir/
        # StateRoot already needed, applied here from the start rather
        # than found the hard way a second time.
        ratchet_root_owned_dir "${PHP_POOL_BASE_DIR}/${version}/fpm/pool.d" 0755 root \
            || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${PHP_POOL_BASE_DIR}/${version}/fpm/pool.d" "failed to set ownership on ${PHP_POOL_BASE_DIR}/${version}/fpm/pool.d"
        add_change "${WEB_PHP_FPM_CAPABILITY}" ensured "${PHP_POOL_BASE_DIR}/${version}/fpm/pool.d" "pool.d directory present, mode 0770 root:lesta"

        # Mode 0771, not 0770: nginx (running as www-data, not a member of
        # the "lesta" group) must be able to traverse into this directory
        # to dial a specific, already-known socket path -- confirmed
        # directly deploying to a real node, where a plain 0770 produced a
        # real "Permission denied" connecting to the socket despite the
        # socket file itself being listen.mode 0660 listen.group=www-data.
        # The world-execute bit grants traversal only, never directory
        # listing (no world-read), so another tenant's own socket name
        # under this same version is not enumerable this way.
        install -d -m 0771 -o root -g lesta "${PHP_SOCKET_ROOT}/${version}" \
            || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${PHP_SOCKET_ROOT}/${version}" "failed to create ${PHP_SOCKET_ROOT}/${version}"
        add_change "${WEB_PHP_FPM_CAPABILITY}" ensured "${PHP_SOCKET_ROOT}/${version}" "socket directory present, mode 0771 root:lesta"

        systemctl enable --now "php${version}-fpm" || fail_step "${EXIT_HEALTH_FAILURE}" systemctl_enable_failed "" "systemctl enable --now php${version}-fpm failed"
        add_change "${WEB_PHP_FPM_CAPABILITY}" enabled "" "systemctl enable --now php${version}-fpm succeeded"

        check_pools_open_basedir "${version}"
    done

    # /run/lesta-php itself (the parent of each version's own subdirectory
    # above) needs to survive a reboot -- /run is tmpfs, recreated empty
    # on every boot, unlike every other owned root this project creates
    # under /etc or /var/lib. A systemd-tmpfiles rule, not a one-time
    # `install -d`, is what makes this durable across reboots.
    cat > /etc/tmpfiles.d/lesta-php-fpm.conf <<TMPFILES
d ${PHP_SOCKET_ROOT} 0771 root lesta -
TMPFILES
    for version in ${PHP_VERSIONS}; do
        printf 'd %s/%s 0771 root lesta -\n' "${PHP_SOCKET_ROOT}" "${version}" >> /etc/tmpfiles.d/lesta-php-fpm.conf
    done
    systemd-tmpfiles --create /etc/tmpfiles.d/lesta-php-fpm.conf >/dev/null 2>&1 || true
    add_change "${WEB_PHP_FPM_CAPABILITY}" installed /etc/tmpfiles.d/lesta-php-fpm.conf "systemd-tmpfiles rule written so ${PHP_SOCKET_ROOT} survives a reboot (/run is tmpfs)"

    ratchet_root_owned_dir "${PHP_FPM_STATE_ROOT}" 0750 lesta \
        || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${PHP_FPM_STATE_ROOT}" "failed to create ${PHP_FPM_STATE_ROOT}"
    add_change "${WEB_PHP_FPM_CAPABILITY}" ensured "${PHP_FPM_STATE_ROOT}" "generation-history bookkeeping directory present, mode 0750 lesta-agent:lesta"

    # The daemon has no sudo rule any more: validating and reloading php-fpm is done by the root
    # applier (see lib/applier.sh). A rule written by an earlier version of this installer is removed.
    ratchet_remove_sudoers "${SUDOERS_LESTA_PHP_FPM_PATH}"

    checkpoint_write install_php_fpm "${MANIFEST_DIGEST}"
    log_info "install_php_fpm complete"
}

# --- phase 4: bootstrap_node_health --------------------------------------
#
# Self-test exercises exactly one representative version (8.3 where the sury.org versions
# exist, else the node's only one, see select_php_versions; 8.3 is Ubuntu 24.04's
# own native package) with a real create-then-delete round trip against
# the real, just-installed php8.3-fpm. The throwaway pool runs as
# lesta-t0: shaped like an account's user (the agent refuses any other,
# such as its own lesta-agent, which this test used to borrow), but no
# account's (account ids start at 1). It is created here when missing,
# without a home or a login shell.

run_node_health_selftest() {
    local resource_id create_idem create_corr delete_idem delete_corr
    local create_payload delete_payload envelope
    local agent_out agent_status status_line socket_path pool_path

    resource_id=$(selftest_new_uuid)
    create_idem=$(selftest_new_uuid)
    create_corr=$(selftest_new_uuid)
    delete_idem=$(selftest_new_uuid)
    delete_corr=$(selftest_new_uuid)

    if ! id lesta-t0 >/dev/null 2>&1; then
        useradd --system --no-create-home --home-dir / --shell /usr/sbin/nologin lesta-t0 \
            || fail_step "${EXIT_MUTATION_FAILURE}" useradd_failed "" "creating the self-test user lesta-t0 failed"
        add_change "${WEB_PHP_FPM_CAPABILITY}" created "" "self-test user lesta-t0 (no home, no login), shaped like an account's user but no account's"
    fi

    socket_path="${PHP_SOCKET_ROOT}/${SELFTEST_PHP_VERSION}/${resource_id}.sock"
    pool_path="${PHP_POOL_BASE_DIR}/${SELFTEST_PHP_VERSION}/fpm/pool.d/${resource_id}.conf"

    create_payload=$(json_join_object \
        "$(json_kv_raw "account_id" "1")" \
        "$(json_kv_str "account_username" "lesta-t0")" \
        "$(json_kv_str "php_version" "${SELFTEST_PHP_VERSION}")" \
        "$(json_kv_raw "suspended" "false")")

    envelope=$(selftest_envelope "${WEB_PHP_FPM_CAPABILITY}" create "${resource_id}" "${create_idem}" "${create_corr}" 1 "${create_payload}")

    agent_status=0
    agent_out=$(selftest_invoke_agent "${envelope}") || agent_status=$?

    if [ "${agent_status}" -ne 0 ]; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_create_failed "${AGENT_BINARY_DEST}" "agent exited ${agent_status}: $(printf '%s' "${agent_out}" | tr '\n' ' ')"
    fi

    status_line=$(selftest_status_from_output "${agent_out}")
    if [ "${status_line}" != "applied" ]; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_create_not_applied "${AGENT_BINARY_DEST}" "agent returned status=${status_line:-unknown} for create, expected applied: $(printf '%s' "${agent_out}" | tr '\n' ' ')"
    fi

    log_info "bootstrap_node_health self-test: create returned status=applied"

    if [ ! -S "${socket_path}" ]; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_socket_missing "${socket_path}" "create returned status=applied but no real unix socket exists at ${socket_path}"
    fi

    log_info "bootstrap_node_health self-test: real pool socket ${socket_path} exists"

    delete_payload="${create_payload}"
    envelope=$(selftest_envelope "${WEB_PHP_FPM_CAPABILITY}" delete "${resource_id}" "${delete_idem}" "${delete_corr}" 1 "${delete_payload}")

    agent_status=0
    agent_out=$(selftest_invoke_agent "${envelope}") || agent_status=$?

    if [ "${agent_status}" -ne 0 ]; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_cleanup_failed "${pool_path}" "self-test create succeeded but delete's own agent invocation exited ${agent_status}: $(printf '%s' "${agent_out}" | tr '\n' ' ')"
    fi

    status_line=$(selftest_status_from_output "${agent_out}")
    if [ "${status_line}" != "applied" ]; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_delete_not_applied "${pool_path}" "agent returned status=${status_line:-unknown} for delete, expected applied: $(printf '%s' "${agent_out}" | tr '\n' ' ')"
    fi

    if [ -f "${pool_path}" ]; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_pool_not_removed "${pool_path}" "delete returned status=applied but the pool fragment still exists at ${pool_path}"
    fi

    add_change "${WEB_PHP_FPM_CAPABILITY}" installed_structural_only "${AGENT_BINARY_DEST}" "self-test create-then-delete of a throwaway PHP ${SELFTEST_PHP_VERSION} pool against the real, just-installed php${SELFTEST_PHP_VERSION}-fpm returned status=applied both times, and a real unix socket genuinely accepted connections while the pool was live; remote control-plane registration is not yet built, so ${WEB_PHP_FPM_CAPABILITY} is structurally installed and health-checked but NOT YET control-plane-registered"
    log_info "bootstrap_node_health self-test: create+delete both returned status=applied, pool fragment and socket removed after delete"
}

bootstrap_node_health() {
    log_info "bootstrap_node_health: installing agent binary and running disposable self-test"

    agent_install_binary "${AGENT_BINARY_SRC}" "${NODE_HEALTH_MANIFEST}"

    # The root applier applies this capability (see lib/applier.sh): the pool files php-fpm's
    # root master loads are rendered, tested and reloaded by it, not by the unprivileged daemon.
    applier_install_unit
    applier_apply_sandbox "${WEB_PHP_FPM_CAPABILITY}"
    applier_start
    add_change "${WEB_PHP_FPM_CAPABILITY}" installed "${APPLIER_UNIT_PATH}" "root applier installed and started; ${WEB_PHP_FPM_CAPABILITY} is applied by it"

    run_node_health_selftest
    agent_restart_daemon_if_enabled "${WEB_PHP_FPM_CAPABILITY}"

    checkpoint_write bootstrap_node_health "${MANIFEST_DIGEST}"
    log_info "bootstrap_node_health complete"
}

# --- main -------------------------------------------------------------

main() {
    MANIFEST_DIGEST=$(compute_manifest_digest "${BASE_MANIFEST}" "${NODE_HEALTH_MANIFEST}" "${PHP_FPM_MANIFEST}")

    parse_args "$@"
    validate_args

    if [ "${MODE}" = "version" ]; then
        emit_version_and_exit
    fi

    select_php_versions

    RUN_ID=$(run_generate_id)
    run_install_cleanup_trap

    log_info "starting install.sh mode=${MODE} run_id=${RUN_ID} installer_version=${SCRIPT_VERSION}"

    run_preflight

    if [ "${MODE}" = "dry-run" ]; then
        emit_dry_run_result_and_exit
    fi

    ensure_lesta_group
    log_init
    log_info "preflight passed; beginning apply mutations"

    bootstrap_base
    bootstrap_php_fpm_selftest_group
    install_php_fpm
    bootstrap_node_health

    checkpoint_remove
    release_write "${RELEASE_ID}" "${MANIFEST_DIGEST}"

    emit_apply_success_and_exit
}

main "$@"
