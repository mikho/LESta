#!/bin/sh
# shellcheck shell=sh
# dash (the only /bin/sh on Ubuntu 24.04/26.04) supports local; the single
# file-wide directive below (it appears before this file's first command)
# suppresses SC3043 for every `local` use in this file.
# shellcheck disable=SC3043
#
# .install/services/mail/install.sh
#
# Bootstrap installer for the mail.smtp-imap.v1 capability: takes a bare
# Ubuntu 24.04/26.04 node (or one that already has other leaf-service
# capabilities bootstrapped) to a state where the Go agent's own
# mailProductionConfig() preconditions (agent/cmd/lesta-agent/main.go) are
# met and mail.smtp-imap.v1 is structurally installed and health-checked,
# per .install/INSTALLER-CONTRACT.md.
#
# Mirrors bind9/install.sh's own overall structure (ports + firewall +
# include-line preflight), doubled and adapted for two subsystems (Exim and
# Dovecot) instead of one. The one real structural difference from every
# other installer in this family: Exim's own prerequisite is NOT an
# include-line into a pre-existing, operator-owned file the way nginx.conf/
# named.conf/dovecot.conf are. Exim's config format has exactly one begin
# acl/begin routers/begin transports/begin authenticators section each, and
# Debian's default split-config assembly already defines all four --
# .include-ing a second, separate file into that produces duplicate-section
# errors, not a working config (confirmed directly against
# agent/internal/capability/mail/config.go's own EximStaticConfPath doc
# comment, which documents this exact constraint). So install_mail below
# takes full ownership of /etc/exim4/exim4.conf itself (forcing Debian's
# own dc_use_split_config='false', its own sanctioned "I want full manual
# control" switch), writing one complete, self-contained config every
# apply, exactly matching the shape agent/internal/capability/mail/
# harness_test.go's own disposable-Exim proof already used. Dovecot's own
# config format has no such restriction (its real packaging already ships
# `!include_try conf.d/*.conf` by default), so DovecotConfPath keeps the
# familiar separate-file-plus-include-line shape every other installer
# uses.
#
# TLS for the submission (587)/smtps (465)/imaps (993) listeners reuses the
# existing WebDomain+ACME flow rather than inventing new integration:
# --mail-hostname <fqdn> names a real hostname an operator has already
# created a WebDomain for (any web profile) and let Phase 11's own real
# ACME issuance produce a certificate for, at tls.acme.v1's own real,
# fixed path convention (/var/lib/lesta/acme/certs/<fqdn>/{fullchain,
# privkey}.pem). Preflight fails closed if that certificate doesn't exist
# yet -- this installer never issues one itself.
#
# --offline-bundle support mirrors mariadb/install.sh's own precedent
# exactly (the closest existing multi-package bundle): exim4-daemon-heavy,
# dovecot-imapd/dovecot-lmtpd/dovecot-sieve, and, when selected,
# clamav-daemon/clamav-freshclam and spamassassin/spamd are vendored and
# retained together as one bundle/one generation, since they are installed
# and rolled back as a unit here, the same "one shared package underlies
# both" framing mariadb/install.sh's own comment uses for its two systemd
# instances. The bundle must hold exactly the scanners selected (see
# preflight_check_bundle_matches_scanners).
#
# Antivirus and antispam scanning are optional, off on a new node: clamd
# alone keeps its signature database in memory (about 1 GB resident) and
# spamd starts three ~130 MB Perl processes, so they are installed only with
# --antivirus / --antispam, each its own capability (mail.antivirus.v1,
# mail.antispam.v1) with a presence marker the agent reports, so the panel
# offers the per-domain switch only where the scanner exists. Without a
# flag a re-run keeps what the node has; --no-antivirus / --no-antispam
# stop the daemon and purge exactly the packages it brought. When selected,
# clamd and spamd are installed and health-probed like every other daemon
# this installer manages.
# domains.list's own sibling antivirus.list/antispam.list flag files (the Go
# agent has rendered these unconditionally since Phase 30, previously never
# read by anything) now gate a new acl_check_data: stanza via ACL variables
# ($acl_m_av/$acl_m_spam) accumulated once per accepted recipient in
# acl_check_rcpt, since a single message's DATA phase has no single
# unambiguous "$domain" when multiple hosted-domain recipients are in the
# same transaction -- the RCPT-time accumulation is message-scoped and
# survives to DATA time, exactly the mechanism Exim's own ACL variable
# design exists for. Both `malware`/`spam` ACL conditions use /defer_ok,
# which makes a scanner error count as "not found": a scanner that is down
# lets mail through unscanned rather than deferring it. That is why a
# scanner that is not installed must not be offered at all, and why the
# condition is left out of exim4.conf entirely when its scanner is off.
#
# Real CI is this scanning path's own proof, not a local dry run: real
# ClamAV virus detection is proven with an EICAR test string (the standard,
# harmless, industry-wide test signature every AV engine recognizes without
# needing a real virus sample), and real SpamAssassin detection with
# GTUBE (its own equivalent standard test string). Exim itself never
# eagerly connects to av_scanner/spamd_address at config-load or restart
# time (confirmed: these are plain option strings, connected to lazily only
# when a real message actually reaches the DATA ACL) -- unlike Dovecot's own
# postinst-restart-ordering hazard elsewhere in this file, a broken or
# not-yet-started clamd/spamd would NOT fail exim4 -bV or systemctl restart
# exim4 outright, so this installer adds its own explicit, hard-failing
# health probe for both daemons instead (mirroring mail_health_probe's own
# real TCP-probe convention), rather than trusting Exim's own lenient
# config-load behavior to ever catch a daemon that never actually started.
set -eu

# --- constants -------------------------------------------------------------

SCRIPT_VERSION="1.0.0"
RELEASE_ID="2026.09.13"
MAIL_SMTP_IMAP_CAPABILITY="mail.smtp-imap.v1"
SUDOERS_LESTA_MAIL_PATH="/etc/sudoers.d/lesta-mail"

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
# shellcheck source=../../lib/prepare-config.sh
. "${INSTALL_ROOT}/lib/prepare-config.sh"
# shellcheck source=../../lib/firewall.sh
. "${INSTALL_ROOT}/lib/firewall.sh"
# shellcheck source=../../lib/agent.sh
. "${INSTALL_ROOT}/lib/agent.sh"
# shellcheck source=../../lib/selftest.sh
. "${INSTALL_ROOT}/lib/selftest.sh"
# shellcheck source=../../lib/offline-bundle.sh
. "${INSTALL_ROOT}/lib/offline-bundle.sh"

BASE_MANIFEST="${INSTALL_ROOT}/base/manifest.json"
FIREWALL_MANIFEST="${INSTALL_ROOT}/services/firewall/manifest.json"
NODE_HEALTH_MANIFEST="${INSTALL_ROOT}/services/node-health/manifest.json"
MAIL_MANIFEST="${INSTALL_ROOT}/services/mail/manifest.json"

AGENT_BINARY_SRC="${REPO_ROOT}/agent/dist/lesta-agent-linux-amd64"

# Fixed production paths/identity. Mirrors agent/cmd/lesta-agent/main.go's
# own mailProductionConfig() exactly -- these two files are the only two
# places these literals may ever appear; keep them in lockstep.
EXIM_CONF_PATH="/etc/exim4/exim4.conf"
EXIM_UPDATE_CONF="/etc/exim4/update-exim4.conf.conf"
EXIM_LIVE_DIR="/etc/exim4/lesta.d"
EXIM_DATA_DIR="/etc/exim4/lesta.d/data"
EXIM_PID_FILE="/var/run/exim4/exim.pid"
EXIM_SPOOL_DIR="/var/spool/exim4"

DOVECOT_CONF_PATH="/etc/dovecot/dovecot.conf"
LESTA_DOVECOT_CONF="/etc/dovecot/lesta.conf"
# MAIL_SECRET_GROUP owns what Exim and Dovecot must read but nothing else may. It must match the
# agent's mailAppliedConfig SecretGroup (agent/cmd/lesta-agent/applier.go).
MAIL_SECRET_GROUP="lesta-mail"
DOVECOT_LIVE_DIR="/etc/dovecot/lesta.d"
DOVECOT_PASSWD_PATH="/etc/dovecot/lesta.d/passwd"

MAIL_STATE_ROOT="/var/lib/lesta/mail"
SIEVE_DIR="/var/lib/lesta/mail/sieve"
DKIM_KEY_ROOT="/var/lib/lesta/mail/dkim"
VMAIL_HOME="/var/lib/lesta/mail/vmail"

ACME_CERTS_ROOT="/var/lib/lesta/acme/certs"
# Read by the agent's tls.acme.v1: the key of this host name is written for Exim (mail_share_tls_key_with_exim).
MAIL_HOSTNAME_PATH="/etc/lesta/mail-hostname"

# Real, fixed paths ClamAV's/SpamAssassin's own Debian packaging default to
# (clamav-daemon's own /etc/clamav/clamd.conf LocalSocket; spamd's own
# always-loopback-only listener) -- never operator-configurable, matching
# every other daemon endpoint literal in this file.
CLAMD_SOCKET="/run/clamav/clamd.ctl"
SPAMD_PORT=783

# The optional scanners: their capabilities and the presence markers the
# agent stats to report them (agent/cmd/lesta-agent/main.go's
# CapabilityStateRoots). Outside MAIL_STATE_ROOT on purpose, so nothing the
# mail capability does to its own state root can touch them.
MAIL_ANTIVIRUS_CAPABILITY="mail.antivirus.v1"
MAIL_ANTISPAM_CAPABILITY="mail.antispam.v1"
ANTIVIRUS_MARKER_DIR="/var/lib/lesta/mail-antivirus"
ANTISPAM_MARKER_DIR="/var/lib/lesta/mail-antispam"
ANTIVIRUS_PACKAGES="clamav-daemon clamav-freshclam"
# Installed without Recommends like every package LESta installs; the two
# recommended packages spam scoring does need are named: libmail-spf-perl
# (SPF checks, among SpamAssassin's strongest signals) and gnupg (sa-update
# verifies rule updates with it). Left out: spamc, sa-compile (a C compiler
# and make), DMARC and BSD::Resource.
ANTISPAM_PACKAGES="spamassassin spamd libmail-spf-perl gnupg"
# What --no-antispam purges: never gnupg, which other tools on the node use.
ANTISPAM_PURGE_PACKAGES="spamassassin spamd libmail-spf-perl"

# CHECKPOINT_PATH/RELEASE_PATH: this installer's own paths, distinct from
# every other leaf-service installer's own (see lib/checkpoint.sh's own top
# comment).
export CHECKPOINT_PATH="/var/lib/lesta/install/mail.checkpoint"
export RELEASE_PATH="/etc/lesta/mail-release"

# --- globals (all pre-declared for `set -u` safety) -------------------------

MODE=""
YES=0
MAIL_HOSTNAME=""
OFFLINE_BUNDLE=""
# on, off, or empty (keep what the node has; off on a new node), as asked
# on the command line; ANTIVIRUS/ANTISPAM hold the resolved on/off.
ANTIVIRUS_REQUESTED=""
ANTISPAM_REQUESTED=""
ANTIVIRUS="off"
ANTISPAM="off"
RUN_ID=""
MANIFEST_DIGEST=""
CHANGES=""
ERRORS=""

# --- usage / argument parsing ----------------------------------------------

usage() {
    cat <<'USAGE' >&2
Usage: install.sh --dry-run|--apply|--version|--prepare-config [--mail-hostname <fqdn>] [--antivirus|--no-antivirus] [--antispam|--no-antispam] [--offline-bundle <path>] [--yes] [--help]

  --dry-run                Run preflight and report what would change. No mutation.
  --apply                  Apply the installer. Requires --yes and --mail-hostname.
  --version                Print installer version and exit.
  --prepare-config         Opt-in alternative to the documented manual
                           prerequisite: automatically appends
                           '!include /etc/dovecot/lesta.conf' to
                           dovecot.conf if not already present, then exits
                           -- it never runs preflight or performs any of
                           --dry-run/--apply's own mutations. There is no
                           equivalent step for Exim: this installer writes
                           /etc/exim4/exim4.conf itself outright (see this
                           file's own top comment for why). Requires --yes.
                           Idempotent. Never invoked implicitly.
  --mail-hostname <fqdn>   Required with --dry-run/--apply. The real
                           hostname this node's mail service identifies as
                           (its own TLS certificate's subject, used for
                           submission/smtps/imaps). A WebDomain for this
                           hostname must already exist and have a real
                           ACME-issued certificate at
                           /var/lib/lesta/acme/certs/<fqdn>/{fullchain,
                           privkey}.pem before this installer will apply --
                           see this file's own top comment.
  --antivirus              Install ClamAV (clamd + freshclam, about 1 GB of
                           memory) and offer per-domain virus scanning.
  --no-antivirus           Stop ClamAV and purge the packages it brought.
                           Without either flag a re-run keeps what the node
                           has; a new node gets no virus scanner.
  --antispam               Install SpamAssassin (spamd, about 130 MB) and
                           offer per-domain spam scoring.
  --no-antispam            Stop spamd and purge the packages it brought.
                           Without either flag a re-run keeps what the node
                           has; a new node gets no spam scorer.
  --offline-bundle <path>  Optional. Installs exim4-daemon-heavy and
                           dovecot-imapd/dovecot-lmtpd/dovecot-sieve from a
                           pre-vendored, checksum-verified bundle (see
                           .install/scripts/build-release.sh) instead of a
                           live apt-get install, requiring no network
                           access. Every package is retained and rolled
                           back together as one generation. The bundle must
                           hold ClamAV and SpamAssassin exactly when they
                           are selected.
  --yes                    Required with --apply/--prepare-config: non-interactive confirmation.
  --help                   Print this message.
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
            --mail-hostname)
                [ "$#" -ge 2 ] || fail_invocation "--mail-hostname requires a value"
                MAIL_HOSTNAME="$2"
                shift 2
                ;;
            --mail-hostname=*)
                MAIL_HOSTNAME="${1#--mail-hostname=}"
                shift
                ;;
            --antivirus | --no-antivirus)
                [ -z "${ANTIVIRUS_REQUESTED}" ] || fail_invocation "only one of --antivirus/--no-antivirus may be given"
                if [ "$1" = "--antivirus" ]; then ANTIVIRUS_REQUESTED="on"; else ANTIVIRUS_REQUESTED="off"; fi
                shift
                ;;
            --antispam | --no-antispam)
                [ -z "${ANTISPAM_REQUESTED}" ] || fail_invocation "only one of --antispam/--no-antispam may be given"
                if [ "$1" = "--antispam" ]; then ANTISPAM_REQUESTED="on"; else ANTISPAM_REQUESTED="off"; fi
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

# hostname_pattern-equivalent check: lowercase letters/digits/hyphens per
# label, at least one dot, mirroring agent/internal/capability/mail's own
# domainPattern shape exactly (this installer's --mail-hostname ultimately
# becomes primary_hostname/tls_certificate lookups inside exim4.conf, so it
# must be a real, syntactically valid hostname).
validate_mail_hostname() {
    case "${MAIL_HOSTNAME}" in
        '') return 1 ;;
    esac

    printf '%s' "${MAIL_HOSTNAME}" | grep -Eq '^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'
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
            return 0
            ;;
        dry-run | apply) ;;
        *)
            fail_invocation "exactly one of --dry-run, --apply, --version, or --prepare-config is required"
            ;;
    esac

    if [ "${MODE}" = "apply" ] && [ "${YES}" -ne 1 ]; then
        fail_invocation "--apply requires --yes"
    fi

    if ! validate_mail_hostname; then
        fail_invocation "--mail-hostname <fqdn> is required and must be a valid hostname (got: '${MAIL_HOSTNAME}')"
    fi
}

# mail_scanner_present <marker_dir> <unit...> -> 0 when the node has this
# scanner: its marker exists, or (a node installed before the scanners were
# optional, which had both unconditionally) one of its units is enabled.
mail_scanner_present() {
    local marker="$1" unit
    shift

    [ -d "${marker}" ] && return 0

    for unit in "$@"; do
        [ -n "${unit}" ] || continue
        systemctl is-enabled --quiet "${unit}" 2>/dev/null && return 0
    done

    return 1
}

# mail_package_installed <package> -> 0 when dpkg has it fully installed.
mail_package_installed() {
    dpkg-query -W -f='${Status}' "$1" 2>/dev/null | grep -q 'install ok installed'
}

# resolve_scanners sets ANTIVIRUS/ANTISPAM to on or off: what was asked, or
# else what the node already has. Read-only, so --dry-run reports it too.
resolve_scanners() {
    if [ -n "${ANTIVIRUS_REQUESTED}" ]; then
        ANTIVIRUS="${ANTIVIRUS_REQUESTED}"
    elif mail_scanner_present "${ANTIVIRUS_MARKER_DIR}" clamav-daemon; then
        ANTIVIRUS="on"
    fi

    if [ -n "${ANTISPAM_REQUESTED}" ]; then
        ANTISPAM="${ANTISPAM_REQUESTED}"
    elif mail_scanner_present "${ANTISPAM_MARKER_DIR}" "$(discover_spamd_unit_name)"; then
        ANTISPAM="on"
    fi
}

# --- result accumulation / emission -----------------------------------------

manifest_capabilities_required_json() {
    local items item lines=""

    items=$(manifest_extract_array "${MAIL_MANIFEST}" "depends_on")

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
    provided_json=$(json_array_from_lines "$(json_str "${MAIL_SMTP_IMAP_CAPABILITY}")")

    result=$(json_join_object \
        "$(json_kv_str "schema_version" "1")" \
        "$(json_kv_str "installer" "lesta-bootstrap")" \
        "$(json_kv_str "service" "mail")" \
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

mail_would_install_note() {
    if [ -n "${OFFLINE_BUNDLE}" ]; then
        printf 'every vendored .deb in %s would be sha256-verified against %s/%s, then installed offline via dpkg -i (no network access required)%s' \
            "${OFFLINE_BUNDLE}" "${OFFLINE_BUNDLE}" "${BUNDLE_MANIFEST_FILENAME}" "$(offline_bundle_would_retain_note mail "${OFFLINE_BUNDLE}" exim4-daemon-heavy)"
    else
        printf 'exim4-daemon-heavy and dovecot-imapd/dovecot-lmtpd/dovecot-sieve would be installed'
    fi

    printf '; antivirus (%s) %s; antispam (%s) %s' \
        "${ANTIVIRUS_PACKAGES}" "$(mail_scanner_note "${ANTIVIRUS}" clamav-daemon)" \
        "${ANTISPAM_PACKAGES}" "$(mail_scanner_note "${ANTISPAM}" spamd)"
}

# mail_scanner_note <on|off> <package> -> what --apply would do with one scanner.
mail_scanner_note() {
    if [ "$1" = "on" ]; then
        printf 'would be installed, enabled and health-probed'
    elif mail_package_installed "$2"; then
        printf 'would be stopped and its packages purged if present'
    else
        printf 'would not be installed'
    fi
}

emit_dry_run_result_and_exit() {
    local install_state
    install_state=$(preflight_classify_install_state)

    add_change base.os.v1 would_ensure /etc/lesta "base directories and lesta/lesta-agent identity would be created or verified; install-state classification: ${install_state}"
    add_change firewall.baseline.v1 would_apply "${NFT_TABLE_PATH}" "deny-by-default nftables table would be loaded and ${FIREWALL_UNIT_PATH} installed and enabled, unioned with any other service already registered on this node"
    add_change node.health.v1 would_install "${AGENT_BINARY_DEST}" "vendored agent binary would be checksum-verified and copied into place, then self-tested by creating and deleting a throwaway mail domain against the real, just-installed exim/dovecot"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" would_install "${OFFLINE_BUNDLE}" "$(mail_would_install_note); ${EXIM_CONF_PATH} would be written outright (non-split mode) with a real ACL/router/transport/authenticator config (with a malware/spam gate only for the scanners selected) for hostname ${MAIL_HOSTNAME}, using the certificate at ${ACME_CERTS_ROOT}/${MAIL_HOSTNAME}/; ${LESTA_DOVECOT_CONF} would be written and !include-d from ${DOVECOT_CONF_PATH}; the vmail system identity would be created; exim4 and dovecot would be enabled, restarted, and health-probed"

    emit_result_and_exit would_change "${EXIT_OK}"
}

emit_apply_success_and_exit() {
    log_info "install.sh apply completed successfully"
    emit_result_and_exit applied "${EXIT_OK}"
}

# --- preflight orchestration --------------------------------------------

preflight_check_dovecot_include() {
    local status=0

    check_lesta_include_present "${DOVECOT_CONF_PATH}" "${LESTA_DOVECOT_CONF}" "!include" || status=$?

    case "${status}" in
        0)
            return 0
            ;;
        1)
            add_error dovecot_conf_missing "dovecot.conf not found at ${DOVECOT_CONF_PATH}; install dovecot-core first, then add this line inside dovecot.conf itself: !include ${LESTA_DOVECOT_CONF}" "${DOVECOT_CONF_PATH}"
            return 1
            ;;
        *)
            add_error dovecot_conf_missing_include "${DOVECOT_CONF_PATH} exists but has no !include ${LESTA_DOVECOT_CONF} line. Add that exact line by hand, or rerun with --prepare-config." "${DOVECOT_CONF_PATH}"
            return 1
            ;;
    esac
}

run_prepare_config() {
    local status=0

    insert_lesta_include_if_missing "${DOVECOT_CONF_PATH}" "${LESTA_DOVECOT_CONF}" "!include" "!include ${LESTA_DOVECOT_CONF}" append || status=$?

    case "${status}" in
        0)
            add_change "${MAIL_SMTP_IMAP_CAPABILITY}" config_prepared "${DOVECOT_CONF_PATH}" "!include ${LESTA_DOVECOT_CONF} is now present in dovecot.conf itself (either it was already there, a no-op, or it was just appended)"
            emit_result_and_exit applied "${EXIT_OK}"
            ;;
        1)
            add_error dovecot_conf_missing "dovecot.conf not found at ${DOVECOT_CONF_PATH}; install dovecot-core first (apt-get install -y dovecot-core), then rerun --prepare-config or add the include line by hand." "${DOVECOT_CONF_PATH}"
            emit_result_and_exit failed "${EXIT_PREFLIGHT_CONFLICT}"
            ;;
        *)
            add_error dovecot_conf_prepare_failed "failed to append the include line to ${DOVECOT_CONF_PATH}; investigate manually before retrying." "${DOVECOT_CONF_PATH}"
            emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
            ;;
    esac
}

# preflight_check_conflicting_mta_packages
# Refuses to displace an existing, operator-managed alternative MTA
# package, mirroring bind9/install.sh's own identical conflicting-DNS-
# resolver-package precedent. exim4-daemon-light/exim4-daemon-heavy are
# never flagged here (installing the right one is this installer's own
# job); a DIFFERENT MTA entirely is what this refuses to displace.
preflight_check_conflicting_mta_packages() {
    if dpkg -l 2>/dev/null | grep -E '^ii[[:space:]]+(postfix|sendmail|sendmail-bin|opensmtpd|msmtp-mta)\b' >/dev/null 2>&1; then
        add_error conflicting_package "postfix, sendmail, opensmtpd, or msmtp-mta is already installed (dpkg -l); this installer refuses to displace an existing MTA package" ""
        return 1
    fi

    return 0
}

# preflight_check_mail_tls_certificate
# Fails closed rather than installing with no real TLS material at all: see
# this file's own top comment for the WebDomain+ACME reuse this depends on.
preflight_check_mail_tls_certificate() {
    local cert_dir="${ACME_CERTS_ROOT}/${MAIL_HOSTNAME}"

    if [ ! -f "${cert_dir}/fullchain.pem" ] || [ ! -f "${cert_dir}/privkey.pem" ]; then
        add_error mail_tls_certificate_missing "no certificate found at ${cert_dir}/{fullchain,privkey}.pem for --mail-hostname ${MAIL_HOSTNAME}; create a WebDomain for this hostname first (any web profile) and let the existing ACME flow issue its certificate, then rerun this installer" "${cert_dir}"
        return 1
    fi

    return 0
}

run_preflight() {
    local os_id os_version_id arch supported dir protocol port failed=0

    if [ "$(id -u)" -ne 0 ]; then
        add_error not_root "install.sh must run as root (uid 0)" ""
        emit_result_and_exit failed "${EXIT_UNSUPPORTED_PLATFORM}"
    fi

    os_id=$(preflight_os_release_field ID)
    os_version_id=$(preflight_os_release_field VERSION_ID)
    supported=$(manifest_extract_array "${MAIL_MANIFEST}" "supported_ubuntu")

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

    # Port 993 is owned by dovecot, not exim4: an idempotent re-apply must
    # recognize each daemon's own already-listening process as expected,
    # not just exim4's -- discovered via a real CI failure where a
    # perfectly healthy re-apply was rejected as "port 993/tcp is already
    # in use by 'dovecot'" because this loop named exim4 as the expected
    # owner for every port uniformly.
    while IFS=' ' read -r protocol port; do
        if [ -z "${protocol}" ] || [ -z "${port}" ]; then
            continue
        fi

        case "${port}" in
            993) preflight_check_port_free "${port}" "${protocol}" dovecot || failed=1 ;;
            *) preflight_check_port_free "${port}" "${protocol}" exim4 || failed=1 ;;
        esac
    done <<PORTS
$(manifest_extract_port_specs "${MAIL_MANIFEST}")
PORTS

    preflight_check_conflicting_mta_packages || failed=1
    preflight_check_lesta_identity || failed=1
    preflight_check_dovecot_include || failed=1
    preflight_check_mail_tls_certificate || failed=1

    if [ -n "${OFFLINE_BUNDLE}" ]; then
        if preflight_check_offline_bundle_present "${OFFLINE_BUNDLE}"; then
            preflight_check_bundle_matches_scanners || failed=1
        else
            failed=1
        fi
    fi

    if [ "${failed}" -ne 0 ]; then
        emit_result_and_exit failed "${EXIT_PREFLIGHT_CONFLICT}"
    fi

    log_info "preflight passed"
}

# preflight_check_bundle_matches_scanners -> an offline bundle installs every
# package it declares, so it must hold clamav-daemon exactly when antivirus
# is on and spamd exactly when antispam is on; anything else would put a
# scanner on the node that nobody selected, or leave a selected one out.
preflight_check_bundle_matches_scanners() {
    local names status=0 has

    names=$(offline_bundle_artifact_names "${OFFLINE_BUNDLE}/${BUNDLE_MANIFEST_FILENAME}")

    has=off
    printf '%s\n' "${names}" | grep -q '^clamav-daemon_' && has=on
    if [ "${has}" != "${ANTIVIRUS}" ]; then
        add_error offline_bundle_scanner_mismatch "antivirus is ${ANTIVIRUS} but clamav-daemon in the offline bundle is ${has}: rebuild the bundle to match, or pass --antivirus/--no-antivirus to match the bundle" "${OFFLINE_BUNDLE}"
        status=1
    fi

    has=off
    printf '%s\n' "${names}" | grep -q '^spamd_' && has=on
    if [ "${has}" != "${ANTISPAM}" ]; then
        add_error offline_bundle_scanner_mismatch "antispam is ${ANTISPAM} but spamd in the offline bundle is ${has}: rebuild the bundle to match, or pass --antispam/--no-antispam to match the bundle" "${OFFLINE_BUNDLE}"
        status=1
    fi

    return "${status}"
}

# --- phase 1: bootstrap_base (lib/bootstrap.sh) ------------------------

# --- phase 2: bootstrap_firewall_baseline -------------------------------
#
# Shared (lib/firewall.sh): registers mail's own four ports (25/465/587/993
# tcp) into its own fragment, then renders the union of every service's
# registered ports. See lib/firewall.sh's own top comment.

# --- phase 3: install_mail -----------------------------------------------

# mail_write_file <path> <content> <mode> writes content to path atomically
# (staged then renamed), mirroring mariadb/install.sh's own real
# structural-.cnf-fragment precedent exactly: unlike nginx/bind9's
# operator-preserved distro files, both files this function writes
# (exim4.conf, lesta.conf) are entirely install.sh-owned, rewritten in full
# on every apply.
mail_write_file() {
    local path="$1" content="$2" mode="$3"

    printf '%s' "${content}" > "${path}.tmp" || fail_step "${EXIT_MUTATION_FAILURE}" config_write_failed "${path}" "failed to write ${path}.tmp"
    chmod "${mode}" "${path}.tmp" || fail_step "${EXIT_MUTATION_FAILURE}" config_write_failed "${path}" "failed to chmod ${path}.tmp"
    mv -f "${path}.tmp" "${path}" || fail_step "${EXIT_MUTATION_FAILURE}" config_write_failed "${path}" "failed to rename ${path}.tmp into place"
}

# render_exim_conf prints the complete, self-contained Exim config this
# installer owns outright. Real relay-safety (only a locally-hosted,
# actually-existing mailbox may receive anonymous mail; anything else is
# refused), real SMTP AUTH on the submission ports (587/465) via Dovecot's
# own SASL backend, real DKIM signing on outbound mail for any domain with
# a real generated key (dkim_keys.list/dkim_selector.list, both rendered by
# the Go agent and kept in sync with each other since the active selector
# can change mid-rotation), and a real dnslookup router so authenticated
# users' own outbound mail actually reaches the internet -- not just the
# local relay-safety ACL. AUTH is only
# ever advertised once TLS is active (auth_advertise_hosts), so a
# credential is never sent in the clear.
render_exim_conf() {
    local av_option="" spam_option="" av_acl="" spam_acl=""

    # The scanner options and ACL conditions are written only for a scanner
    # that is selected: with /defer_ok, a condition whose scanner is missing
    # would let every message through unscanned while looking switched on.
    if [ "${ANTIVIRUS}" = "on" ]; then
        av_option="av_scanner = clamd:${CLAMD_SOCKET}"
        av_acl=$(cat <<'AVACL'
  deny    condition = ${if eq{$acl_m_av}{1}{1}{0}}
          malware = */defer_ok
          message = "This message contains a virus ($malware_name) and was rejected"
AVACL
)
    fi

    if [ "${ANTISPAM}" = "on" ]; then
        spam_option="spamd_address = 127.0.0.1 ${SPAMD_PORT}"
        spam_acl=$(cat <<'SPAMACL'
  warn    condition = ${if eq{$acl_m_spam}{1}{1}{0}}
          spam = Debian-exim:true/defer_ok
          add_header = X-Lesta-Spam-Score: $spam_score
          add_header = X-Lesta-Spam-Score-Int: ${if <{$spam_score_int}{0}{0}{$spam_score_int}}

  deny    condition = ${if eq{$acl_m_spam}{1}{1}{0}}
          condition = ${if >={${if def:spam_score_int{$spam_score_int}{0}}}{150}{1}{0}}
          message = "This message was rejected as spam (score: $spam_score)"
SPAMACL
)
    fi

    cat <<EXIMCONF
# Managed entirely by LESta's mail installer
# (.install/services/mail/install.sh). Any hand edits are overwritten on
# the next --apply.

exim_user = Debian-exim
exim_group = Debian-exim
spool_directory = ${EXIM_SPOOL_DIR}
log_file_path = /var/log/exim4/%slog
pid_file_path = ${EXIM_PID_FILE}
primary_hostname = ${MAIL_HOSTNAME}
qualify_domain = ${MAIL_HOSTNAME}
never_users = root

daemon_smtp_ports = 25 : 465 : 587
tls_on_connect_ports = 465
local_interfaces = <; 0.0.0.0

tls_certificate = ${ACME_CERTS_ROOT}/${MAIL_HOSTNAME}/fullchain.pem
tls_privatekey = ${ACME_CERTS_ROOT}/${MAIL_HOSTNAME}/privkey.pem
tls_advertise_hosts = *
auth_advertise_hosts = \${if def:tls_in_cipher {*}{}}

# TLS 1.2 and 1.3 only on every port, and no Exim version in the greeting (audit A-48). Ubuntu
# builds Exim with GnuTLS (a priority string); the OpenSSL form is there for another build.
.ifdef _HAVE_GNUTLS
tls_require_ciphers = NORMAL:-VERS-ALL:+VERS-TLS1.3:+VERS-TLS1.2
.endif
.ifdef _HAVE_OPENSSL
openssl_options = +no_sslv2 +no_sslv3 +no_tlsv1 +no_tlsv1_1
.endif
smtp_banner = \$smtp_active_hostname ESMTP \$tod_full

domainlist local_domains = lsearch;${EXIM_DATA_DIR}/domains.list

acl_smtp_mail = acl_check_mail
acl_smtp_rcpt = acl_check_rcpt
acl_smtp_data = acl_check_data
acl_not_smtp = acl_check_not_smtp

${av_option}
${spam_option}

begin acl

acl_check_mail:
  accept

acl_check_rcpt:
  accept  hosts = :

  deny    condition = \${if or{{eq{\$received_port}{587}}{eq{\$received_port}{465}}}}
          !authenticated = *
          message = "authentication required"

  # A mailbox sends only as an address in its own domain: Exim signs with the key of the sender's
  # domain, so another tenant's domain would leave DKIM-signed as theirs (audit A-08).
  deny    authenticated = *
          condition = \${if and{{!eq{\$sender_address}{}}{!eqi{\$sender_address_domain}{\${domain:\$authenticated_id}}}}}
          message = "the sender address must be in the domain of the mailbox you signed in with"

  accept  authenticated = *

  warn    domains = +local_domains
          condition = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/accounts.list}{yes}{no}}
          set acl_m_av = \${if eq{\${lookup{\$domain}lsearch{${EXIM_DATA_DIR}/antivirus.list}{1}{0}}}{1}{1}{\$acl_m_av}}
          set acl_m_spam = \${if eq{\${lookup{\$domain}lsearch{${EXIM_DATA_DIR}/antispam.list}{1}{0}}}{1}{1}{\$acl_m_spam}}

  accept  domains = +local_domains
          condition = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/accounts.list}{yes}{no}}

  # Mailing lists: a list restricted to its members (or its owner) refuses a
  # post from anyone else right here, at RCPT time, instead of accepting it and
  # sending a bounce to a forged sender afterwards. Authenticated submissions
  # were accepted above and are checked again by the list router itself.
  warn    domains = +local_domains
          condition = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/lists.list}{yes}{no}}
          set acl_m_av = \${if eq{\${lookup{\$domain}lsearch{${EXIM_DATA_DIR}/antivirus.list}{1}{0}}}{1}{1}{\$acl_m_av}}
          set acl_m_spam = \${if eq{\${lookup{\$domain}lsearch{${EXIM_DATA_DIR}/antispam.list}{1}{0}}}{1}{1}{\$acl_m_spam}}

  deny    domains = +local_domains
          condition = \${if and{{eq{\${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_posters.list}{yes}{no}}}{yes}}{!inlisti{\$sender_address}{\${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_posters.list}}}}}}
          message = "posting to this mailing list is restricted"

  deny    domains = +local_domains
          condition = \${if match{\${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/lists.list}}}{^:fail:}}
          message = "this mailing list has no members yet"

  accept  domains = +local_domains
          condition = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/lists.list}{yes}{no}}

  accept  domains = +local_domains
          condition = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_owners.list}{yes}{no}}

  warn    domains = +local_domains
          condition = \${lookup{\$domain}lsearch{${EXIM_DATA_DIR}/catchall.list}{yes}{no}}
          set acl_m_av = \${if eq{\${lookup{\$domain}lsearch{${EXIM_DATA_DIR}/antivirus.list}{1}{0}}}{1}{1}{\$acl_m_av}}
          set acl_m_spam = \${if eq{\${lookup{\$domain}lsearch{${EXIM_DATA_DIR}/antispam.list}{1}{0}}}{1}{1}{\$acl_m_spam}}

  accept  domains = +local_domains
          condition = \${lookup{\$domain}lsearch{${EXIM_DATA_DIR}/catchall.list}{yes}{no}}

  deny    domains = +local_domains
          message = "no such mailbox"

  deny    message = "relay not permitted"

# acl_m_av/acl_m_spam are message-scoped ACL variables accumulated once per
# accepted local recipient above (the "warn" immediately before each real
# accept), never reset between recipients: a single DATA transaction can
# carry recipients across multiple hosted domains with different
# antivirus_enabled/antispam_enabled settings, and there is no single
# unambiguous domain at DATA time the way there is per-recipient in
# acl_check_rcpt. Scanning applies if ANY accepted recipient's own domain
# opted in, matching what an admin who enabled it for their domain expects:
# every message actually delivered there gets scanned, not just messages
# where it happens to be the sole recipient. Both conditions use /defer_ok:
# a clamd/spamd that is briefly unreachable defers the message (a real,
# retried 4xx) rather than either hard-rejecting legitimate mail or
# silently accepting it unscanned.
acl_check_data:
${av_acl}

  # Spam is marked, not refused, so each mailbox can decide (its own
  # sensitivity, allow and block lists, in its Sieve script): every message
  # loses any score header a sender put on it, a scanned one gets
  # SpamAssassin's score (the integer one never below zero, for Sieve's
  # numeric comparison), and only an overwhelming score (15 or more, which
  # also covers SpamAssassin's GTUBE test pattern) is refused outright.
  warn    remove_header = X-Lesta-Spam-Score : X-Lesta-Spam-Score-Int

${spam_acl}

  accept

# Mail submitted on this server itself (sendmail, a site's PHP mail()) is
# not SMTP, so acl_check_data never sees it: it gets no score, and any score
# header the submitter wrote is removed, so nobody can push a message past
# a mailbox's Junk filing or into it.
acl_check_not_smtp:
  warn    remove_header = X-Lesta-Spam-Score : X-Lesta-Spam-Score-Int

  accept

begin routers

lesta_virtual_router:
  driver = accept
  domains = +local_domains
  condition = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/accounts.list}{yes}{no}}
  transport = lesta_lmtp_delivery

# Mailing lists. Both routers sit before the catch-all so a post to a list can
# never end up in the catch-all mailbox. A list address expands to its members;
# its bounces and replies-to-owner go to <list>-owner@, which expands to the
# owner. Everything a list's own data file says (members, prefix, owner) is
# validated by the agent to contain no character Exim treats as syntax.
lesta_list_owner_router:
  driver = redirect
  domains = +local_domains
  condition = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_owners.list}{yes}{no}}
  data = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_owners.list}}

lesta_list_router:
  driver = redirect
  domains = +local_domains
  condition = \${if and{{eq{\${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/lists.list}{yes}{no}}}{yes}}{or{{!eq{\${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_posters.list}{yes}{no}}}{yes}}{inlisti{\$sender_address}{\${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_posters.list}}}}}}}}
  data = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/lists.list}}
  allow_fail
  check_ancestor
  errors_to = \${local_part}-owner@\$domain
  headers_remove = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_prefix.list}{Subject}{}}
  headers_add = List-Id: <\$local_part.\$domain>\nList-Post: <mailto:\$local_part@\$domain>\nPrecedence: list\n\${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_replyto.list}{Reply-To: \$value\n}{}}\${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/list_prefix.list}{\${if match{\$h_subject:}{\\\\Q\$value\\\\E}{Subject: \$h_subject:\n}{Subject: \$value \$h_subject:\n}}}{}}

# A restricted list that declined the post above must not fall through to the
# catch-all: refuse it explicitly.
lesta_list_refuse_router:
  driver = redirect
  domains = +local_domains
  condition = \${lookup{\$local_part@\$domain}lsearch{${EXIM_DATA_DIR}/lists.list}{yes}{no}}
  allow_fail
  data = :fail: posting to this mailing list is restricted

lesta_catchall_router:
  driver = redirect
  domains = +local_domains
  data = \${lookup{\$domain}lsearch{${EXIM_DATA_DIR}/catchall.list}}

lesta_dnslookup_router:
  driver = dnslookup
  domains = ! +local_domains
  transport = remote_smtp
  ignore_target_hosts = <; 0.0.0.0 ; 127.0.0.0/8 ; ::1
  no_more

begin transports

remote_smtp:
  driver = smtp
  dkim_domain = \$sender_address_domain
  dkim_selector = \${lookup{\$sender_address_domain}lsearch{${EXIM_DATA_DIR}/dkim_selector.list}}
  dkim_private_key = \${lookup{\$sender_address_domain}lsearch{${EXIM_DATA_DIR}/dkim_keys.list}}

lesta_lmtp_delivery:
  driver = lmtp
  socket = /var/run/dovecot/lmtp
  user = Debian-exim

begin authenticators

dovecot_plain:
  driver = dovecot
  public_name = PLAIN
  server_socket = /var/run/dovecot/auth-client
  server_set_id = \$auth1

dovecot_login:
  driver = dovecot
  public_name = LOGIN
  server_socket = /var/run/dovecot/auth-client
  server_set_id = \$auth1
EXIMCONF
}

# render_dovecot_conf_23 prints the complete LESta-owned Dovecot 2.3 fragment
# !include-d from dovecot.conf (see preflight_check_dovecot_include).
# Virtual (non-system) mailboxes under a single shared vmail identity;
# passdb reads DovecotPasswdPath's own BLF-CRYPT hashes directly (rendered
# by the Go agent, see credentials.go); userdb is static since every
# virtual account shares the same uid/gid/home pattern. imap is TLS-only
# (imaps/993 only; the plaintext imap/143 listener is explicitly disabled,
# matching this capability's own manifest, which declares no port 143).
render_dovecot_conf_23() {
    cat <<DOVECOTCONF
# Managed entirely by LESta's mail installer
# (.install/services/mail/install.sh). Any hand edits are overwritten on
# the next --apply.

protocols = imap lmtp

mail_location = maildir:${VMAIL_HOME}/%d/%n
mail_uid = vmail
mail_gid = vmail

ssl = required
ssl_cert = <${ACME_CERTS_ROOT}/${MAIL_HOSTNAME}/fullchain.pem
ssl_key = <${ACME_CERTS_ROOT}/${MAIL_HOSTNAME}/privkey.pem
# TLS 1.2 and 1.3 only, whatever the package's default (audit A-48).
ssl_min_protocol = TLSv1.2

service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = 993
    ssl = yes
  }
}

service lmtp {
  # Only Exim delivers here: a socket anyone could write let any local user put mail in any
  # mailbox past Exim's checks and scanners (audit A-34).
  unix_listener lmtp {
    mode = 0600
    user = Debian-exim
  }
}

service auth {
  # Dovecot drops supplementary groups when a service drops privileges, so
  # the dovecot user's own ${MAIL_SECRET_GROUP} membership (granted below) alone
  # never reaches this process; extra_groups is Dovecot's own documented
  # per-service setting for exactly this. Needed to read DovecotPasswdPath
  # under /etc/dovecot/lesta.d (root:${MAIL_SECRET_GROUP} 0640).
  extra_groups = ${MAIL_SECRET_GROUP}
  unix_listener auth-client {
    mode = 0660
    user = Debian-exim
  }
}

passdb {
  driver = passwd-file
  args = scheme=BLF-CRYPT ${DOVECOT_PASSWD_PATH}
}

userdb {
  driver = static
  args = uid=vmail gid=vmail home=${VMAIL_HOME}/%d/%n
}

protocol lmtp {
  mail_plugins = \$mail_plugins sieve
  plugin {
    sieve = ${SIEVE_DIR}/%d/%n.sieve
  }
}
DOVECOTCONF
}

# dovecot_series prints the installed Dovecot's major.minor ("2.3" on Ubuntu 24.04, "2.4" on
# 26.04), or "2.3" when Dovecot cannot be run yet.
dovecot_series() {
    local version
    version=$(dovecot --version 2>/dev/null | cut -d' ' -f1 | cut -d. -f1,2)
    printf '%s' "${version:-2.3}"
}

# dovecot_disable_system_auth switches off Dovecot's stock system authentication. dovecot-core's own
# conf.d/10-auth.conf includes auth-system.conf.ext, which adds a PAM passdb next to LESta's: any
# local system user with a password could then log in over IMAP, a password-guessing path that
# bypasses sshd's own limits. Only the mailboxes in LESta's passwd file may authenticate. The line is
# commented out (not deleted) and the original kept beside it; a Dovecot package upgrade that writes
# the file back is caught again by the next run, and by the check after it.
DOVECOT_STOCK_AUTH_CONF="/etc/dovecot/conf.d/10-auth.conf"

dovecot_disable_system_auth() {
    [ -f "${DOVECOT_STOCK_AUTH_CONF}" ] || return 0
    grep -Eq '^[[:space:]]*!include[[:space:]]+auth-system\.conf\.ext' "${DOVECOT_STOCK_AUTH_CONF}" || return 0

    [ -f "${DOVECOT_STOCK_AUTH_CONF}.lesta-orig" ] || cp -p "${DOVECOT_STOCK_AUTH_CONF}" "${DOVECOT_STOCK_AUTH_CONF}.lesta-orig" \
        || fail_step "${EXIT_MUTATION_FAILURE}" backup_failed "${DOVECOT_STOCK_AUTH_CONF}" "failed to keep a copy of ${DOVECOT_STOCK_AUTH_CONF}"

    sed -i 's|^\([[:space:]]*\)!include[[:space:]]\{1,\}auth-system\.conf\.ext|\1# disabled by LESta, only its own mailboxes may authenticate: !include auth-system.conf.ext|' "${DOVECOT_STOCK_AUTH_CONF}" \
        || fail_step "${EXIT_MUTATION_FAILURE}" write_failed "${DOVECOT_STOCK_AUTH_CONF}" "failed to disable Dovecot's system (PAM) authentication"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" written "${DOVECOT_STOCK_AUTH_CONF}" "stock system (PAM) authentication include commented out, so only LESta's mailboxes can log in over IMAP; the original is kept as ${DOVECOT_STOCK_AUTH_CONF}.lesta-orig"
}

# render_dovecot_conf prints the fragment for the installed Dovecot series.
render_dovecot_conf() {
    case "$(dovecot_series)" in
        2.[4-9]) render_dovecot_conf_24 ;;
        *) render_dovecot_conf_23 ;;
    esac
}

# render_dovecot_conf_24 is the same fragment in Dovecot 2.4's syntax (Ubuntu 26.04): settings
# renamed (mail_driver/mail_path, ssl_server_*), passdb and userdb with named drivers, %{...}
# variables, and Pigeonhole's sieve_script block. dovecot_config_version is not set here: the
# package's own dovecot.conf sets it and 2.4 refuses a second value. The stock lmtp protocol
# block strips the domain from the login name, which the per-domain mail path needs, so it is
# restored below.
render_dovecot_conf_24() {
    cat <<DOVECOTCONF
# Managed entirely by LESta's mail installer
# (.install/services/mail/install.sh). Any hand edits are overwritten on
# the next --apply.

protocols = imap lmtp

mail_driver = maildir
mail_path = ${VMAIL_HOME}/%{user | domain}/%{user | username}
mail_uid = vmail
mail_gid = vmail
# Same on-disk layout as on Dovecot 2.3: INBOX is the root of the maildir and folders are
# ".Name" directories inside it. The package's stock mail_inbox_path points at /var/mail.
mail_inbox_path = ${VMAIL_HOME}/%{user | domain}/%{user | username}
mailbox_list_layout = maildir++

ssl = required
ssl_server_cert_file = ${ACME_CERTS_ROOT}/${MAIL_HOSTNAME}/fullchain.pem
ssl_server_key_file = ${ACME_CERTS_ROOT}/${MAIL_HOSTNAME}/privkey.pem
# TLS 1.2 and 1.3 only, whatever the package's default (audit A-48).
ssl_min_protocol = TLSv1.2

service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = 993
    ssl = yes
  }
}

service lmtp {
  # Only Exim delivers here: a socket anyone could write let any local user put mail in any
  # mailbox past Exim's checks and scanners (audit A-34).
  unix_listener lmtp {
    mode = 0600
    user = Debian-exim
  }
}

service auth {
  # extra_groups: see render_dovecot_conf_23.
  extra_groups = ${MAIL_SECRET_GROUP}
  unix_listener auth-client {
    mode = 0660
    user = Debian-exim
  }
}

passdb passwd-file {
  passwd_file_path = ${DOVECOT_PASSWD_PATH}
  default_password_scheme = BLF-CRYPT
}

userdb static {
  fields {
    uid = vmail
    gid = vmail
    home = ${VMAIL_HOME}/%{user | domain}/%{user | username}
  }
}

protocol lmtp {
  auth_username_format = %{user | lower}
  mail_plugins {
    sieve = yes
  }
}

sieve_script personal {
  driver = file
  path = ${SIEVE_DIR}/%{user | domain}/%{user | username}.sieve
}
DOVECOTCONF
}

# mail_health_probe <port> -> a plain TCP-connect probe, mirroring bind9's
# own bind9_health_probe exactly (nc, falling back to bash /dev/tcp, falling
# back to curl telnet:// as a last resort): the deep proof is the self-
# test's own real create/delete round trip, this is only the installer's
# own shallow structural probe.
mail_health_probe() {
    local port="$1"

    if command -v nc >/dev/null 2>&1; then
        nc -z -w 5 127.0.0.1 "${port}"
        return $?
    fi

    if command -v bash >/dev/null 2>&1; then
        bash -c "exec 3<>/dev/tcp/127.0.0.1/${port}" 2>/dev/null
        return $?
    fi

    if command -v curl >/dev/null 2>&1; then
        curl -fsS --max-time 5 -o /dev/null "telnet://127.0.0.1:${port}" 2>/dev/null
        return $?
    fi

    return 1
}

# install_mail_offline_bundle <bundle_dir>
# The --offline-bundle counterpart to the live 'apt-get install -y' calls
# below: verifies every vendored .deb first (fail closed, no mutation
# before this returns), then installs all six packages (exim4-daemon-heavy,
# dovecot-imapd/dovecot-lmtpd/dovecot-sieve, clamav-daemon/clamav-freshclam,
# spamassassin) in one dpkg -i, requiring no network access at all. Mirrors
# mariadb/install.sh's own install_mariadb_offline_bundle exactly, generation-
# retained under exim4-daemon-heavy's own version (the seed artifact), since
# every vendored package is installed and rolled back together as one unit.
install_mail_offline_bundle() {
    local bundle_dir="$1" out

    log_info "install_mail_offline_bundle: installing exim4-daemon-heavy/dovecot-imapd/dovecot-lmtpd/dovecot-sieve/clamav-daemon/clamav-freshclam/spamassassin/spamd from offline bundle ${bundle_dir} (no network access required)"

    offline_bundle_retain_generation mail "${bundle_dir}" exim4-daemon-heavy

    verify_offline_bundle_artifacts "${bundle_dir}"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" verified "${bundle_dir}" "every vendored .deb in the offline bundle matched its ${BUNDLE_MANIFEST_FILENAME} sha256; proceeding to offline install"

    if ! out=$(install_offline_bundle_debs "${bundle_dir}"); then
        # A real package's own postinst script can itself try to start the
        # service, so a genuinely broken new generation can make dpkg -i
        # itself fail here, before this function's own later, separate
        # checks below ever run. offline_bundle_retain_generation above has
        # already retired the last-good generation to previous/, so a real
        # rollback is exactly as available and warranted here as it is for
        # a failure caught later (see nginx/install.sh's own identical
        # comment for the real CI failure that confirmed this).
        mail_fail_health "${EXIT_MUTATION_FAILURE}" dpkg_install_failed "${bundle_dir}" "$(printf '%s' "${out}" | tr '\n' ' ')"
    fi

    offline_bundle_snapshot_current mail "${bundle_dir}"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" generation_retained "/var/lib/lesta/mail/bundle-generations" "offline-bundle generation bookkeeping updated: current/ now reflects this bundle; previous/ holds the prior generation if exim4-daemon-heavy's own version actually changed. Every vendored package is retained and rolled back together as one unit."
}

# discover_spamd_unit_name -> the real systemd unit name this node's own
# installed spamassassin package ships, since it varies by Ubuntu release
# (confirmed for real via CI: "spamassassin.service" does not exist on
# 24.04, unlike every other real daemon this installer manages by a fixed,
# known unit name). Empty output (never a hard failure here) means neither
# candidate exists yet -- callers decide what that means for them.
discover_spamd_unit_name() {
    systemctl list-unit-files --no-legend --full 'spamd.service' 'spamassassin.service' 2>/dev/null | awk '{print $1}' | head -n1
}

# mail_fail_health <exit_code> <error_code> <path> <message>
# Wraps every package-version-dependent failure site in install_mail below
# (systemctl enable/restart and health-probe failures for exim4, dovecot,
# clamav-daemon, and spamd): on the live path (OFFLINE_BUNDLE empty) this
# is byte-for-byte the same plain fail_step call these sites always made;
# only the --offline-bundle path additionally attempts an automatic
# rollback to the previous retained generation first. One shared bundle/
# generation underlies all four services here, so a rollback triggered by
# any one service's own health failure restarts every one of them, never
# just the one whose check failed -- mirroring mariadb_fail_health's own
# identical reasoning for its two systemd instances. spamd's own real unit
# name is discovered fresh here (never assumed): if package install itself
# is what failed and no such unit exists yet at all, it is simply left out
# of the restart list rather than aborting the whole rollback over an
# optional, not-yet-relevant unit.
mail_fail_health() {
    local units="exim4 dovecot" spamd_unit

    if [ "${ANTIVIRUS}" = "on" ]; then
        units="${units} clamav-daemon"
    fi

    spamd_unit=$(discover_spamd_unit_name)
    if [ "${ANTISPAM}" = "on" ] && [ -n "${spamd_unit}" ]; then
        units="${units} ${spamd_unit}"
    fi

    if [ -n "${OFFLINE_BUNDLE}" ]; then
        offline_bundle_fail_health_with_rollback "$1" "$2" "$3" "$4" mail "${units}"
    else
        fail_step "$1" "$2" "$3" "$4"
    fi
}

# clamd_health_probe -> a real ping over clamd's own local Unix socket
# (/run/clamav/clamd.ctl, Debian packaging's own default LocalSocket),
# speaking ClamAV's own real wire protocol (a raw "PING\n" command, real
# clamd answering "PONG\n") rather than a bare TCP-connect probe: the
# socket merely accepting a connection proves far less than clamd itself
# answering a real protocol round trip -- mirroring this file's own "the
# deep proof is a real round trip, the connect probe is only shallow"
# discipline (see mail_health_probe's own identical disclosure). Uses nc
# directly (already relied on elsewhere in this file) rather than a
# separate clamdscan client package, keeping this self-contained.
#
# Only ever called indirectly, by name, via wait_for_health_probe below
# (wait_for_health_probe clamd_health_probe 30) -- CI's own pinned lint
# tool version (0.9.0) cannot trace that dynamic dispatch and misreports
# this whole function (and spamd_health_probe below) as unreachable
# (SC2317/SC2329); a newer local copy of that same tool resolves it fine.
# shellcheck disable=SC2317,SC2329
clamd_health_probe() {
    command -v nc >/dev/null 2>&1 || return 1
    printf 'PING\n' | nc -U -w 5 "${CLAMD_SOCKET}" 2>/dev/null | grep -q 'PONG'
}

# spamd_health_probe -> a real ping to spamd over its own real TCP wire
# protocol (127.0.0.1:783, Debian packaging's own default), speaking
# SpamAssassin's own documented "PING" spamd-protocol command (real spamd
# answering "PONG") rather than a bare TCP-connect probe, for the identical
# reason clamd_health_probe speaks ClamAV's real protocol instead of using
# mail_health_probe's own generic connect-only check.
#
# See clamd_health_probe's own identical comment on why this needs an
# explicit shellcheck disable: only ever called indirectly, by name, via
# wait_for_health_probe.
# shellcheck disable=SC2317,SC2329
spamd_health_probe() {
    command -v nc >/dev/null 2>&1 || return 1
    printf 'PING SPAMC/1.5\r\n\r\n' | nc -w 5 127.0.0.1 "${SPAMD_PORT}" 2>/dev/null | grep -q 'PONG'
}

# wait_for_clamav_database -> polls up to 5 minutes for a real ClamAV virus
# database (main.cvd/main.cld, the file clamd itself hard-requires to start
# at all) to appear under /var/lib/clamav, the exact directory clamav-
# freshclam's own postinst downloads its first real signature set into. A
# genuinely fresh first-time download (main.cvd alone is well over 100MB)
# can take real, meaningful time even on a healthy connection, hence the
# generous bound; a disposable node with no real path to ClamAV's own CDN
# still times out here with a clear, attributable error rather than a
# confusing later clamd startup crash.
wait_for_clamav_database() {
    local waited=0

    while [ "${waited}" -lt 300 ]; do
        if [ -f /var/lib/clamav/main.cvd ] || [ -f /var/lib/clamav/main.cld ]; then
            return 0
        fi

        sleep 5
        waited=$((waited + 5))
    done

    return 1
}

# wait_for_health_probe <probe_function> <timeout_seconds> -> retries
# probe_function every 2 seconds until it succeeds or timeout_seconds
# elapses. clamd in particular can take real, meaningful time to load its
# own virus database into memory after systemctl restart returns, unlike
# exim4/dovecot (mail_health_probe's own single-shot 5-second connect
# timeout has always been sufficient for those two); a single immediate
# probe here would be a false negative on a genuinely healthy install, not
# a real failure.
wait_for_health_probe() {
    local probe_function="$1" timeout_seconds="$2" waited=0

    while [ "${waited}" -lt "${timeout_seconds}" ]; do
        if "${probe_function}"; then
            return 0
        fi

        sleep 2
        waited=$((waited + 2))
    done

    return 1
}

# mail_apt_install <capability> <package...> -> apt-get install, failing the
# run with the apt output on error.
mail_apt_install() {
    local capability="$1" out
    shift

    if ! out=$(apt-get install -y --no-install-recommends "$@" 2>&1); then
        add_error apt_install_failed "$(printf '%s' "${out}" | tr '\n' ' ')" ""
        emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
    fi
    add_change "${capability}" installed "" "apt-get install -y $* succeeded"
}

# mail_purge_packages <capability> <package...> -> purges the named packages
# that are installed, then exactly the packages that purge left orphaned:
# the autoremove candidates after, minus those before. A plain
# `apt-get autoremove` would also take whatever else the node had
# orphaned (old kernels, an operator's leftovers), which is not ours.
mail_purge_packages() {
    local capability="$1" pkg present="" before after orphans out
    shift

    for pkg in "$@"; do
        mail_package_installed "${pkg}" && present="${present} ${pkg}"
    done
    [ -n "${present}" ] || return 0

    before=$(mktemp) after=$(mktemp)
    apt-get -s autoremove 2>/dev/null | awk '/^Remv /{print $2}' | sort > "${before}"

    # shellcheck disable=SC2086 # one word per package, intended
    if ! out=$(apt-get purge -y ${present} 2>&1); then
        rm -f "${before}" "${after}"
        fail_step "${EXIT_MUTATION_FAILURE}" apt_purge_failed "" "$(printf '%s' "${out}" | tr '\n' ' ')"
    fi

    apt-get -s autoremove 2>/dev/null | awk '/^Remv /{print $2}' | sort > "${after}"
    orphans=$(grep -vxF -f "${before}" "${after}" || true)
    rm -f "${before}" "${after}"

    if [ -n "${orphans}" ]; then
        # shellcheck disable=SC2086 # one word per package, intended
        if ! out=$(apt-get purge -y ${orphans} 2>&1); then
            fail_step "${EXIT_MUTATION_FAILURE}" apt_purge_failed "" "$(printf '%s' "${out}" | tr '\n' ' ')"
        fi
    fi

    add_change "${capability}" purged "" "purged${present}; orphaned dependencies purged with it: $(printf '%s' "${orphans:-none}" | tr '\n' ' ')"
}

# mail_apply_antivirus -> with ANTIVIRUS=on installs ClamAV, lets clamd scan
# Exim's spool, starts it and marks mail.antivirus.v1 present; with off,
# stops it and purges it if the node has it. exim4.conf already matches
# (render_exim_conf), and Exim was restarted before this runs, so mail never
# waits on a scanner that is going away.
mail_apply_antivirus() {
    local out clamd_conf=/etc/clamav/clamd.conf

    if [ "${ANTIVIRUS}" != "on" ]; then
        if [ -d "${ANTIVIRUS_MARKER_DIR}" ] || mail_package_installed clamav-daemon; then
            systemctl disable --now clamav-daemon clamav-freshclam >/dev/null 2>&1 || true
            ratchet_leave_group Debian-exim clamav
            ratchet_leave_group clamav Debian-exim
            # shellcheck disable=SC2086 # one word per package, intended
            mail_purge_packages "${MAIL_ANTIVIRUS_CAPABILITY}" ${ANTIVIRUS_PACKAGES}
            rm -rf "${ANTIVIRUS_MARKER_DIR}"
            add_change "${MAIL_ANTIVIRUS_CAPABILITY}" removed "${ANTIVIRUS_MARKER_DIR}" "antivirus switched off: clamd stopped and removed"
        fi
        return 0
    fi

    if [ -z "${OFFLINE_BUNDLE}" ]; then
        # shellcheck disable=SC2086 # one word per package, intended
        mail_apt_install "${MAIL_ANTIVIRUS_CAPABILITY}" ${ANTIVIRUS_PACKAGES}
    fi

    # Debian-exim needs clamd's Unix socket (CLAMD_SOCKET, group clamav), and
    # clamd is passed a spool file PATH to scan, not the message, so clamav
    # needs to read Exim's spool (Debian-exim group). Without the second,
    # clamd failed to open the file and, through /defer_ok, the message was
    # passed as clean (found in CI).
    usermod -aG clamav Debian-exim || fail_step "${EXIT_MUTATION_FAILURE}" usermod_failed "" "usermod -aG clamav Debian-exim failed"
    usermod -aG Debian-exim clamav || fail_step "${EXIT_MUTATION_FAILURE}" usermod_failed "" "usermod -aG Debian-exim clamav failed"
    add_change "${MAIL_ANTIVIRUS_CAPABILITY}" group_membership_granted "" "Debian-exim is in clamav (clamd's socket) and clamav in Debian-exim (Exim's spool files)"

    # clamd will not start without a virus database; freshclam's postinst
    # fetches the first one, which can take minutes on a fresh node.
    wait_for_clamav_database || mail_fail_health "${EXIT_HEALTH_FAILURE}" clamav_database_missing "/var/lib/clamav" "no real ClamAV virus database (main.cvd/main.cld) appeared after waiting for clamav-freshclam's own first signature fetch"
    add_change "${MAIL_ANTIVIRUS_CAPABILITY}" verified "/var/lib/clamav" "a real ClamAV virus database is present"

    # AllowSupplementaryGroups: older clamd drops its supplementary groups at
    # startup, which would undo the Debian-exim grant (ClamAV 1.x ignores it
    # as deprecated, keeping them). ConcurrentDatabaseReload no: by default
    # clamd loads each signature update next to the old database and swaps,
    # holding two copies (about 2 GB) for the length of the load, several
    # times a day; without it scanning pauses for those seconds instead.
    mail_clamd_set "${clamd_conf}" AllowSupplementaryGroups true
    mail_clamd_set "${clamd_conf}" ConcurrentDatabaseReload no
    add_change "${MAIL_ANTIVIRUS_CAPABILITY}" configured "${clamd_conf}" "AllowSupplementaryGroups true, ConcurrentDatabaseReload no (one signature database in memory, never two)"

    systemctl enable clamav-daemon clamav-freshclam || mail_fail_health "${EXIT_HEALTH_FAILURE}" systemctl_enable_failed "" "systemctl enable clamav-daemon clamav-freshclam failed"

    if ! out=$(systemctl restart clamav-daemon 2>&1); then
        mail_fail_health "${EXIT_HEALTH_FAILURE}" clamav_daemon_restart_failed "" "$(printf '%s' "${out}" | tr '\n' ' ')"
    fi
    add_change "${MAIL_ANTIVIRUS_CAPABILITY}" enabled "" "systemctl enable clamav-daemon + systemctl restart clamav-daemon succeeded"

    wait_for_health_probe clamd_health_probe 60 \
        || mail_fail_health "${EXIT_HEALTH_FAILURE}" clamav_daemon_health_check_failed "${CLAMD_SOCKET}" "clamd did not answer a real PING/PONG protocol probe over ${CLAMD_SOCKET} after restart"
    add_change "${MAIL_ANTIVIRUS_CAPABILITY}" healthy "" "real PING/PONG protocol probe against clamd's own socket succeeded"

    ratchet_root_owned_dir "${ANTIVIRUS_MARKER_DIR}" 0755 root || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${ANTIVIRUS_MARKER_DIR}" "failed to create ${ANTIVIRUS_MARKER_DIR}"
    add_change "${MAIL_ANTIVIRUS_CAPABILITY}" ensured "${ANTIVIRUS_MARKER_DIR}" "presence marker for ${MAIL_ANTIVIRUS_CAPABILITY}"
}

# mail_clamd_set <file> <option> <value> -> sets one clamd.conf option,
# replacing a commented or uncommented line, or appending it.
mail_clamd_set() {
    local file="$1" option="$2" value="$3"

    if grep -qE "^#?${option}( |\$)" "${file}" 2>/dev/null; then
        sed -i "s/^#\?${option}\( .*\)\?\$/${option} ${value}/" "${file}" \
            || fail_step "${EXIT_MUTATION_FAILURE}" clamd_conf_write_failed "${file}" "failed to set ${option} ${value} in ${file}"
    else
        printf '%s %s\n' "${option}" "${value}" >> "${file}" \
            || fail_step "${EXIT_MUTATION_FAILURE}" clamd_conf_write_failed "${file}" "failed to append ${option} ${value} to ${file}"
    fi
}

# mail_apply_antispam -> with ANTISPAM=on installs SpamAssassin, starts spamd
# with two children at most and marks mail.antispam.v1 present; with off,
# stops it and purges it if the node has it.
mail_apply_antispam() {
    local out spamd_unit_name

    if [ "${ANTISPAM}" != "on" ]; then
        if [ -d "${ANTISPAM_MARKER_DIR}" ] || mail_package_installed spamd; then
            spamd_unit_name=$(discover_spamd_unit_name)
            [ -z "${spamd_unit_name}" ] || systemctl disable --now "${spamd_unit_name}" >/dev/null 2>&1 || true
            # shellcheck disable=SC2086 # one word per package, intended
            mail_purge_packages "${MAIL_ANTISPAM_CAPABILITY}" ${ANTISPAM_PURGE_PACKAGES}
            rm -rf "${ANTISPAM_MARKER_DIR}"
            add_change "${MAIL_ANTISPAM_CAPABILITY}" removed "${ANTISPAM_MARKER_DIR}" "antispam switched off: spamd stopped and removed"
        fi
        return 0
    fi

    # spamd is its own binary package, not pulled in by spamassassin (found
    # in CI on 24.04), so both are named.
    if [ -z "${OFFLINE_BUNDLE}" ]; then
        # shellcheck disable=SC2086 # one word per package, intended
        mail_apt_install "${MAIL_ANTISPAM_CAPABILITY}" ${ANTISPAM_PACKAGES}
    fi

    # Older packaging keeps spamd disabled until ENABLED=1.
    if [ -f /etc/default/spamassassin ]; then
        sed -i 's/^ENABLED=.*/ENABLED=1/' /etc/default/spamassassin \
            || fail_step "${EXIT_MUTATION_FAILURE}" spamassassin_enable_flag_failed /etc/default/spamassassin "failed to set ENABLED=1 in /etc/default/spamassassin"
    fi

    # Each spamd child is a full Perl interpreter with the rule set loaded
    # (about 130 MB); the package starts up to five. Two serve a small node.
    if [ -f /etc/default/spamd ]; then
        sed -i 's/^OPTIONS=.*/OPTIONS="--create-prefs --max-children 2 --min-children 1 --min-spare 1 --max-spare 1 --helper-home-dir"/' /etc/default/spamd \
            || fail_step "${EXIT_MUTATION_FAILURE}" spamd_options_failed /etc/default/spamd "failed to set OPTIONS in /etc/default/spamd"
        add_change "${MAIL_ANTISPAM_CAPABILITY}" configured /etc/default/spamd "spamd limited to two children (--max-children 2 --min-children 1 --max-spare 1)"
    fi

    # The unit name varies by Ubuntu release ("spamassassin.service" does not
    # exist on 24.04, found in CI), so it is looked up.
    spamd_unit_name=$(discover_spamd_unit_name)
    if [ -z "${spamd_unit_name}" ]; then
        mail_fail_health "${EXIT_HEALTH_FAILURE}" spamassassin_unit_not_found "" "neither spamd.service nor spamassassin.service exists after installing the spamassassin package"
    fi

    systemctl enable "${spamd_unit_name}" || mail_fail_health "${EXIT_HEALTH_FAILURE}" systemctl_enable_failed "" "systemctl enable ${spamd_unit_name} failed"

    if ! out=$(systemctl restart "${spamd_unit_name}" 2>&1); then
        mail_fail_health "${EXIT_HEALTH_FAILURE}" spamassassin_restart_failed "" "$(printf '%s' "${out}" | tr '\n' ' ')"
    fi
    add_change "${MAIL_ANTISPAM_CAPABILITY}" enabled "" "systemctl enable ${spamd_unit_name} + systemctl restart ${spamd_unit_name} succeeded"

    wait_for_health_probe spamd_health_probe 30 \
        || mail_fail_health "${EXIT_HEALTH_FAILURE}" spamd_health_check_failed "" "spamd did not answer a real PING/PONG protocol probe on 127.0.0.1:${SPAMD_PORT} after restart"
    add_change "${MAIL_ANTISPAM_CAPABILITY}" healthy "" "real PING/PONG protocol probe against spamd succeeded"

    ratchet_root_owned_dir "${ANTISPAM_MARKER_DIR}" 0755 root || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${ANTISPAM_MARKER_DIR}" "failed to create ${ANTISPAM_MARKER_DIR}"
    add_change "${MAIL_ANTISPAM_CAPABILITY}" ensured "${ANTISPAM_MARKER_DIR}" "presence marker for ${MAIL_ANTISPAM_CAPABILITY}"
}

# mail_share_tls_key_with_exim: Exim opens its TLS key as its own user (Debian-exim), never as root,
# and tls.acme.v1 wrote every key 0600 root, so every TLS connection to 25, 465 and 587 was reset
# (found in CI and on lesta-cp-01, 2026-12-26). The key's group is Debian-exim, not
# MAIL_SECRET_GROUP: Dovecot, also in that group, reads its key as root and needs no more. The mail
# host name is recorded in MAIL_HOSTNAME_PATH,
# where the agent's tls.acme.v1 reads it and writes that one key 0640 root:Debian-exim at every
# renewal; the key there now gets the same. The certificate folders are root's alone
# (/var/lib/lesta/acme/certs, written only by the root applier), and a link at the key is refused.
mail_share_tls_key_with_exim() {
    key="${ACME_CERTS_ROOT}/${MAIL_HOSTNAME}/privkey.pem"

    if ! { printf '%s\n' "${MAIL_HOSTNAME}" > "${MAIL_HOSTNAME_PATH}.tmp" && chmod 0644 "${MAIL_HOSTNAME_PATH}.tmp" && mv -f "${MAIL_HOSTNAME_PATH}.tmp" "${MAIL_HOSTNAME_PATH}"; }; then
        fail_step "${EXIT_MUTATION_FAILURE}" config_write_failed "${MAIL_HOSTNAME_PATH}" "failed to write ${MAIL_HOSTNAME_PATH}"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" written "${MAIL_HOSTNAME_PATH}" "mail host name recorded for tls.acme.v1"

    if [ -L "${key}" ] || [ ! -f "${key}" ]; then
        fail_step "${EXIT_MUTATION_FAILURE}" mail_tls_certificate_missing "${key}" "${key} is not a regular file"
    fi
    if ! { chgrp Debian-exim "${key}" && chmod 0640 "${key}"; }; then
        fail_step "${EXIT_MUTATION_FAILURE}" chgrp_failed "${key}" "failed to give ${key} to group Debian-exim"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" ensured "${key}" "TLS key readable by Exim: mode 0640 root:Debian-exim"
}

install_mail() {
    log_info "install_mail: installing exim4/dovecot and activating ${MAIL_SMTP_IMAP_CAPABILITY}"

    local out installed_version

    # --- vmail: the fixed, shared virtual-mailbox identity every hosted
    # account's own maildir is delivered under (see render_dovecot_conf's
    # own userdb static args). Not a real system login (nologin, no home
    # created by useradd itself: VMAIL_HOME is created explicitly below with
    # the right ownership) ------------------------------------------------
    if ! getent passwd vmail >/dev/null 2>&1; then
        useradd --system --no-create-home --shell /usr/sbin/nologin --home-dir "${VMAIL_HOME}" vmail \
            || fail_step "${EXIT_MUTATION_FAILURE}" useradd_failed /etc/passwd "failed to create system user vmail"
        add_change "${MAIL_SMTP_IMAP_CAPABILITY}" created /etc/passwd "created system user vmail"
    else
        add_change "${MAIL_SMTP_IMAP_CAPABILITY}" verified /etc/passwd "system user vmail already exists"
    fi

    install -d -m 0700 -o vmail -g vmail "${VMAIL_HOME}" || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${VMAIL_HOME}" "failed to create ${VMAIL_HOME}"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" ensured "${VMAIL_HOME}" "virtual mailbox root present, mode 0700 vmail:vmail"

    # --- lesta.conf (Dovecot) is written BEFORE dovecot-imapd/dovecot-lmtpd/
    # dovecot-sieve are installed below, not after: dovecot.conf's own
    # !include ${LESTA_DOVECOT_CONF} line already exists at this point
    # (preflight_check_dovecot_include already required it), and installing
    # those packages triggers dovecot-core's own postinst to restart the
    # service immediately -- which re-parses dovecot.conf right then.
    # Dovecot's plain !include (unlike !include_try) hard-fails with "No
    # matches" if the target doesn't exist yet, exactly like bind9/
    # install.sh's own placeholder-fragment-before-package-install
    # precedent (see that file's own comment on the identical ordering
    # requirement for named.conf's include).
    # 0770, not 0750: the real unprivileged lesta-agent-daemon is the
    # process that writes into this directory for a real create/update/
    # delete, not just this installer's own root-invoked self-test -- same
    # bug class already found and fixed for every other capability's own
    # LiveDir/StateRoot this phase.
    ratchet_root_owned_dir "${DOVECOT_LIVE_DIR}" 0755 root || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${DOVECOT_LIVE_DIR}" "failed to create ${DOVECOT_LIVE_DIR}"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" ensured "${DOVECOT_LIVE_DIR}" "directory present, mode 0770 root:lesta"

    # The fragment names MAIL_SECRET_GROUP (service auth extra_groups), and Dovecot's own postinst
    # starts the service when dovecot-imapd/-lmtpd are installed below and fails on a group that
    # does not exist, so the group has to exist before the fragment is written.
    if ! getent group "${MAIL_SECRET_GROUP}" >/dev/null 2>&1; then
        groupadd --system "${MAIL_SECRET_GROUP}" || fail_step "${EXIT_MUTATION_FAILURE}" groupadd_failed /etc/group "failed to create group ${MAIL_SECRET_GROUP}"
        add_change "${MAIL_SMTP_IMAP_CAPABILITY}" created /etc/group "created system group ${MAIL_SECRET_GROUP}"
    fi

    mail_write_file "${LESTA_DOVECOT_CONF}" "$(render_dovecot_conf)" 0644
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" written "${LESTA_DOVECOT_CONF}" "complete Dovecot fragment written for hostname ${MAIL_HOSTNAME}, before dovecot-core's own package postinst can restart the service against it"

    # --- exim4-daemon-heavy (the "heavy" variant is required for DKIM
    # support; exim4-daemon-light is compiled without it) and
    # dovecot-imapd/dovecot-lmtpd/dovecot-sieve. The optional scanners are
    # installed later, by mail_apply_antivirus/mail_apply_antispam --------
    if [ -n "${OFFLINE_BUNDLE}" ]; then
        install_mail_offline_bundle "${OFFLINE_BUNDLE}"
    else
        if ! out=$(apt-get install -y --no-install-recommends exim4-daemon-heavy 2>&1); then
            add_error apt_install_failed "$(printf '%s' "${out}" | tr '\n' ' ')" ""
            emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
        fi
        add_change "${MAIL_SMTP_IMAP_CAPABILITY}" installed "" "apt-get install -y exim4-daemon-heavy succeeded"

        if ! out=$(apt-get install -y --no-install-recommends dovecot-imapd dovecot-lmtpd dovecot-sieve 2>&1); then
            add_error apt_install_failed "$(printf '%s' "${out}" | tr '\n' ' ')" ""
            emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
        fi
        add_change "${MAIL_SMTP_IMAP_CAPABILITY}" installed "" "apt-get install -y dovecot-imapd dovecot-lmtpd dovecot-sieve succeeded"

    fi

    installed_version=$(dpkg-query -W -f='${Version}' exim4-daemon-heavy 2>/dev/null || true)
    if [ -z "${installed_version}" ]; then
        fail_step "${EXIT_MUTATION_FAILURE}" apt_install_unverifiable "" "dpkg-query could not report an installed exim4-daemon-heavy version after install"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" verified "" "dpkg-query reports exim4-daemon-heavy version ${installed_version}"

    installed_version=$(dpkg-query -W -f='${Version}' dovecot-core 2>/dev/null || true)
    if [ -z "${installed_version}" ]; then
        fail_step "${EXIT_MUTATION_FAILURE}" apt_install_unverifiable "" "dpkg-query could not report an installed dovecot-core version after install"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" verified "" "dpkg-query reports dovecot-core version ${installed_version}"

    # --- force Exim into non-split mode: Debian's own sanctioned "I want
    # full manual control over exim4.conf" switch, required by this file's
    # own top comment (a second, separate ACL/router/transport/
    # authenticator file cannot be .include-d into Debian's own assembled
    # split config without a duplicate-section error) ------------------------
    if [ -f "${EXIM_UPDATE_CONF}" ]; then
        sed -i "s/^dc_use_split_config=.*/dc_use_split_config='false'/" "${EXIM_UPDATE_CONF}" \
            || fail_step "${EXIT_MUTATION_FAILURE}" exim_split_config_failed "${EXIM_UPDATE_CONF}" "failed to set dc_use_split_config='false' in ${EXIM_UPDATE_CONF}"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" configured "${EXIM_UPDATE_CONF}" "dc_use_split_config set to false: this installer owns /etc/exim4/exim4.conf outright"

    # --- exim4.conf: written outright, not preserved -------------------------
    mail_write_file "${EXIM_CONF_PATH}" "$(render_exim_conf)" 0644
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" written "${EXIM_CONF_PATH}" "complete Exim config written for hostname ${MAIL_HOSTNAME}"

    if ! out=$(update-exim4.conf -v 2>&1); then
        fail_step "${EXIT_MUTATION_FAILURE}" exim_update_conf_failed "${EXIM_CONF_PATH}" "$(printf '%s' "${out}" | tr '\n' ' ')"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" regenerated "/var/lib/exim4/config.autogenerated" "update-exim4.conf -v regenerated the live config from ${EXIM_CONF_PATH} (non-split mode: this is a direct reflection of it, not a separate assembly)"

    if ! out=$(exim4 -bV 2>&1); then
        mail_fail_health "${EXIT_HEALTH_FAILURE}" exim_config_invalid "${EXIM_CONF_PATH}" "exim4 -bV (validating the real, live-resolved config, no -C override) failed: $(printf '%s' "${out}" | tr '\n' ' ')"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" validated "" "exim4 -bV passed against the real, live-resolved config"

    # The mail services read their secrets (DKIM private keys, the Dovecot
    # password file) through a group of their own, MAIL_SECRET_GROUP, never
    # the shared lesta group: bind, mysql and www-data are lesta members too,
    # and none of them may read a mailbox's password hash or sign mail. An
    # earlier version used lesta; the members leave it and the files move.
    if ! getent group "${MAIL_SECRET_GROUP}" >/dev/null 2>&1; then
        groupadd --system "${MAIL_SECRET_GROUP}" || fail_step "${EXIT_MUTATION_FAILURE}" groupadd_failed /etc/group "failed to create group ${MAIL_SECRET_GROUP}"
        add_change "${MAIL_SMTP_IMAP_CAPABILITY}" created /etc/group "created system group ${MAIL_SECRET_GROUP}"
    fi

    # Debian-exim (Exim's own real system identity) needs to read
    # DKIM_KEY_ROOT's own private keys (0640, see dkim.go's own doc comment)
    # to actually sign outgoing mail.
    usermod -aG "${MAIL_SECRET_GROUP}" Debian-exim || fail_step "${EXIT_MUTATION_FAILURE}" usermod_failed "" "usermod -aG ${MAIL_SECRET_GROUP} Debian-exim failed"
    ratchet_leave_group Debian-exim lesta
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" group_membership_granted "" "Debian-exim is in ${MAIL_SECRET_GROUP}, not lesta, so Exim can read the DKIM private keys and nothing else of LESta's"

    # The identical grant for Dovecot's own auth process (user dovecot):
    # DovecotPasswdPath lives under /etc/dovecot/lesta.d, its file
    # root:${MAIL_SECRET_GROUP} 0640 (the root applier writes it). Without this, every IMAP
    # login and every LMTP delivery fails at the passdb/userdb lookup with
    # "missing +x perm: /etc/dovecot/lesta.d, we're not in group lesta" --
    # found on lesta-cp-01's first real mail install. Invisible to CI: its
    # self-test only renders the passwd file, never authenticates against it.
    # Group membership alone isn't enough (Dovecot drops supplementary groups
    # per service); lesta.conf's own `service auth { extra_groups = lesta-mail }`
    # is what actually reaches the auth process.
    usermod -aG "${MAIL_SECRET_GROUP}" dovecot || fail_step "${EXIT_MUTATION_FAILURE}" usermod_failed "" "usermod -aG ${MAIL_SECRET_GROUP} dovecot failed"
    ratchet_leave_group dovecot lesta
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" group_membership_granted "" "dovecot is in ${MAIL_SECRET_GROUP}, not lesta, so Dovecot's own auth process can read its own passwd-file under /etc/dovecot/lesta.d"

    # Files an earlier version gave to lesta.
    find "${DKIM_KEY_ROOT}" "${DOVECOT_LIVE_DIR}" -group lesta -exec chgrp -h "${MAIL_SECRET_GROUP}" {} + 2>/dev/null || true


    # StateRoot itself, explicitly, before any of its children: `install -d`
    # creates missing parents too, but only the leaf directory named on the
    # command line gets the requested mode/ownership -- an implicitly
    # created parent would otherwise inherit whatever the umask happens to
    # leave it with, exactly the kind of gap bind9/mariadb's own installers
    # avoid by creating every owned root explicitly.
    # 0770, not 0750, for this and every directory below: the real
    # unprivileged lesta-agent-daemon writes into all of these for a real
    # create/update/delete, not just this installer's own root-invoked
    # self-test -- same bug class already found and fixed for every other
    # capability's own LiveDir/StateRoot this phase. DKIM private keys
    # stay individually 0600 regardless (that file-level mode is
    # unaffected by the directory's own mode).
    # 0771, not 0770: Dovecot's own mail processes run as vmail, which must
    # traverse this directory to reach VMAIL_HOME (vmail:vmail 0700) beneath
    # it, and is deliberately never a lesta group member. The world +x bit
    # grants traversal only, never listing, the same pattern /var/lib/lesta
    # itself already uses (0751); everything else in here (dkim/, sieve/)
    # stays 0770 and unreachable to vmail. Found on lesta-cp-01's first real
    # mail install: every IMAP session and LMTP delivery failed with
    # "missing +x perm: /var/lib/lesta/mail" once authentication itself was
    # fixed.
    ratchet_root_owned_dir "${MAIL_STATE_ROOT}" 0751 lesta || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${MAIL_STATE_ROOT}" "failed to create ${MAIL_STATE_ROOT}"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" ensured "${MAIL_STATE_ROOT}" "state root present, mode 0771 root:lesta (traverse-only for vmail)"

    ratchet_root_owned_dir "${EXIM_LIVE_DIR}" 0755 root || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${EXIM_LIVE_DIR}" "failed to create ${EXIM_LIVE_DIR}"
    ratchet_root_owned_dir "${EXIM_DATA_DIR}" 0755 root || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${EXIM_DATA_DIR}" "failed to create ${EXIM_DATA_DIR}"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" ensured "${EXIM_DATA_DIR}" "lookup-data directory present, mode 0770 root:lesta"

    ratchet_root_owned_dir "${DKIM_KEY_ROOT}" 0750 "${MAIL_SECRET_GROUP}" || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${DKIM_KEY_ROOT}" "failed to create ${DKIM_KEY_ROOT}"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" ensured "${DKIM_KEY_ROOT}" "DKIM key root present, mode 0750 root:${MAIL_SECRET_GROUP}"

    # root:vmail 2770, not root:lesta 0770: Dovecot's LMTP delivery runs as
    # vmail and must read each domain's own sieve scripts (rendered by the
    # unprivileged lesta-agent), or every delivery defers with "Temporarily
    # unable to access necessary Sieve scripts" -- found on lesta-cp-01's
    # first real mail install. A world-traversable 0771 would have worked
    # too, but would let any local user read any tenant's forwarding and
    # autoreply rules by guessing paths. Instead lesta-agent joins group
    # vmail (which grants it nothing else: VMAIL_HOME is vmail:vmail 0700,
    # no group bits), and setgid makes every per-domain subdirectory the
    # agent creates inherit group vmail.
    # lesta-agent used to join group vmail to write the sieve scripts. The root applier writes them
    # now (world-readable, so vmail can read them), and the membership is taken away, also on a node
    # installed before.
    ratchet_leave_group lesta-agent vmail
    install -d -m 2770 -o root -g vmail "${SIEVE_DIR}" || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${SIEVE_DIR}" "failed to create ${SIEVE_DIR}"
    chgrp -R vmail "${SIEVE_DIR}" || fail_step "${EXIT_MUTATION_FAILURE}" chgrp_failed "${SIEVE_DIR}" "failed to set group vmail under ${SIEVE_DIR}"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" ensured "${SIEVE_DIR}" "sieve script root present, mode 2770 root:vmail"

    # The daemon has no sudo rule any more: everything it used to run as root is done by the root
    # applier (see lib/applier.sh). A rule written by an earlier version of this installer is removed.
    ratchet_remove_sudoers "${SUDOERS_LESTA_MAIL_PATH}"

    mail_share_tls_key_with_exim

    systemctl enable exim4 || mail_fail_health "${EXIT_HEALTH_FAILURE}" systemctl_enable_failed "" "systemctl enable exim4 failed"

    if ! out=$(systemctl restart exim4 2>&1); then
        mail_fail_health "${EXIT_HEALTH_FAILURE}" exim_restart_failed "" "$(printf '%s' "${out}" | tr '\n' ' ')"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" enabled "" "systemctl enable exim4 + systemctl restart exim4 succeeded"

    # Every port this capability's own manifest declares is probed, not just
    # 25: Exim only opens a port listed in daemon_smtp_ports, and
    # tls_on_connect_ports merely marks which of those use implicit TLS. A
    # 465 missing from daemon_smtp_ports went unnoticed until this
    # installer's first real run on lesta-cp-01, since only 25 was probed.
    for exim_port in 25 465 587; do
        mail_health_probe "${exim_port}" || mail_fail_health "${EXIT_HEALTH_FAILURE}" exim_health_check_failed "" "exim4 did not answer a TCP health probe on 127.0.0.1:${exim_port} after restart"
    done
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" healthy "" "TCP health probes against 127.0.0.1:25, :465 and :587 succeeded"

    # lesta.conf (Dovecot) was already written above, before the dovecot
    # packages were installed (see this function's own comment on why).

    dovecot_disable_system_auth

    if ! out=$(doveconf -n 2>&1 >/dev/null); then
        mail_fail_health "${EXIT_HEALTH_FAILURE}" dovecot_config_invalid "${LESTA_DOVECOT_CONF}" "doveconf -n reported errors: $(printf '%s' "${out}" | tr '\n' ' ')"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" validated "" "doveconf -n passed against the real, live-resolved config"

    if doveconf -n 2>/dev/null | grep -Eq '^passdb pam|driver = pam'; then
        mail_fail_health "${EXIT_HEALTH_FAILURE}" dovecot_system_auth_active "${DOVECOT_STOCK_AUTH_CONF}" "Dovecot still has a system (PAM) passdb, so local system users could log in over IMAP"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" validated "" "doveconf -n shows no system (PAM) passdb: only LESta's mailboxes authenticate"

    systemctl enable dovecot || mail_fail_health "${EXIT_HEALTH_FAILURE}" systemctl_enable_failed "" "systemctl enable dovecot failed"

    if ! out=$(systemctl restart dovecot 2>&1); then
        mail_fail_health "${EXIT_HEALTH_FAILURE}" dovecot_restart_failed "" "$(printf '%s' "${out}" | tr '\n' ' ')"
    fi
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" enabled "" "systemctl enable dovecot + systemctl restart dovecot succeeded"

    mail_health_probe 993 || mail_fail_health "${EXIT_HEALTH_FAILURE}" dovecot_health_check_failed "" "dovecot did not answer a TCP health probe on 127.0.0.1:993 after restart"
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" healthy "" "TCP health probe against 127.0.0.1:993 succeeded"

    mail_apply_antivirus
    mail_apply_antispam

    checkpoint_write install_mail "${MANIFEST_DIGEST}"
    log_info "install_mail complete"
}

# --- phase 4: bootstrap_node_health --------------------------------------
#
# selftest_new_uuid/selftest_envelope/selftest_invoke_agent/
# selftest_status_from_output/run_node_health_selftest_delete live in
# lib/selftest.sh, shared with every other leaf-service installer's own
# self-test. mail.smtp-imap.v1's own Payload is one fixed shape for every
# operation (see agent/internal/capability/mail/payload.go's own doc
# comment), so unlike backup.encrypted-artifacts.v1's own self-test, this
# one reuses the shared run_node_health_selftest_delete helper directly.

run_node_health_selftest() {
    local resource_id create_idem create_corr delete_idem delete_corr password payload envelope agent_out agent_status status_line

    resource_id=$(selftest_new_uuid)
    create_idem=$(selftest_new_uuid)
    create_corr=$(selftest_new_uuid)
    delete_idem=$(selftest_new_uuid)
    delete_corr=$(selftest_new_uuid)

    # 48 lowercase hex characters, matching passwordPattern exactly (see
    # agent/internal/capability/mail/payload.go).
    password=$(od -An -tx1 -N24 /dev/urandom | tr -d ' \n')

    payload=$(json_join_object \
        "$(json_kv_str "domain" "selftest.lesta.invalid")" \
        "$(json_kv_raw "antivirus_enabled" "false")" \
        "$(json_kv_raw "antispam_enabled" "false")" \
        "$(json_kv_raw "dkim_enabled" "false")" \
        "$(json_kv_raw "accounts" "$(json_join_array "$(json_join_object \
            "$(json_kv_str "local_part" "selftest")" \
            "$(json_kv_str "password" "${password}")" \
            "$(json_kv_raw "forward_only" "false")" \
            "$(json_kv_raw "autoreply_enabled" "false")" \
            "$(json_kv_raw "suspended" "false")")")")" \
        "$(json_kv_raw "suspended" "false")")

    envelope=$(selftest_envelope "${MAIL_SMTP_IMAP_CAPABILITY}" create "${resource_id}" "${create_idem}" "${create_corr}" 1 "${payload}")

    agent_status=0
    agent_out=$(selftest_invoke_agent "${envelope}") || agent_status=$?

    if [ "${agent_status}" -ne 0 ]; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_create_failed "${AGENT_BINARY_DEST}" "agent exited ${agent_status}: $(printf '%s' "${agent_out}" | tr '\n' ' ')"
    fi

    status_line=$(selftest_status_from_output "${agent_out}")
    if [ "${status_line}" != "applied" ]; then
        run_node_health_selftest_delete "${MAIL_SMTP_IMAP_CAPABILITY}" "${resource_id}" "${payload}" "${delete_idem}" "${delete_corr}" || true
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_create_not_applied "${AGENT_BINARY_DEST}" "agent returned status=${status_line:-unknown} for create, expected applied: $(printf '%s' "${agent_out}" | tr '\n' ' ')"
    fi

    log_info "bootstrap_node_health self-test: create returned status=applied"

    if ! run_node_health_selftest_delete "${MAIL_SMTP_IMAP_CAPABILITY}" "${resource_id}" "${payload}" "${delete_idem}" "${delete_corr}"; then
        agent_fail_selftest_with_rollback "${EXIT_HEALTH_FAILURE}" selftest_cleanup_failed "${EXIM_DATA_DIR}" "self-test create succeeded but the throwaway resource could not be deleted afterward"
    fi

    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" installed_structural_only "${AGENT_BINARY_DEST}" "self-test create-then-delete of a throwaway mail domain (selftest.lesta.invalid) against the real, just-installed exim/dovecot returned status=applied both times; remote control-plane registration is not yet built, so ${MAIL_SMTP_IMAP_CAPABILITY} is structurally installed and health-checked but NOT YET control-plane-registered"
    log_info "bootstrap_node_health self-test: create+delete both returned status=applied"
}

bootstrap_node_health() {
    log_info "bootstrap_node_health: installing agent binary and running disposable self-test"

    agent_install_binary "${AGENT_BINARY_SRC}" "${NODE_HEALTH_MANIFEST}"

    # The root applier applies this capability (see lib/applier.sh): the lookup files Exim and
    # Dovecot read, the DKIM keys and the password file are written by it, and Exim's configuration
    # is checked and both services reloaded by it, not by the unprivileged daemon. Exim's checks
    # open its log and spool and may change user, hence the paths, the two capabilities and the privileged system calls.
    applier_install_unit
    applier_apply_sandbox "${MAIL_SMTP_IMAP_CAPABILITY}"
    applier_start
    add_change "${MAIL_SMTP_IMAP_CAPABILITY}" installed "${APPLIER_UNIT_PATH}" "root applier installed and started; ${MAIL_SMTP_IMAP_CAPABILITY} is applied by it"

    run_node_health_selftest
    agent_restart_daemon_if_enabled "${MAIL_SMTP_IMAP_CAPABILITY}"

    checkpoint_write bootstrap_node_health "${MANIFEST_DIGEST}"
    log_info "bootstrap_node_health complete"
}

# --- main -------------------------------------------------------------

main() {
    MANIFEST_DIGEST=$(compute_manifest_digest "${BASE_MANIFEST}" "${FIREWALL_MANIFEST}" "${NODE_HEALTH_MANIFEST}" "${MAIL_MANIFEST}")

    parse_args "$@"
    validate_args
    resolve_scanners

    if [ "${MODE}" = "version" ]; then
        emit_version_and_exit
    fi

    RUN_ID=$(run_generate_id)
    run_install_cleanup_trap

    log_info "starting install.sh mode=${MODE} run_id=${RUN_ID} installer_version=${SCRIPT_VERSION}"

    # --prepare-config is dispatched here, AFTER RUN_ID/the cleanup trap are
    # set up but BEFORE run_preflight: the normal preflight's own
    # preflight_check_dovecot_include requires the include line to already
    # be present, matching bind9/install.sh's own identical ordering
    # rationale.
    if [ "${MODE}" = "prepare-config" ]; then
        run_prepare_config
    fi

    # No mutation happens before this point, matching every other
    # installer's own ordering: log_init itself would create a directory,
    # and ensure_lesta_group would run groupadd, so both wait until after
    # run_preflight has passed.
    run_preflight

    if [ "${MODE}" = "dry-run" ]; then
        emit_dry_run_result_and_exit
    fi

    # --apply, and preflight passed: only now is any mutation permitted.
    ensure_lesta_group
    log_init
    log_info "preflight passed; beginning apply mutations"

    bootstrap_base
    bootstrap_firewall_baseline mail "${MAIL_MANIFEST}"
    checkpoint_write bootstrap_firewall_baseline "${MANIFEST_DIGEST}"
    install_mail
    bootstrap_node_health

    checkpoint_remove
    release_write "${RELEASE_ID}" "${MANIFEST_DIGEST}"

    emit_apply_success_and_exit
}

main "$@"
