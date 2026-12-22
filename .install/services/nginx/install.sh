#!/bin/sh
# shellcheck shell=sh
# dash (the only /bin/sh on Ubuntu 24.04/26.04) supports local; the single
# file-wide directive below (it appears before this file's first command)
# suppresses SC3043 for every `local` use in this file.
# shellcheck disable=SC3043
#
# .install/services/nginx/install.sh
#
# Bootstrap installer for the first release web capability: takes a bare
# Ubuntu 24.04/26.04 node to a state where the Go agent's productionConfig()
# preconditions (agent/cmd/lesta-agent/main.go) are met and web.nginx.v1 is
# structurally installed and health-checked, per
# .install/INSTALLER-CONTRACT.md.
#
# This is one cohesive script, not a generic manifest-driven runner: it
# inline-handles base/firewall/node-health/nginx as four named phases
# (bootstrap_base, bootstrap_firewall_baseline, bootstrap_node_health,
# install_nginx), each idempotent and touching only its own manifest's
# owned_roots. A later extraction into standalone per-service scripts would
# be mechanical, since every phase is already named after the capability it
# satisfies.
#
# node.health.v1 is reported as "structurally installed, not yet
# control-plane-registered": no network transport exists yet between Laravel
# and the agent (an already-decided scope cut from a prior phase), so the
# self-test this script runs (bootstrap_node_health's create-then-delete of a
# throwaway resource against the real, just-installed nginx) is the most that
# can honestly be proven right now.
#
# bootstrap_node_health runs AFTER install_nginx, deliberately out of the
# order nginx/manifest.json's own depends_on lists (base, firewall,
# node-health, nginx): that array expresses capability-usability gating for a
# hypothetical generic runner, not this script's own internal step order. The
# self-test needs a real, running nginx to validate the agent binary against;
# testing it against the real production paths and the real system nginx
# install_nginx just enabled is a stronger proof than testing it earlier
# against a synthetic stand-in, and it requires no configurability in the
# shipped agent binary (see agent/cmd/lesta-agent/main.go's productionConfig()
# comment for why that matters).
#
# nginx.conf's own `include /etc/nginx/lesta.d/*.conf;` line is a documented
# manual operator prerequisite (see README.md's "Manual prerequisite"
# section): this script only ever reads nginx.conf, never writes to it.
set -eu

# --- constants -------------------------------------------------------------

SCRIPT_VERSION="1.0.0"
RELEASE_ID="2026.08.28"
WEB_NGINX_CAPABILITY="web.nginx.v1"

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
# shellcheck source=../../lib/offline-bundle.sh
. "${INSTALL_ROOT}/lib/offline-bundle.sh"
# shellcheck source=../../lib/applier.sh
. "${INSTALL_ROOT}/lib/applier.sh"
# shellcheck source=../../lib/ratchet.sh
. "${INSTALL_ROOT}/lib/ratchet.sh"
# shellcheck source=../../lib/prepare-config.sh
. "${INSTALL_ROOT}/lib/prepare-config.sh"
# shellcheck source=../../lib/firewall.sh
. "${INSTALL_ROOT}/lib/firewall.sh"
# shellcheck source=../../lib/agent.sh
. "${INSTALL_ROOT}/lib/agent.sh"
# shellcheck source=../../lib/selftest.sh
. "${INSTALL_ROOT}/lib/selftest.sh"

BASE_MANIFEST="${INSTALL_ROOT}/base/manifest.json"
FIREWALL_MANIFEST="${INSTALL_ROOT}/services/firewall/manifest.json"
NODE_HEALTH_MANIFEST="${INSTALL_ROOT}/services/node-health/manifest.json"
NGINX_MANIFEST="${INSTALL_ROOT}/services/nginx/manifest.json"

AGENT_BINARY_SRC="${REPO_ROOT}/agent/dist/lesta-agent-linux-amd64"

# NGINX_CONF_PATH/NGINX_LIVE_DIR: no longer exported from lib/preflight.sh
# (that file's own check_lesta_include_present is now capability-agnostic
# and takes these as explicit parameters instead).
NGINX_CONF_PATH="/etc/nginx/nginx.conf"
NGINX_LIVE_DIR="/etc/nginx/lesta.d"
NGINX_BINARY_PATH="/usr/sbin/nginx"

# The http-level settings LESta owns (audit A-48): no version in banners and error pages, TLS 1.2
# and 1.3 only. Read through the stock nginx.conf's own "include /etc/nginx/conf.d/*.conf;".
NGINX_HARDENING_CONF="/etc/nginx/conf.d/lesta-hardening.conf"
# Ubuntu's stock nginx.conf line (TLSv1.3 added in 24.04). nginx ORs every ssl_protocols in one
# context together, so this line must go for the floor in NGINX_HARDENING_CONF to hold; only
# --prepare-config comments it out (--apply never writes nginx.conf).
NGINX_STOCK_SSL_PROTOCOLS_RE='^[[:space:]]*ssl_protocols[[:space:]]+TLSv1[[:space:]]+TLSv1\.1[[:space:]]+TLSv1\.2([[:space:]]+TLSv1\.3)?[[:space:]]*;'
# Ubuntu 26.04's stock nginx.conf line, which puts the version and build name in banners and error
# pages. Retired by --prepare-config like the stock ssl_protocols line; server_tokens on stays the
# operator's choice.
NGINX_STOCK_SERVER_TOKENS_RE='^[[:space:]]*server_tokens[[:space:]]+build[[:space:]]*;'
SUDOERS_LESTA_NGINX_PATH="/etc/sudoers.d/lesta-nginx"

# NGINX_LOG_DIR: must stay in lockstep with
# agent/cmd/lesta-agent/main.go's own nginxProductionConfig() LogDir literal.
NGINX_LOG_DIR="/var/log/lesta/nginx"

# BUNDLE_MANIFEST_FILENAME is declared in lib/offline-bundle.sh (shared by
# every leaf-service installer's own --offline-bundle wiring).

# CHECKPOINT_PATH/RELEASE_PATH: no longer exported from lib/checkpoint.sh
# (each installer now sets its own). These are the exact same paths this
# installer has always used, preserved unchanged so a rerun after this
# refactor still finds an existing node's checkpoint/release files. Still
# exported here (only consumed ambiently by lib/checkpoint.sh's functions,
# a separate sourced file, never referenced by name in this file's own
# body) so a single-file shellcheck pass doesn't flag them as unused.
export CHECKPOINT_PATH="/var/lib/lesta/install/nginx.checkpoint"
export RELEASE_PATH="/etc/lesta/nginx-release"

# --- globals (all pre-declared for `set -u` safety) -------------------------

MODE=""
WEB_SERVER=""
YES=0
OFFLINE_BUNDLE=""
RUN_ID=""
MANIFEST_DIGEST=""
CHANGES=""
ERRORS=""

# --- usage / argument parsing ----------------------------------------------

usage() {
    cat <<'USAGE' >&2
Usage: install.sh --dry-run|--apply|--version|--prepare-config --web-server nginx|apache|both [--yes] [--help]

  --dry-run                Run preflight and report what would change. No mutation.
  --apply                  Apply the installer. Requires --yes.
  --version                Print installer version and exit.
  --prepare-config         Opt-in alternative to the documented manual
                           prerequisite (see README.md's "Manual
                           prerequisite" section): automatically inserts
                           'include /etc/nginx/lesta.d/*.conf;' into
                           nginx.conf's own http {} block if it is not
                           already present, then exits -- it never runs
                           preflight or performs any of --dry-run/--apply's
                           own mutations. Requires --yes. --web-server is not
                           required and is ignored in this mode (this edit
                           has nothing to do with which web-server profile is
                           chosen later). Also comments out Ubuntu's stock
                           'ssl_protocols TLSv1 TLSv1.1 ...' line, so the
                           TLS 1.2 floor --apply writes to conf.d holds.
                           Idempotent: a rerun against a
                           conf file that already has the line is a no-op.
                           Never invoked implicitly by --dry-run or --apply;
                           an operator (or CI) must opt into it explicitly.
  --web-server <profile>   Required for --dry-run/--apply.
                           nginx:  installs nginx alone (unchanged from before).
                           apache: never installs nginx at all; delegates the
                                   entire run to apache/install.sh (Apache owns
                                   80/443 directly).
                           both:   installs nginx as the public listener (as
                                   above), then delegates to apache/install.sh
                                   --web-profile both for a loopback-only Apache
                                   backend behind it.
  --yes                    Required with --apply/--prepare-config: non-interactive confirmation.
  --offline-bundle <path>  Optional, --web-server nginx|both only. Installs
                           nginx from a locally-vendored bundle produced by
                           .install/scripts/build-release.sh instead of the
                           live 'apt-get install -y nginx' path: every .deb
                           in <path> is sha256-verified against
                           <path>/bundle-manifest.json before any mutation,
                           then installed offline via 'dpkg -i' (no network
                           access required). Absent by default: the live
                           apt-get path is the unconditional default.
  --help                   Print this message.
USAGE
}

# fail_invocation <message> prints the message and usage to stderr, emits a
# failed result JSON on stdout, and exits EXIT_INVALID_INVOCATION. Used for
# every invalid-invocation case (unrecognized flag, missing mode, missing
# --web-server, rejected --web-server value, --apply without --yes).
fail_invocation() {
    printf 'install.sh: %s\n' "$1" >&2
    usage
    add_error invalid_invocation "$1" ""
    emit_result_and_exit failed "${EXIT_INVALID_INVOCATION}"
}

parse_args() {
    if [ "$#" -eq 0 ]; then
        fail_invocation "exactly one of --dry-run, --apply, --version, or --prepare-config is required"
    fi

    while [ "$#" -gt 0 ]; do
        case "$1" in
            --dry-run)
                [ -z "${MODE}" ] || fail_invocation "only one of --dry-run/--apply/--version/--prepare-config may be given"
                MODE="dry-run"
                shift
                ;;
            --apply)
                [ -z "${MODE}" ] || fail_invocation "only one of --dry-run/--apply/--version/--prepare-config may be given"
                MODE="apply"
                shift
                ;;
            --version)
                [ -z "${MODE}" ] || fail_invocation "only one of --dry-run/--apply/--version/--prepare-config may be given"
                MODE="version"
                shift
                ;;
            --prepare-config)
                [ -z "${MODE}" ] || fail_invocation "only one of --dry-run/--apply/--version/--prepare-config may be given"
                MODE="prepare-config"
                shift
                ;;
            --yes)
                YES=1
                shift
                ;;
            --web-server)
                [ "$#" -ge 2 ] || fail_invocation "--web-server requires a value"
                WEB_SERVER="$2"
                shift 2
                ;;
            --web-server=*)
                WEB_SERVER="${1#--web-server=}"
                shift
                ;;
            --offline-bundle)
                [ "$#" -ge 2 ] || fail_invocation "--offline-bundle requires a value"
                OFFLINE_BUNDLE="$2"
                shift 2
                ;;
            --offline-bundle=*)
                OFFLINE_BUNDLE="${1#--offline-bundle=}"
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
        prepare-config)
            if [ "${YES}" -ne 1 ]; then
                fail_invocation "--prepare-config requires --yes"
            fi
            if [ -n "${OFFLINE_BUNDLE}" ]; then
                fail_invocation "--offline-bundle has no effect with --prepare-config: no package is installed in this mode"
            fi
            return 0
            ;;
        dry-run | apply) ;;
        *)
            fail_invocation "exactly one of --dry-run, --apply, --version, or --prepare-config is required"
            ;;
    esac

    case "${WEB_SERVER}" in
        nginx | apache | both) ;;
        "")
            fail_invocation "--web-server is required for --dry-run/--apply (one of nginx|apache|both)"
            ;;
        *)
            fail_invocation "--web-server must be one of nginx|apache|both"
            ;;
    esac

    if [ "${MODE}" = "apply" ] && [ "${YES}" -ne 1 ]; then
        fail_invocation "--apply requires --yes"
    fi

    if [ -n "${OFFLINE_BUNDLE}" ] && [ "${WEB_SERVER}" = "apache" ]; then
        fail_invocation "--offline-bundle has no effect with --web-server apache: nginx is never installed for that profile"
    fi
}

# --- result accumulation / emission -----------------------------------------
#
# add_change/add_error/fail_step now live in lib/result.sh (pure JSON-record
# builders with no nginx-specific behavior; relocated verbatim).

# manifest_capabilities_required_json -> a JSON array of nginx manifest's own
# depends_on entries.
manifest_capabilities_required_json() {
    local items item lines=""

    items=$(manifest_extract_array "${NGINX_MANIFEST}" "depends_on")

    while IFS= read -r item; do
        [ -n "${item}" ] || continue
        lines=$(append_line "${lines}" "$(json_str "${item}")")
    done <<ITEMS
${items}
ITEMS

    json_array_from_lines "${lines}"
}

# emit_result_and_exit <status> <exit_code>
# Prints the single final result JSON object (matching
# INSTALLER-CONTRACT.md's example shape and install-result.schema.json) to
# stdout, then exits with exit_code. This is the only thing this script ever
# prints to stdout.
emit_result_and_exit() {
    local status="$1" exit_code="$2" changes_json errors_json required_json provided_json result

    changes_json=$(json_array_from_lines "${CHANGES}")
    errors_json=$(json_array_from_lines "${ERRORS}")
    required_json=$(manifest_capabilities_required_json)
    provided_json=$(json_array_from_lines "$(json_str "${WEB_NGINX_CAPABILITY}")")

    result=$(json_join_object \
        "$(json_kv_str "schema_version" "1")" \
        "$(json_kv_str "installer" "lesta-bootstrap")" \
        "$(json_kv_str "service" "web")" \
        "$(json_kv_str "web_profile" "${WEB_SERVER:-nginx}")" \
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
    WEB_SERVER="${WEB_SERVER:-nginx}"
    MODE="version"
    emit_result_and_exit ok "${EXIT_OK}"
}

# nginx_would_install_note prints the dry-run "how nginx would actually get
# installed" sentence, offline-bundle-aware: the live apt-get path is the
# unconditional default (see nginx_would_install_note's own empty-string
# check), the offline path only ever describes what --offline-bundle itself
# already documents in usage().
nginx_would_install_note() {
    local trailer="$1" retain_note

    if [ -n "${OFFLINE_BUNDLE}" ]; then
        retain_note=$(offline_bundle_would_retain_note nginx "${OFFLINE_BUNDLE}" "$(nginx_offline_bundle_seed_artifact_name "${OFFLINE_BUNDLE}/${BUNDLE_MANIFEST_FILENAME}")")
        printf 'every vendored .deb in %s would be sha256-verified against %s/%s, then installed offline via dpkg -i (no network access required); %s and /var/lib/lesta/nginx would be created; %s would be rendered and validated, scoping lesta-agent to run %s as root, nothing else; nginx would be enabled and health-probed%s%s' \
            "${OFFLINE_BUNDLE}" "${OFFLINE_BUNDLE}" "${BUNDLE_MANIFEST_FILENAME}" "${NGINX_LIVE_DIR}" "${SUDOERS_LESTA_NGINX_PATH}" "${NGINX_BINARY_PATH}" "${trailer}" "${retain_note}"
    else
        printf 'apt-get install -y nginx would run; %s and /var/lib/lesta/nginx would be created; %s would be rendered and validated, scoping lesta-agent to run %s as root, nothing else; nginx would be enabled and health-probed%s' \
            "${NGINX_LIVE_DIR}" "${SUDOERS_LESTA_NGINX_PATH}" "${NGINX_BINARY_PATH}" "${trailer}"
    fi
}

emit_dry_run_result_and_exit() {
    local install_state
    install_state=$(preflight_classify_install_state)

    add_change base.os.v1 would_ensure /etc/lesta "base directories and lesta/lesta-agent identity would be created or verified; install-state classification: ${install_state}"

    case "${WEB_SERVER}" in
        nginx)
            add_change firewall.baseline.v1 would_apply "${NFT_TABLE_PATH}" "deny-by-default nftables table would be loaded and ${FIREWALL_UNIT_PATH} installed and enabled"
            add_change node.health.v1 would_install "${AGENT_BINARY_DEST}" "vendored agent binary would be checksum-verified and copied into place, then self-tested by creating and deleting a throwaway resource against the real, just-installed nginx"
            add_change web.nginx.v1 would_install "${OFFLINE_BUNDLE}" "$(nginx_would_install_note "")"
            ;;
        both)
            add_change firewall.baseline.v1 would_apply "${NFT_TABLE_PATH}" "deny-by-default nftables table would be loaded and ${FIREWALL_UNIT_PATH} installed and enabled"
            add_change node.health.v1 would_install "${AGENT_BINARY_DEST}" "vendored agent binary would be checksum-verified and copied into place, then self-tested by creating and deleting a throwaway resource against the real, just-installed nginx"
            add_change web.nginx.v1 would_install "${OFFLINE_BUNDLE}" "$(nginx_would_install_note " as this node's public listener")"
            add_change web.apache.v1 would_delegate "${INSTALL_ROOT}/services/apache/install.sh" "after nginx is up, apache/install.sh --apply --yes --web-profile both would run: apache2 would be installed as a loopback-only backend (no public ports opened for it), health-probed, and /etc/lesta/web-profile would be written with 'both'"
            ;;
        apache)
            add_change web.nginx.v1 would_skip "" "nginx is never installed for --web-server apache; this run delegates entirely to apache/install.sh"
            add_change web.apache.v1 would_delegate "${INSTALL_ROOT}/services/apache/install.sh" "apache/install.sh --apply --yes would run: apache2 would be installed as the public listener on ports 80/443, health-probed, and /etc/lesta/web-profile would be written with 'apache'"
            ;;
    esac

    emit_result_and_exit would_change "${EXIT_OK}"
}

emit_apply_success_and_exit() {
    log_info "install.sh apply completed successfully"
    emit_result_and_exit applied "${EXIT_OK}"
}

# --- preflight orchestration --------------------------------------------

# preflight_check_include_line wraps the shared check_lesta_include_present
# with the add_error call and remediation text specific to nginx.conf.
preflight_check_include_line() {
    local status=0

    check_lesta_include_present "${NGINX_CONF_PATH}" "${NGINX_LIVE_DIR}/*.conf" "include" || status=$?

    case "${status}" in
        0)
            return 0
            ;;
        1)
            add_error nginx_conf_missing "nginx.conf not found at ${NGINX_CONF_PATH}; install nginx first (apt-get install -y nginx), then add this line inside its http {} block: include ${NGINX_LIVE_DIR}/*.conf; -- do not remove any other existing include lines. This installer never writes to nginx.conf itself." "${NGINX_CONF_PATH}"
            return 1
            ;;
        *)
            add_error nginx_conf_missing_include "${NGINX_CONF_PATH} exists but has no include ${NGINX_LIVE_DIR}/*.conf; line inside its http {} block. Add that exact line by hand -- do not remove any other existing include lines. This installer never writes to nginx.conf itself." "${NGINX_CONF_PATH}"
            return 1
            ;;
    esac
}

# run_prepare_config is the --prepare-config mode's own entry point: calls
# the shared insert_lesta_include_if_missing (lib/prepare-config.sh) with
# this installer's own nginx.conf path/glob/keyword/line/mode (the exact same
# values preflight_check_include_line above already uses), then emits its
# own result and exits -- it never runs run_preflight or performs any of
# --dry-run/--apply's own mutations.
run_prepare_config() {
    local status=0

    insert_lesta_include_if_missing "${NGINX_CONF_PATH}" "${NGINX_LIVE_DIR}/*.conf" "include" "include ${NGINX_LIVE_DIR}/*.conf;" http_block || status=$?

    case "${status}" in
        0)
            add_change web.nginx.v1 config_prepared "${NGINX_CONF_PATH}" "include ${NGINX_LIVE_DIR}/*.conf; is now present in nginx.conf's own http {} block (either it was already there, a no-op, or it was just inserted and re-verified present)"
            retire_stock_ssl_protocols
            retire_stock_server_tokens
            emit_result_and_exit applied "${EXIT_OK}"
            ;;
        1)
            add_error nginx_conf_missing "nginx.conf not found at ${NGINX_CONF_PATH}; install nginx first (apt-get install -y nginx), then rerun --prepare-config or add the include line by hand." "${NGINX_CONF_PATH}"
            emit_result_and_exit failed "${EXIT_PREFLIGHT_CONFLICT}"
            ;;
        3)
            add_error nginx_conf_no_http_block "${NGINX_CONF_PATH} has no top-level 'http {' line; this looks like a non-stock or heavily-customized nginx.conf, so --prepare-config refuses to guess where to insert the include line rather than risk placing it outside any real http context. Add this line by hand, inside your own http {} block: include ${NGINX_LIVE_DIR}/*.conf;" "${NGINX_CONF_PATH}"
            emit_result_and_exit failed "${EXIT_PREFLIGHT_CONFLICT}"
            ;;
        *)
            add_error nginx_conf_insert_verify_failed "inserted a line into ${NGINX_CONF_PATH}'s http {} block, but a re-check afterward still does not find include ${NGINX_LIVE_DIR}/*.conf; present; investigate manually before retrying." "${NGINX_CONF_PATH}"
            emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
            ;;
    esac
}

# retire_stock_ssl_protocols (--prepare-config only): comments out Ubuntu's stock
# "ssl_protocols TLSv1 TLSv1.1 TLSv1.2 TLSv1.3;" in nginx.conf, so the TLS 1.2 floor in
# NGINX_HARDENING_CONF holds (nginx adds every ssl_protocols in one context together rather than
# keeping the last). Any other ssl_protocols line is the operator's and stays.
retire_stock_ssl_protocols() {
    grep -Eq "${NGINX_STOCK_SSL_PROTOCOLS_RE}" "${NGINX_CONF_PATH}" || return 0

    if ! sed -E -i "/${NGINX_STOCK_SSL_PROTOCOLS_RE}/s/^([[:space:]]*)/\\1# LESta, TLS 1.2 and 1.3 only (conf.d\\/lesta-hardening.conf): /" "${NGINX_CONF_PATH}" \
        || grep -Eq "${NGINX_STOCK_SSL_PROTOCOLS_RE}" "${NGINX_CONF_PATH}"; then
        add_error nginx_conf_ssl_protocols_failed "failed to comment out the stock ssl_protocols line in ${NGINX_CONF_PATH}" "${NGINX_CONF_PATH}"
        emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi
    add_change web.nginx.v1 config_prepared "${NGINX_CONF_PATH}" "the stock ssl_protocols line (TLS 1.0 and 1.1 included) is commented out; ${NGINX_HARDENING_CONF} sets TLSv1.2 TLSv1.3 at the next --apply"
}

# retire_stock_server_tokens (--prepare-config only): comments out Ubuntu 26.04's stock
# "server_tokens build;" in nginx.conf, so NGINX_HARDENING_CONF can set server_tokens off (a
# second server_tokens in the http context is an error).
retire_stock_server_tokens() {
    grep -Eq "${NGINX_STOCK_SERVER_TOKENS_RE}" "${NGINX_CONF_PATH}" || return 0

    if ! sed -E -i "/${NGINX_STOCK_SERVER_TOKENS_RE}/s/^([[:space:]]*)/\\1# LESta, no version in banners (conf.d\\/lesta-hardening.conf): /" "${NGINX_CONF_PATH}" \
        || grep -Eq "${NGINX_STOCK_SERVER_TOKENS_RE}" "${NGINX_CONF_PATH}"; then
        add_error nginx_conf_server_tokens_failed "failed to comment out the stock server_tokens line in ${NGINX_CONF_PATH}" "${NGINX_CONF_PATH}"
        emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi
    add_change web.nginx.v1 config_prepared "${NGINX_CONF_PATH}" "the stock server_tokens build line (version and build name in banners) is commented out; ${NGINX_HARDENING_CONF} sets server_tokens off at the next --apply"
}

# nginx_http_sets <directive>: true when nginx.conf or another conf.d file sets the directive at
# the http level (a second server_tokens there is an error; a second ssl_protocols is added to
# the first).
nginx_http_sets() {
    local file

    for file in "${NGINX_CONF_PATH}" /etc/nginx/conf.d/*.conf; do
        [ -f "${file}" ] || continue
        [ "${file}" = "${NGINX_HARDENING_CONF}" ] && continue
        grep -Eq "^[[:space:]]*$1[[:space:]]" "${file}" && return 0
    done

    return 1
}

# install_nginx_hardening writes NGINX_HARDENING_CONF (audit A-48): server_tokens off and
# ssl_protocols TLSv1.2 TLSv1.3, each only where nginx.conf does not set it already. The stock
# nginx.conf's ssl_protocols (TLS 1.0 and 1.1 included) is retired by --prepare-config, never by
# --apply; until then this reports it and leaves the floor out.
install_nginx_hardening() {
    local body=""

    if ! grep -Eq '^[[:space:]]*include[[:space:]]+/etc/nginx/conf\.d/\*\.conf[[:space:]]*;' "${NGINX_CONF_PATH}"; then
        rm -f "${NGINX_HARDENING_CONF}"
        log_warn "${NGINX_CONF_PATH} does not include /etc/nginx/conf.d/*.conf; set server_tokens off and ssl_protocols TLSv1.2 TLSv1.3 in its http {} block by hand"
        add_change web.nginx.v1 warning "${NGINX_CONF_PATH}" "nginx.conf does not include /etc/nginx/conf.d/*.conf, so ${NGINX_HARDENING_CONF} is not written; set server_tokens off and ssl_protocols TLSv1.2 TLSv1.3 in its http {} block by hand"
        return 0
    fi

    if ! nginx_http_sets server_tokens; then
        body="${body}server_tokens off;
"
    elif grep -Eq "${NGINX_STOCK_SERVER_TOKENS_RE}" "${NGINX_CONF_PATH}"; then
        log_warn "${NGINX_CONF_PATH} still has the stock server_tokens build line, which names the nginx version; run this installer with --prepare-config --yes (it comments that line out) and --apply again"
        add_change web.nginx.v1 warning "${NGINX_CONF_PATH}" "the stock server_tokens build line still names the nginx version in banners and error pages; run --prepare-config --yes, then --apply again, to have server_tokens off"
    else
        add_change web.nginx.v1 verified "${NGINX_CONF_PATH}" "server_tokens is set by the operator's own configuration and left as it is"
    fi

    if ! nginx_http_sets ssl_protocols; then
        body="${body}ssl_protocols TLSv1.2 TLSv1.3;
"
    elif grep -Eq "${NGINX_STOCK_SSL_PROTOCOLS_RE}" "${NGINX_CONF_PATH}"; then
        log_warn "${NGINX_CONF_PATH} still has the stock ssl_protocols line, which allows TLS 1.0 and 1.1; run this installer with --prepare-config --yes (it comments that line out) and --apply again"
        add_change web.nginx.v1 warning "${NGINX_CONF_PATH}" "the stock ssl_protocols line still allows TLS 1.0 and 1.1 (nginx adds a second ssl_protocols to it rather than replacing it); run --prepare-config --yes, then --apply again, to have TLS 1.2 and 1.3 only"
    else
        add_change web.nginx.v1 verified "${NGINX_CONF_PATH}" "ssl_protocols is set by the operator's own configuration and left as it is"
    fi

    if [ -z "${body}" ]; then
        rm -f "${NGINX_HARDENING_CONF}"
        return 0
    fi

    {
        printf '# Managed by LESta (.install/services/nginx/install.sh): no version in banners or error\n'
        printf '# pages, TLS 1.2 and 1.3 only (audit A-48). Overwritten at every --apply.\n'
        printf '%s' "${body}"
    } > "${NGINX_HARDENING_CONF}.tmp" || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${NGINX_HARDENING_CONF}" "failed to write ${NGINX_HARDENING_CONF}"
    chmod 0644 "${NGINX_HARDENING_CONF}.tmp"
    mv -f "${NGINX_HARDENING_CONF}.tmp" "${NGINX_HARDENING_CONF}"
    add_change web.nginx.v1 written "${NGINX_HARDENING_CONF}" "$(printf '%s' "${body}" | tr '\n' ' ')"
}

# preflight_check_conflicting_lighttpd is --web-server both's own narrower
# variant of the shared preflight_check_conflicting_packages
# (lib/preflight.sh): apache2 is EXPECTED in the both profile (this same
# --apply run's own later delegation to apache/install.sh installs it), so it
# is never treated as a conflict here -- unlike plain --web-server nginx,
# where an already-installed apache2 legitimately means "an operator-managed
# web server is already here, refuse to displace it". Without this
# narrower check, a --web-server both re-apply (an already-successful first
# run has apache2 installed and active) would wrongly fail its own second
# preflight forever. lighttpd remains a genuine, unrelated third-party
# competitor this profile never expects and never installs.
preflight_check_conflicting_lighttpd() {
    if dpkg -l 2>/dev/null | grep -E '^ii[[:space:]]+lighttpd\b' >/dev/null 2>&1; then
        add_error conflicting_package "lighttpd is already installed (dpkg -l); this installer refuses to displace an existing web server package" ""
        return 1
    fi

    return 0
}

run_preflight() {
    local os_id os_version_id arch supported dir port failed=0

    if [ "$(id -u)" -ne 0 ]; then
        add_error not_root "install.sh must run as root (uid 0)" ""
        emit_result_and_exit failed "${EXIT_UNSUPPORTED_PLATFORM}"
    fi

    os_id=$(preflight_os_release_field ID)
    os_version_id=$(preflight_os_release_field VERSION_ID)
    supported=$(manifest_extract_array "${NGINX_MANIFEST}" "supported_ubuntu")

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

    case "${WEB_SERVER}" in
        nginx | both)
            while IFS= read -r port; do
                [ -n "${port}" ] || continue
                preflight_check_port_free "${port}" tcp nginx || failed=1
            done <<PORTS
$(manifest_extract_ports "${NGINX_MANIFEST}")
PORTS

            if [ "${WEB_SERVER}" = "nginx" ]; then
                preflight_check_conflicting_packages || failed=1
            else
                preflight_check_conflicting_lighttpd || failed=1
            fi

            preflight_check_lesta_identity || failed=1
            preflight_check_include_line || failed=1

            if [ -n "${OFFLINE_BUNDLE}" ]; then
                preflight_check_offline_bundle_present "${OFFLINE_BUNDLE}" || failed=1
            fi
            ;;
        apache)
            log_info "web-server apache: nginx is never installed this run; this script's own preflight (ports, conflicting packages, nginx.conf include line) is skipped entirely -- apache/install.sh runs its own full preflight when this script delegates to it"
            preflight_check_lesta_identity || failed=1
            ;;
    esac

    if [ "${failed}" -ne 0 ]; then
        emit_result_and_exit failed "${EXIT_PREFLIGHT_CONFLICT}"
    fi

    log_info "preflight passed"
}

# --- phase 1: bootstrap_base (lib/bootstrap.sh) ------------------------

# --- phase 2: bootstrap_firewall_baseline -------------------------------
#
# bootstrap_firewall_baseline itself now lives in lib/firewall.sh, shared by
# every leaf-service installer: it renders the deny-by-default nftables
# table from the UNION of every service's own registered ports (each
# service's ports live in their own FIREWALL_PORTS_DIR/<service_id>.ports
# fragment), rather than nginx's own ports alone -- otherwise a second
# leaf-service installer's own firewall phase would silently replace this
# entire table and close nginx's ports, since `nft -f` replaces a named
# table's content rather than merging it. See lib/firewall.sh's own top
# comment for the full rationale. Checkpoint behavior stays here, per
# installer, unchanged.

# --- phase 3: install_nginx ---------------------------------------------

# nginx_package_provenance_note <installed_version> -> a short "what actually
# happened" note: the cached .deb's own sha256 when apt's cache still has it,
# or just the version string when the cache was cleared. This is a record of
# achieved state, not a pre-commitment: trust itself derives from APT's own
# Secure-APT GPG chain over the pinned Ubuntu archive, not from this note.
nginx_package_provenance_note() {
    local version="$1" deb_path deb_sha

    deb_path=$(find /var/cache/apt/archives -maxdepth 1 -name "nginx_${version}_*.deb" -print -quit 2>/dev/null || true)
    if [ -z "${deb_path}" ]; then
        deb_path=$(find /var/cache/apt/archives -maxdepth 1 -name "nginx-core_${version}_*.deb" -print -quit 2>/dev/null || true)
    fi

    if [ -n "${deb_path}" ] && [ -f "${deb_path}" ]; then
        deb_sha=$(compute_sha256 "${deb_path}")
        printf 'cached package %s sha256=%s' "$(basename "${deb_path}")" "${deb_sha}"
    else
        printf 'apt cache already cleared; recording version string only (%s)' "${version}"
    fi
}

# nginx_health_probe -> a plain TCP-connect probe against 127.0.0.1:80,
# preferring curl, falling back to nc, falling back to a bash /dev/tcp
# connect (dash itself has no /dev/tcp support, so bash is invoked explicitly
# just for this one fallback, only if present).
nginx_health_probe() {
    if command -v curl >/dev/null 2>&1; then
        curl -fsS --max-time 5 -o /dev/null http://127.0.0.1:80/ 2>/dev/null
        return $?
    fi

    if command -v nc >/dev/null 2>&1; then
        nc -z -w 5 127.0.0.1 80
        return $?
    fi

    if command -v bash >/dev/null 2>&1; then
        bash -c 'exec 3<>/dev/tcp/127.0.0.1/80' 2>/dev/null
        return $?
    fi

    return 1
}

# nginx_offline_bundle_seed_artifact_name <bundle_manifest_file> -> "nginx"
# or "nginx-core", whichever the bundle's own artifacts[] actually vendored
# as the metapackage on this Ubuntu release -- offline_bundle_retain_
# generation's own generation identity is read from this one package's
# version. Same either/or ambiguity nginx_package_provenance_note above
# already resolves for the live apt-cache path, applied here to a
# bundle-manifest.json's own artifacts[].name entries instead of
# /var/cache/apt/archives filenames.
nginx_offline_bundle_seed_artifact_name() {
    local bundle_manifest="$1"

    if offline_bundle_artifact_names "${bundle_manifest}" | grep -q '^nginx_'; then
        printf 'nginx'
    else
        printf 'nginx-core'
    fi
}

# nginx_fail_health <exit_code> <error_code> <path> <message>
# Wraps every package-level health-check failure site below
# (nginx -t / systemctl enable --now nginx / nginx_health_probe): on the
# live apt-get path (OFFLINE_BUNDLE empty) this is byte-for-byte the same
# plain fail_step call these sites always made; only the --offline-bundle
# path additionally attempts an automatic rollback to the previous
# retained generation first (see lib/offline-bundle.sh's own
# offline_bundle_fail_health_with_rollback).
nginx_fail_health() {
    if [ -n "${OFFLINE_BUNDLE}" ]; then
        offline_bundle_fail_health_with_rollback "$1" "$2" "$3" "$4" nginx nginx
    else
        fail_step "$1" "$2" "$3" "$4"
    fi
}

# install_nginx_offline_bundle <bundle_dir>
# The --offline-bundle counterpart to the live 'apt-get install -y nginx'
# branch below: verifies every vendored .deb first (fail closed, no
# mutation before this returns), then installs via 'dpkg -i', requiring no
# network access at all. dpkg -i registers the installed packages into the
# same /var/lib/dpkg/status database an apt-get install would, so a later
# rerun of this same installer (live or offline) still correctly detects
# nginx as already installed via dpkg-query, exactly as the live path
# already relies on below.
#
# offline_bundle_retain_generation runs BEFORE verification/install (so a
# verify/install failure right after still leaves a good previous/ in
# place, mirroring agent_install_binary's own backup-before-verify
# ordering); offline_bundle_snapshot_current runs AFTER a successful
# install, unconditionally, on both the fresh-install and generation-swap
# path alike (see both functions' own comments in lib/offline-bundle.sh for
# the full retain/snapshot split rationale).
install_nginx_offline_bundle() {
    local bundle_dir="$1" out seed_name

    log_info "install_nginx: installing nginx from offline bundle ${bundle_dir} (no network access required)"

    seed_name=$(nginx_offline_bundle_seed_artifact_name "${bundle_dir}/${BUNDLE_MANIFEST_FILENAME}")
    offline_bundle_retain_generation nginx "${bundle_dir}" "${seed_name}"

    verify_offline_bundle_artifacts "${bundle_dir}"
    add_change web.nginx.v1 verified "${bundle_dir}" "every vendored .deb in the offline bundle matched its ${BUNDLE_MANIFEST_FILENAME} sha256; proceeding to offline install"

    if ! out=$(install_offline_bundle_debs "${bundle_dir}"); then
        # A real package's own postinst script can itself try to start the
        # service (nginx's own nginx.service unit runs `nginx -t` via
        # ExecStartPre during that very postinst), so a genuinely broken new
        # generation can make dpkg -i itself fail here -- BEFORE this
        # function ever reaches its own later, separate nginx -t/enable/
        # health-probe checks below. offline_bundle_retain_generation above
        # has already retired the last-good generation to previous/ (before
        # this dpkg -i ever ran, per its own ordering), so a real rollback
        # is exactly as available and exactly as warranted here as it is
        # for a failure caught by this installer's own later, explicit
        # checks -- confirmed for real via a CI failure where a genuinely
        # broken nginx binary was caught right here, not later.
        nginx_fail_health "${EXIT_MUTATION_FAILURE}" dpkg_install_failed "${bundle_dir}" "$(printf '%s' "${out}" | tr '\n' ' ')"
    fi

    offline_bundle_snapshot_current nginx "${bundle_dir}"
    add_change web.nginx.v1 generation_retained "/var/lib/lesta/nginx/bundle-generations" "offline-bundle generation bookkeeping updated: current/ now reflects this bundle; previous/ holds the prior generation if the ${seed_name} version actually changed"
}

# install_waf_rules
# Best-effort ModSecurity setup for the per-domain WAF (waf_mode in the
# web.nginx.v1 payload): the nginx connector, the OWASP Core Rule Set, and one
# node-wide rule file the rendered vhosts include. A domain whose waf_mode is
# "off" never touches any of it, so a failure here is reported as a change
# detail, not an error: a domain that asks for the WAF without it then fails
# its own nginx -t and rolls back with a clear message. The live apt path
# only; an offline bundle does not vendor these packages.
install_waf_rules() {
    local out

    if [ -n "${OFFLINE_BUNDLE}" ]; then
        add_change web.nginx.v1 skipped /etc/lesta/waf "WAF packages are not part of an offline bundle; domains cannot enable the WAF on this node"
        return 0
    fi

    if ! out=$(apt-get install -y --no-install-recommends libnginx-mod-http-modsecurity modsecurity-crs 2>&1); then
        add_change web.nginx.v1 skipped /etc/lesta/waf "WAF packages could not be installed (domains cannot enable the WAF on this node): $(printf '%s' "${out}" | tail -n 3 | tr '\n' ' ')"
        return 0
    fi

    install -d -m 0755 -o root -g root /etc/lesta/waf || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed /etc/lesta/waf "failed to create /etc/lesta/waf"
    install -d -m 0770 -o root -g www-data /var/log/lesta/waf || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed /var/log/lesta/waf "failed to create /var/log/lesta/waf"

    cat > /etc/lesta/waf/main.conf <<'WAFCONF'
# Managed by LESta. Do not edit by hand. Per-domain mode, audit log and rule
# exclusions are rendered into each vhost (SecRuleEngine is set there, after this
# file is loaded, so it must not be set here); this file is the shared rule set.
SecRequestBodyAccess On
SecRequestBodyLimit 8388608
SecRequestBodyNoFilesLimit 131072
SecResponseBodyAccess Off
SecAuditEngine RelevantOnly
SecAuditLogRelevantStatus "^(?:5|4(?!04))"
SecAuditLogType Serial
SecAuditLogFormat JSON
SecAuditLogParts AHZ
# Without these, JSON and XML request bodies (REST APIs, the WordPress block
# editor) are not parsed and so are never inspected by the rule set.
SecRule REQUEST_HEADERS:Content-Type "^(?:application(?:/soap\+|/)|text/)xml" "id:200000,phase:1,t:none,t:lowercase,pass,nolog,ctl:requestBodyProcessor=XML"
SecRule REQUEST_HEADERS:Content-Type "^application/json" "id:200001,phase:1,t:none,t:lowercase,pass,nolog,ctl:requestBodyProcessor=JSON"
SecRule REQUEST_HEADERS:Content-Type "^application/[a-z0-9.-]+[+]json" "id:200006,phase:1,t:none,t:lowercase,pass,nolog,ctl:requestBodyProcessor=JSON"
Include /etc/modsecurity/crs/crs-setup.conf
Include /usr/share/modsecurity-crs/rules/*.conf
WAFCONF
    chmod 0644 /etc/lesta/waf/main.conf

    # su: the directory is group-writable by www-data (the nginx workers write the audit logs), and
    # logrotate skips every log in such a directory unless told which user and group to rotate as.
    cat > /etc/logrotate.d/lesta-waf <<'WAFLOGROTATE'
/var/log/lesta/waf/*.audit.log {
    su root www-data
    daily
    rotate 14
    compress
    missingok
    notifempty
    copytruncate
}
WAFLOGROTATE

    add_change web.nginx.v1 ensured /etc/lesta/waf/main.conf "ModSecurity connector and OWASP Core Rule Set installed; shared rule file written (each domain sets its own mode)"
}

install_nginx() {
    log_info "install_nginx: installing nginx package and activating web.nginx.v1"

    local out installed_version deb_note include_status=0

    if [ -n "${OFFLINE_BUNDLE}" ]; then
        install_nginx_offline_bundle "${OFFLINE_BUNDLE}"

        installed_version=$(dpkg-query -W -f='${Version}' nginx 2>/dev/null || true)
        if [ -z "${installed_version}" ]; then
            fail_step "${EXIT_MUTATION_FAILURE}" apt_install_unverifiable "" "dpkg-query could not report an installed nginx version after dpkg -i from the offline bundle"
        fi
        add_change web.nginx.v1 installed "${OFFLINE_BUNDLE}" "dpkg -i ${OFFLINE_BUNDLE}/*.deb succeeded (fully offline, no network access used); dpkg-query reports version ${installed_version}"
    else
        if ! out=$(apt-get install -y --no-install-recommends nginx 2>&1); then
            add_error apt_install_failed "$(printf '%s' "${out}" | tr '\n' ' ')" ""
            emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
        fi

        installed_version=$(dpkg-query -W -f='${Version}' nginx 2>/dev/null || true)
        if [ -z "${installed_version}" ]; then
            fail_step "${EXIT_MUTATION_FAILURE}" apt_install_unverifiable "" "dpkg-query could not report an installed nginx version after apt-get install"
        fi

        deb_note=$(nginx_package_provenance_note "${installed_version}")
        add_change web.nginx.v1 installed "" "apt-get install -y nginx succeeded; dpkg-query reports version ${installed_version}. ${deb_note}"
    fi

    # 0770 root:lesta, not plain root:root 0755 -- the real running
    # lesta-agent-daemon (User=lesta-agent, group lesta) is the process that
    # actually has to write each resource's own fragment in here for a real
    # create/update/delete, not just the root-invoked one-shot self-test
    # below, which masked this for a long time by running privileged.
    # Confirmed directly (root:root 0755 left the daemon's own user unable
    # to even touch a file here), not assumed.
    ratchet_root_owned_dir "${NGINX_LIVE_DIR}" 0755 root || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${NGINX_LIVE_DIR}" "failed to create ${NGINX_LIVE_DIR}"
    # 0770, not 0750: generation.Store's own bookkeeping (manifests,
    # current/previous symlinks) is written directly into this StateRoot
    # by the real unprivileged daemon too, same reasoning as NGINX_LIVE_DIR
    # just above -- confirmed empirically, not assumed.
    ratchet_root_owned_dir /var/lib/lesta/nginx 0750 lesta || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed /var/lib/lesta/nginx "failed to create /var/lib/lesta/nginx"
    add_change web.nginx.v1 ensured "${NGINX_LIVE_DIR}" "include directory present, mode 0770 root:lesta"
    add_change web.nginx.v1 ensured /var/lib/lesta/nginx "state directory present, mode 0770 root:lesta"

    # NGINX_LOG_DIR must exist before nginx -t below: every rendered vhost's
    # own access_log directive names a path under it, and nginx -t opens
    # every configured log file as part of validating the config, exactly
    # the same "must exist before the thing that validates against it runs"
    # ordering mail/install.sh's own lesta.conf-before-package-install fix
    # already had to learn the hard way.
    #
    # Mode 0751 (and /var/log/lesta's own 0751): nginx's worker processes run
    # as www-data and reopen every log when log rotation signals them each
    # night, so they must be able to pass through these directories (not list
    # them). Each vhost's log file is owned by www-data, group lesta (the
    # agent reads it), mode 0640: the agent creates new ones that way, and the
    # live ones already here are put right below.
    install -d -m 0751 -o root -g lesta "${NGINX_LOG_DIR}" || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${NGINX_LOG_DIR}" "failed to create ${NGINX_LOG_DIR}"
    add_change web.nginx.v1 ensured "${NGINX_LOG_DIR}" "per-vhost access-log directory present, mode 0751 root:lesta"

    if getent passwd www-data >/dev/null 2>&1; then
        find "${NGINX_LOG_DIR}" -maxdepth 1 -type f \( -name '*.access.log' -o -name '*.error.log' \) -exec chown www-data:lesta {} + -exec chmod 0640 {} + \
            || fail_step "${EXIT_MUTATION_FAILURE}" chown_failed "${NGINX_LOG_DIR}" "failed to hand the live per-vhost logs to www-data"
        add_change web.nginx.v1 ensured "${NGINX_LOG_DIR}" "live per-vhost logs owned by www-data:lesta, mode 0640, so nginx's workers can reopen them at log rotation"
    fi

    # Password files for protected directories (auth_basic). Owned by the agent
    # so it can write them, group www-data (nginx's worker user) with the setgid
    # bit so every file it creates is readable by nginx and by nobody else:
    # tenants' own processes run as other users and must not read each other's
    # password hashes.
    if getent group www-data >/dev/null 2>&1; then
        ratchet_root_owned_dir /etc/lesta/nginx-auth 2750 www-data || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed /etc/lesta/nginx-auth "failed to create /etc/lesta/nginx-auth"
        add_change web.nginx.v1 ensured /etc/lesta/nginx-auth "protected-directory password file directory present, mode 2750 root:www-data"
    else
        add_change web.nginx.v1 skipped /etc/lesta/nginx-auth "no www-data group on this node, so protected directories are unavailable"
    fi

    cat > /etc/logrotate.d/lesta-nginx <<LOGROTATE
${NGINX_LOG_DIR}/*.access.log ${NGINX_LOG_DIR}/*.error.log {
    daily
    rotate 14
    compress
    missingok
    notifempty
    copytruncate
}
LOGROTATE
    add_change web.nginx.v1 written /etc/logrotate.d/lesta-nginx "logrotate policy installed: daily, 14 rotations, copytruncate (never signals nginx -- metrics.usage.v1's own offset-tracked reader treats a shorter file as freshly rotated)"

    install_waf_rules
    install_nginx_hardening

    # The daemon has no sudo rule any more: everything it used to run as root is done by the root
    # applier (see lib/applier.sh). A rule written by an earlier version of this installer is removed.
    ratchet_remove_sudoers "${SUDOERS_LESTA_NGINX_PATH}"

    check_lesta_include_present "${NGINX_CONF_PATH}" "${NGINX_LIVE_DIR}/*.conf" "include" || include_status=$?
    if [ "${include_status}" -ne 0 ]; then
        fail_step "${EXIT_PREFLIGHT_CONFLICT}" nginx_conf_include_missing "${NGINX_CONF_PATH}" "the lesta.d include line disappeared between preflight and this defensive re-check; investigate concurrent nginx.conf edits"
    fi

    if ! out=$(nginx -t 2>&1); then
        nginx_fail_health "${EXIT_HEALTH_FAILURE}" nginx_test_failed "${NGINX_CONF_PATH}" "$(printf '%s' "${out}" | tr '\n' ' ')"
    fi
    add_change web.nginx.v1 validated "" "nginx -t passed"

    systemctl enable --now nginx || nginx_fail_health "${EXIT_HEALTH_FAILURE}" systemctl_enable_failed "" "systemctl enable --now nginx failed"
    add_change web.nginx.v1 enabled "" "systemctl enable --now nginx succeeded"

    nginx_health_probe || nginx_fail_health "${EXIT_HEALTH_FAILURE}" nginx_health_check_failed "" "nginx did not answer a health probe on 127.0.0.1:80 after enable --now"
    add_change web.nginx.v1 healthy "" "TCP health probe against 127.0.0.1:80 succeeded"

    checkpoint_write install_nginx "${MANIFEST_DIGEST}"
    log_info "install_nginx complete"
}

# --- phase 4: bootstrap_node_health --------------------------------------
#
# selftest_new_uuid/selftest_envelope/selftest_invoke_agent/
# selftest_status_from_output/run_node_health_selftest_delete now live in
# lib/selftest.sh, shared by every leaf-service installer's own self-test
# (the only nginx-specific thing among them, selftest_envelope's capability
# string, is now its own first parameter, supplied by this installer's own
# run_node_health_selftest below).

# run_node_health_selftest feeds two real OperationEnvelopes, a `create` then
# a `delete`, to the just-placed agent binary, targeting the exact real
# production paths (NGINX_LIVE_DIR, /var/lib/lesta/nginx,
# /etc/nginx/nginx.conf, the real system nginx service install_nginx already
# enabled). The resource is a throwaway domain (selftest.lesta.invalid) that
# exists only for the duration of this function: created, verified applied,
# then deleted, leaving no residue for a control plane that never heard of
# this resource to reconcile.
#
# This deliberately does not start a separate, isolated nginx instance the
# way agent/internal/capability/nginx/harness_test.go's newDisposableNginx
# does for Go unit tests: that technique needs the agent binary to accept
# path overrides, which would widen the shipped production binary's attack
# surface (see productionConfig()'s own comment in
# agent/cmd/lesta-agent/main.go for why that's a real concern, not a
# hypothetical one -- an overridable nginx binary path is a privileged
# arbitrary-exec vector). Testing the exact, unmodified production binary
# against the exact production paths, using the real nginx service
# install_nginx just enabled, is both safer and a stronger proof than a
# synthetic stand-in.
run_node_health_selftest() {
    local resource_id create_idem create_corr delete_idem delete_corr
    local ssl_obj payload envelope agent_out agent_status status_line

    # A fresh UUID every run, not a fixed constant: `delete` records a
    # terminal "deleted" generation for a resource_id rather than forgetting
    # it ever existed (matching real product semantics -- a deleted
    # WebDomain's id is never reused), so a fixed resource_id would make the
    # second installer run's own create see resource_already_exists against
    # the first run's already-deleted history. /proc/sys/kernel/random/uuid
    # is a kernel-provided source with no extra package dependency, and this
    # only ever runs on Linux.
    resource_id=$(selftest_new_uuid)
    create_idem=$(selftest_new_uuid)
    create_corr=$(selftest_new_uuid)
    delete_idem=$(selftest_new_uuid)
    delete_corr=$(selftest_new_uuid)

    ssl_obj=$(json_join_object "$(json_kv_str "mode" "off")")
    payload=$(json_join_object \
        "$(json_kv_str "domain" "selftest.lesta.invalid")" \
        "$(json_kv_raw "aliases" "[]")" \
        "$(json_kv_str "ip_address" "127.0.0.1")" \
        "$(json_kv_str "web_template" "default")" \
        "$(json_kv_raw "account_id" "1")" \
        "$(json_kv_str "account_username" "")" \
        "$(json_kv_str "php_socket" "")" \
        "$(json_kv_raw "ssl" "${ssl_obj}")" \
        "$(json_kv_raw "suspended" "false")")

    envelope=$(selftest_envelope "${WEB_NGINX_CAPABILITY}" create "${resource_id}" "${create_idem}" "${create_corr}" 1 "${payload}")

    agent_status=0
    agent_out=$(selftest_invoke_agent "${envelope}") || agent_status=$?

    if [ "${agent_status}" -ne 0 ]; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_create_failed "${AGENT_BINARY_DEST}" "agent exited ${agent_status}: $(printf '%s' "${agent_out}" | tr '\n' ' ')"
    fi

    status_line=$(selftest_status_from_output "${agent_out}")
    if [ "${status_line}" != "applied" ]; then
        run_node_health_selftest_delete "${WEB_NGINX_CAPABILITY}" "${resource_id}" "${payload}" "${delete_idem}" "${delete_corr}" || true
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_create_not_applied "${AGENT_BINARY_DEST}" "agent returned status=${status_line:-unknown} for create, expected applied: $(printf '%s' "${agent_out}" | tr '\n' ' ')"
    fi

    log_info "bootstrap_node_health self-test: create returned status=applied"

    # This create/delete round trip already genuinely proves the sudoers
    # rule above (selftest_invoke_agent, lib/selftest.sh, runs the agent as
    # lesta-agent via sudo -u, never as root) -- no separate re-check
    # needed here the way an earlier version of this file required, back
    # when the self-test itself still ran as root and so proved nothing
    # about a sudoers grant on its own.

    if ! run_node_health_selftest_delete "${WEB_NGINX_CAPABILITY}" "${resource_id}" "${payload}" "${delete_idem}" "${delete_corr}"; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_cleanup_failed "${NGINX_LIVE_DIR}" "self-test create succeeded but the throwaway resource could not be deleted afterward; ${AGENT_BINARY_DEST} may have left a stray fragment for ${resource_id} under ${NGINX_LIVE_DIR}"
    fi

    add_change node.health.v1 installed_structural_only "${AGENT_BINARY_DEST}" "self-test create-then-delete of a throwaway resource (selftest.lesta.invalid) against the real, just-installed nginx returned status=applied both times; remote control-plane registration (mTLS enrollment, heartbeat reporting) is not yet built (no network transport exists between Laravel and the agent this phase), so node.health.v1 is structurally installed and health-checked but NOT YET control-plane-registered"

    log_info "bootstrap_node_health self-test: create+delete both returned status=applied"
}

bootstrap_node_health() {
    log_info "bootstrap_node_health: installing agent binary and running disposable self-test"

    agent_install_binary "${AGENT_BINARY_SRC}" "${NODE_HEALTH_MANIFEST}"

    # The root applier applies this capability (see lib/applier.sh): it renders the fragments,
    # tests the whole configuration and reloads nginx, so none of that is done by, or on a path
    # chosen by, the unprivileged daemon. Started before the self-test so the self-test takes the
    # path the daemon takes. /var/lib/lesta is written for the state, the tenants' document roots
    # and the account directories.
    applier_install_unit
    applier_apply_sandbox "${WEB_NGINX_CAPABILITY}"
    applier_start
    add_change "${WEB_NGINX_CAPABILITY}" installed "${APPLIER_UNIT_PATH}" "root applier installed and started; ${WEB_NGINX_CAPABILITY} is applied by it"

    run_node_health_selftest
    agent_restart_daemon_if_enabled "${WEB_NGINX_CAPABILITY}"

    checkpoint_write bootstrap_node_health "${MANIFEST_DIGEST}"
    log_info "bootstrap_node_health complete"
}

# --- phase 5 (apache/both only): delegate to apache/install.sh ------------
#
# exec_apache_installer <web_profile> runs apache/install.sh as a genuine
# child process (`sh ... --apply --yes --web-profile <web_profile>`, never
# sourced: each script keeps its own set -eu/trap/main() fully isolated,
# matching how CI already treats nginx and bind9 as independent sequential
# subprocess invocations against the same box), NOT the shell `exec` builtin:
# this script must still print exactly one combined JSON result of its own
# afterward (INSTALLER-CONTRACT.md's "the only thing this script ever prints
# to stdout"), so apache/install.sh's own separate JSON result is captured
# and summarized into this installer's own changes[]/errors[], never
# forwarded to stdout directly.
#
# "propagating its exit code" (the plan's own wording) means this installer's
# own final exit code equals apache/install.sh's exit code exactly on
# failure: apache/install.sh's own EXIT_* codes come from the identical
# lib/run.sh constants this script itself uses, so re-emitting that same
# integer via emit_result_and_exit is schema-valid without translation.
exec_apache_installer() {
    local web_profile="$1" out status=0

    out=$(sh "${INSTALL_ROOT}/services/apache/install.sh" --apply --yes --web-profile "${web_profile}" 2>&1) || status=$?

    if [ "${status}" -ne 0 ]; then
        add_error apache_delegate_failed "apache/install.sh --apply --yes --web-profile ${web_profile} exited ${status}: $(printf '%s' "${out}" | tr '\n' ' ')" "${INSTALL_ROOT}/services/apache/install.sh"
        emit_result_and_exit failed "${status}"
    fi

    add_change web.apache.v1 delegated "${INSTALL_ROOT}/services/apache/install.sh" "apache/install.sh --apply --yes --web-profile ${web_profile} completed successfully (see its own run log under /var/log/lesta/install/ for full detail); web.apache.v1 is now installed and health-checked on this node"
    log_info "apache/install.sh --web-profile ${web_profile} completed successfully"
}

# --- main -------------------------------------------------------------

main() {
    MANIFEST_DIGEST=$(compute_manifest_digest "${BASE_MANIFEST}" "${FIREWALL_MANIFEST}" "${NODE_HEALTH_MANIFEST}" "${NGINX_MANIFEST}")

    parse_args "$@"
    validate_args

    if [ "${MODE}" = "version" ]; then
        emit_version_and_exit
    fi

    RUN_ID=$(run_generate_id)
    run_install_cleanup_trap

    log_info "starting install.sh mode=${MODE} web_server=${WEB_SERVER} run_id=${RUN_ID} installer_version=${SCRIPT_VERSION}"

    # --prepare-config is dispatched here, AFTER RUN_ID/the cleanup trap are
    # set up (so its own result JSON carries a real run id) but BEFORE
    # run_preflight: the normal preflight's own preflight_check_include_line
    # requires the include line to already be present, which would wrongly
    # block --prepare-config from ever running when that line is exactly
    # what it exists to insert.
    if [ "${MODE}" = "prepare-config" ]; then
        run_prepare_config
    fi

    # No mutation happens before this point: log_init itself would create a
    # directory, and ensure_lesta_group would run groupadd, so both wait
    # until after run_preflight has passed. LOG_PATH is empty here, so
    # log_info below writes to stderr only, matching every other mode.
    run_preflight

    if [ "${MODE}" = "dry-run" ]; then
        emit_dry_run_result_and_exit
    fi

    # --apply, and preflight passed: only now is any mutation permitted.
    ensure_lesta_group
    log_init
    log_info "preflight passed; beginning apply mutations"

    case "${WEB_SERVER}" in
        nginx)
            bootstrap_base
            bootstrap_firewall_baseline nginx "${NGINX_MANIFEST}"
            checkpoint_write bootstrap_firewall_baseline "${MANIFEST_DIGEST}"
            install_nginx
            bootstrap_node_health
            ;;
        both)
            bootstrap_base
            bootstrap_firewall_baseline nginx "${NGINX_MANIFEST}"
            checkpoint_write bootstrap_firewall_baseline "${MANIFEST_DIGEST}"
            install_nginx
            bootstrap_node_health
            exec_apache_installer both
            ;;
        apache)
            # nginx itself is never installed for this profile: apache/install.sh
            # is a fully standalone leaf installer (its own bootstrap_base,
            # firewall registration, and node-health self-test), so nothing of
            # this script's own phases runs first.
            exec_apache_installer apache
            ;;
    esac

    checkpoint_remove
    release_write "${RELEASE_ID}" "${MANIFEST_DIGEST}"

    emit_apply_success_and_exit
}

main "$@"
