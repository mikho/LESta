#!/bin/sh
# shellcheck shell=sh
# dash (the only /bin/sh on Ubuntu 24.04/26.04) supports local; the single
# file-wide directive below (it appears before this file's first command)
# suppresses SC3043 for every `local` use in this file.
# shellcheck disable=SC3043
#
# .install/scripts/install-selected.sh
#
# Combined installer: takes a comma-separated service selection, resolves
# the real dependency order from each selected service's own manifest.json
# (the same depends_on/provides graph .install/scripts/validate-contract.mjs
# already cycle-checks at CI time), and runs each selected leaf install.sh
# in that order, forwarding --dry-run/--apply/--yes and that service's own
# real flags. Replaces the manual, order-dependent repetition documented in
# the Installation Guide's own Chapter 3 (resources/docs/installation-guide.md,
# served at /docs in the running application).
#
# Also carries --prune: given the same selection, removes every LESta
# service present on the node but not selected (see .install/lib/
# uninstall.sh's own top comment), and is allowed to proceed even when a
# service being dropped holds real tenant data, gated by one extra
# --confirm-data-loss flag per such service rather than a hard refusal. It
# never touches OS packages no LESta service owns: an earlier "broader OS
# trim" purged everything outside a fixed allowlist, which on a real server
# meant the shell, coreutils, cloud-init and firmware, and was removed.
# INSTALLER-CONTRACT.md's own "Uninstall and destructive migration are
# separate operator workflows and are never implied by --apply" is honored
# by --prune being a separate, named, off-by-default flag: plain --apply
# alone still only ever adds capabilities, exactly as before.
set -eu

# --- constants -------------------------------------------------------------

SCRIPT_VERSION="1.0.0"

# The nine services with a real, independently-runnable install.sh
# (confirmed directly, not assumed: firewall/node-health bootstrap
# automatically inside every one of these, and acme/statistics have no
# standalone script at all -- see each service's own README.md, and the
# Installation Guide's Chapter 3). Order here is canonical iteration order only, not install
# order: real install order is resolved from each manifest's own
# depends_on/provides below.
SERVICES_ALL="nginx apache bind9 mariadb cron mail backups php-fpm adminer webmail"

SCRIPT_DIR=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
INSTALL_ROOT=$(CDPATH='' cd -- "${SCRIPT_DIR}/.." && pwd)

# shellcheck source=../lib/run.sh
. "${INSTALL_ROOT}/lib/run.sh"
# shellcheck source=../lib/json.sh
. "${INSTALL_ROOT}/lib/json.sh"
# shellcheck source=../lib/log.sh
. "${INSTALL_ROOT}/lib/log.sh"
# shellcheck source=../lib/preflight.sh
. "${INSTALL_ROOT}/lib/preflight.sh"
# shellcheck source=../lib/result.sh
. "${INSTALL_ROOT}/lib/result.sh"
# shellcheck source=../lib/firewall.sh
. "${INSTALL_ROOT}/lib/firewall.sh"
# shellcheck source=../lib/uninstall.sh
. "${INSTALL_ROOT}/lib/uninstall.sh"

BASE_MANIFEST="${INSTALL_ROOT}/base/manifest.json"

# --- globals (all pre-declared for `set -u` safety) -------------------------

MODE=""
YES=0
PRUNE=0
REMOVE=""
SERVICES_RAW=""
SELECTED=""
WEB_SERVER=""
WEB_PROFILE=""
MAIL_HOSTNAME=""
# Each one of --antivirus/--no-antivirus/--antispam/--no-antispam, forwarded to mail only.
MAIL_SCANNER_FLAGS=""
MANAGEMENT_PORT=""
OFFLINE_BUNDLE_NGINX=""
OFFLINE_BUNDLE_APACHE=""
OFFLINE_BUNDLE_BIND9=""
OFFLINE_BUNDLE_MARIADB=""
OFFLINE_BUNDLE_CRON=""
OFFLINE_BUNDLE_MAIL=""
CONFIRM_DATA_LOSS=""
RUN_ID=""
CHANGES=""
ERRORS=""
ORDER=""

# --- usage / argument parsing ----------------------------------------------

usage() {
    cat <<'USAGE' >&2
Usage: install-selected.sh --dry-run|--apply|--version --services <list> [options]

  --dry-run                    Resolve order and report what would run/change.
                                No mutation.
  --apply                      Run the resolved installers for real. Requires
                                --yes.
  --version                    Print this script's own version and exit.
  --services <a,b,c>            Required with --dry-run/--apply. Comma-
                                separated, from: nginx,apache,bind9,mariadb,
                                cron,mail,backups,php-fpm,adminer,webmail.
                                (agent-daemon is a separate,
                                always-manual enrollment step -- see the
                                Installation Guide's Chapter 2 --
                                and is never selectable here.) A dependency
                                already really installed on this node
                                satisfies a selected service's own
                                requirement even when its own provider isn't
                                part of THIS selection: adding mail to an
                                already-nginx-and-bind9 node only needs
                                --services mail, nginx/bind9 do not need to
                                be re-listed or re-run.
  --yes                        Required with --apply: non-interactive
                                confirmation, forwarded to every leaf
                                installer this run invokes.
  --allow-downgrade            Install this checkout's agent over a newer
                                one, and pin exactly this checkout's release
                                keys. Without it an older checkout is refused
                                and the node keeps the release keys it pins.
  --web-server <profile>       Forwarded to nginx/install.sh when nginx is
                                selected (required in that case).
  --web-profile <profile>      Forwarded to apache/install.sh when apache is
                                selected standalone.
  --mail-hostname <fqdn>       Forwarded to mail/install.sh and
                                webmail/install.sh when either is selected
                                (required in that case).
  --antivirus | --no-antivirus Forwarded to mail/install.sh: install ClamAV
                                (about 1 GB of memory) or remove it. Without
                                either, mail keeps what the node has, and a
                                new node gets none.
  --antispam | --no-antispam   Forwarded to mail/install.sh: install
                                SpamAssassin (about 130 MB) or remove it,
                                with the same default.
  --offline-bundle <svc>=<path>
                                Forwards --offline-bundle <path> to that one
                                service's own install.sh. Repeatable (one
                                bundle is built per service by
                                build-release.sh, never a combined bundle, so
                                this is scoped per service rather than a
                                single shared path). <svc> is one of
                                nginx,apache,bind9,mariadb,cron,mail.
  --management-port <port>     Opt-in: also open this tcp port in the node's
                                firewall for the control-plane web interface
                                (the port its nginx vhost listens on, e.g.
                                8443), registered as its own
                                control-plane.ports fragment so no service
                                installer ever removes it. Run it on the
                                management node only. Valid with --dry-run
                                (report only) and --apply. Still needs
                                --services (pick any service already on this
                                node; every leaf installer is idempotent).
  --prune                      Remove every LESta service present on this
                                node but not in --services (its units,
                                packages, firewall ports and owned roots).
                                Never touches OS packages no LESta service
                                owns. Valid with both --dry-run (report
                                only) and --apply (acts). Never implied by
                                plain --apply.
  --remove <svc>               Remove this one LESta service from the node
                                (its units, packages, firewall ports and owned
                                roots; a stateful service's data is moved
                                aside, never deleted). Refused while another
                                service present on the node depends on it.
                                Used instead of --services. The panel's
                                uninstall runs this.
  --confirm-data-loss <svc>    Required once per stateful service (mariadb,
                                mail, backups, webmail) that --prune --apply would
                                remove, i.e. one that is currently present but
                                not in --services. Repeatable. Missing one
                                fails closed before any mutation.
  --help                       Print this message.
USAGE
}

fail_invocation() {
    printf 'install-selected.sh: %s\n' "$1" >&2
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
            --prune)
                PRUNE=1
                shift
                ;;
            --allow-downgrade)
                # Read by lib/agent.sh in every installer this run starts.
                LESTA_ALLOW_DOWNGRADE=1
                export LESTA_ALLOW_DOWNGRADE
                shift
                ;;
            --remove)
                [ "$#" -ge 2 ] || fail_invocation "--remove requires an argument"
                REMOVE="$2"
                shift 2
                ;;
            --services)
                [ "$#" -ge 2 ] || fail_invocation "--services requires an argument"
                SERVICES_RAW="$2"
                shift 2
                ;;
            --web-server)
                [ "$#" -ge 2 ] || fail_invocation "--web-server requires an argument"
                WEB_SERVER="$2"
                shift 2
                ;;
            --web-profile)
                [ "$#" -ge 2 ] || fail_invocation "--web-profile requires an argument"
                WEB_PROFILE="$2"
                shift 2
                ;;
            --mail-hostname)
                [ "$#" -ge 2 ] || fail_invocation "--mail-hostname requires an argument"
                MAIL_HOSTNAME="$2"
                shift 2
                ;;
            --antivirus | --no-antivirus | --antispam | --no-antispam)
                MAIL_SCANNER_FLAGS="${MAIL_SCANNER_FLAGS} $1"
                shift
                ;;
            --management-port)
                [ "$#" -ge 2 ] || fail_invocation "--management-port requires an argument"
                MANAGEMENT_PORT="$2"
                shift 2
                ;;
            --offline-bundle)
                [ "$#" -ge 2 ] || fail_invocation "--offline-bundle requires an argument (svc=path)"
                case "$2" in
                    nginx=*) OFFLINE_BUNDLE_NGINX="${2#nginx=}" ;;
                    apache=*) OFFLINE_BUNDLE_APACHE="${2#apache=}" ;;
                    bind9=*) OFFLINE_BUNDLE_BIND9="${2#bind9=}" ;;
                    mariadb=*) OFFLINE_BUNDLE_MARIADB="${2#mariadb=}" ;;
                    cron=*) OFFLINE_BUNDLE_CRON="${2#cron=}" ;;
                    mail=*) OFFLINE_BUNDLE_MAIL="${2#mail=}" ;;
                    *) fail_invocation "--offline-bundle must be <svc>=<path> with svc one of nginx,apache,bind9,mariadb,cron,mail (got: $2)" ;;
                esac
                shift 2
                ;;
            --confirm-data-loss)
                [ "$#" -ge 2 ] || fail_invocation "--confirm-data-loss requires an argument"
                CONFIRM_DATA_LOSS=$(append_line "${CONFIRM_DATA_LOSS}" "$2")
                shift 2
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

# service_is_selected <svc> -> exit 0 if svc is in SELECTED
service_is_selected() {
    case " ${SELECTED} " in
        *" $1 "*) return 0 ;;
        *) return 1 ;;
    esac
}

confirmed_data_loss_for() {
    printf '%s\n' "${CONFIRM_DATA_LOSS}" | grep -Fxq "$1"
}

validate_args() {
    local svc

    case "${MODE}" in
        version) return 0 ;;
        dry-run | apply) ;;
        *) fail_invocation "exactly one of --dry-run, --apply, or --version is required" ;;
    esac

    if [ "${MODE}" = "apply" ] && [ "${YES}" -ne 1 ]; then
        fail_invocation "--apply requires --yes"
    fi

    if [ -n "${REMOVE}" ]; then
        if [ -n "${SERVICES_RAW}" ] || [ "${PRUNE}" -ne 0 ]; then
            fail_invocation "--remove is used on its own, not with --services or --prune"
        fi
        case " ${SERVICES_ALL} " in
            *" ${REMOVE} "*) ;;
            *) fail_invocation "unknown service in --remove: ${REMOVE} (must be one of: ${SERVICES_ALL})" ;;
        esac
        return 0
    fi

    [ -n "${SERVICES_RAW}" ] || fail_invocation "--services is required with --dry-run/--apply"

    if [ -n "${MANAGEMENT_PORT}" ]; then
        case "${MANAGEMENT_PORT}" in
            *[!0-9]* | 0*) fail_invocation "--management-port must be a plain port number from 1 to 65535 (got: ${MANAGEMENT_PORT})" ;;
        esac
        [ "${MANAGEMENT_PORT}" -le 65535 ] || fail_invocation "--management-port must be a plain port number from 1 to 65535 (got: ${MANAGEMENT_PORT})"
    fi

    SELECTED=$(printf '%s' "${SERVICES_RAW}" | tr ',' ' ')
    for svc in ${SELECTED}; do
        case " ${SERVICES_ALL} " in
            *" ${svc} "*) ;;
            *) fail_invocation "unknown service in --services: ${svc} (must be one of: ${SERVICES_ALL})" ;;
        esac
    done

    if service_is_selected nginx && service_is_selected apache; then
        fail_invocation "select nginx alone with --web-server both instead of selecting nginx and apache together: nginx/install.sh already dispatches to apache/install.sh itself for that profile, and running both here would apply apache twice"
    fi

    if service_is_selected nginx && [ -z "${WEB_SERVER}" ]; then
        fail_invocation "--web-server is required when nginx is selected"
    fi

    if service_is_selected mail && [ -z "${MAIL_HOSTNAME}" ]; then
        fail_invocation "--mail-hostname is required when mail is selected"
    fi

    if service_is_selected webmail && [ -z "${MAIL_HOSTNAME}" ]; then
        fail_invocation "--mail-hostname is required when webmail is selected"
    fi
}

# --- manifest-graph helpers --------------------------------------------

svc_manifest() {
    printf '%s/services/%s/manifest.json' "${INSTALL_ROOT}" "$1"
}

# capability_provider <token> -> the one service in SERVICES_ALL whose own
# manifest provides <token>, or empty if none of the seven selectable
# services provides it at all (meaning it is either always bootstrapped
# automatically -- firewall.baseline.v1, node.health.v1, base.*.v1 -- or an
# out-of-band prerequisite a real selectable service's own preflight already
# checks directly, like mail's tls.acme.v1: no selectable service "provides"
# a certificate, so there is nothing this orchestrator could tell an
# operator to additionally select).
capability_provider() {
    local token="$1" svc

    for svc in ${SERVICES_ALL}; do
        if manifest_extract_array "$(svc_manifest "${svc}")" provides | grep -Fxq "${token}"; then
            printf '%s' "${svc}"
            return 0
        fi
    done

    # Not found is an expected, common, non-fatal outcome (checked by every
    # caller via [ -n "${provider}" ]), so this must return 0: this function
    # is always used as provider=$(capability_provider ...), and a nonzero
    # exit from the right-hand side of a plain assignment aborts the whole
    # script under `set -e` -- confirmed directly, not assumed, since a bare
    # trailing `for` loop whose last iteration's own condition is false
    # would otherwise leave exactly that nonzero status behind.
    return 0
}

# resolve_order -> sets ORDER to SELECTED in real dependency order, one per
# line, or fails closed (exit 12) naming every selectable service each
# selected service is missing, before any mutation. It sets ORDER rather than
# printing it: inside ORDER=$(...) its fail-closed result JSON would be
# captured instead of emitted, and the exit silent. A dependency
# is also considered satisfied when its own provider is already really
# installed on this node (uninstall_service_present, lib/uninstall.sh --
# the same real dpkg/systemd/directory presence check --prune already
# relies on), even when that provider isn't part of the current --services
# selection at all: an operator adding mail to an already-nginx-and-bind9
# node only needs --services mail, not --services nginx,bind9,mail again.
resolve_order() {
    local remaining="${SELECTED}" ordered="" progressed svc dep provider missing_lines=""
    local ok missing new_remaining r line

    while [ -n "$(printf '%s' "${remaining}" | tr -d '[:space:]')" ]; do
        progressed=0
        new_remaining="${remaining}"

        for svc in ${remaining}; do
            ok=1
            missing=""

            for dep in $(manifest_extract_array "$(svc_manifest "${svc}")" depends_on); do
                provider=$(capability_provider "${dep}")
                [ -n "${provider}" ] || continue
                [ "${provider}" = "${svc}" ] && continue

                case " ${ordered} " in
                    *" ${provider} "*) continue ;;
                esac

                uninstall_service_present "${provider}" && continue

                ok=0
                missing="${missing:+${missing}, }${dep} (select ${provider}, or install it separately first)"
            done

            if [ "${ok}" -eq 1 ]; then
                ordered="${ordered} ${svc}"
                progressed=1
                new_remaining=$(
                    for r in ${new_remaining}; do
                        [ "${r}" = "${svc}" ] || printf '%s ' "${r}"
                    done
                )
            else
                missing_lines=$(append_line "${missing_lines}" "${svc} needs ${missing}")
            fi
        done

        remaining="${new_remaining}"

        if [ "${progressed}" -eq 0 ]; then
            # A here-document, not a pipe: add_error must run in this shell,
            # or every error it records is lost with the pipeline's subshell.
            while IFS= read -r line; do
                [ -n "${line}" ] && add_error missing_dependency "${line}" ""
            done <<MISSINGEOF
${missing_lines}
MISSINGEOF
            emit_result_and_exit failed "${EXIT_PREFLIGHT_CONFLICT}"
        fi

        missing_lines=""
    done

    ORDER=$(printf '%s\n' "${ordered}" | tr -s ' ' '\n' | sed '/^$/d')
}

# --- per-service invocation --------------------------------------------

# service_args <svc> -> the extra args (beyond --dry-run|--apply, --yes)
# this service's own install.sh needs, one per line (so an embedded space in
# a value, e.g. a bundle path, is never word-split).
service_args() {
    case "$1" in
        nginx)
            printf '%s\n' --web-server
            printf '%s\n' "${WEB_SERVER}"
            if [ -n "${OFFLINE_BUNDLE_NGINX}" ]; then
                printf '%s\n' --offline-bundle
                printf '%s\n' "${OFFLINE_BUNDLE_NGINX}"
            fi
            ;;
        apache)
            if [ -n "${WEB_PROFILE}" ]; then
                printf '%s\n' --web-profile
                printf '%s\n' "${WEB_PROFILE}"
            fi
            if [ -n "${OFFLINE_BUNDLE_APACHE}" ]; then
                printf '%s\n' --offline-bundle
                printf '%s\n' "${OFFLINE_BUNDLE_APACHE}"
            fi
            ;;
        bind9)
            if [ -n "${OFFLINE_BUNDLE_BIND9}" ]; then
                printf '%s\n' --offline-bundle
                printf '%s\n' "${OFFLINE_BUNDLE_BIND9}"
            fi
            ;;
        mariadb)
            if [ -n "${OFFLINE_BUNDLE_MARIADB}" ]; then
                printf '%s\n' --offline-bundle
                printf '%s\n' "${OFFLINE_BUNDLE_MARIADB}"
            fi
            ;;
        cron)
            if [ -n "${OFFLINE_BUNDLE_CRON}" ]; then
                printf '%s\n' --offline-bundle
                printf '%s\n' "${OFFLINE_BUNDLE_CRON}"
            fi
            ;;
        mail)
            printf '%s\n' --mail-hostname
            printf '%s\n' "${MAIL_HOSTNAME}"
            for flag in ${MAIL_SCANNER_FLAGS}; do
                printf '%s\n' "${flag}"
            done
            if [ -n "${OFFLINE_BUNDLE_MAIL}" ]; then
                printf '%s\n' --offline-bundle
                printf '%s\n' "${OFFLINE_BUNDLE_MAIL}"
            fi
            ;;
        webmail)
            printf '%s\n' --mail-hostname
            printf '%s\n' "${MAIL_HOSTNAME}"
            ;;
        backups) ;;
    esac
}

# run_service <svc> -> execs services/<svc>/install.sh with --dry-run/--apply
# (+ --yes on apply) plus service_args, letting its own stdout/stderr and
# exit code pass straight through (its own JSONL line and log are the
# authoritative record for that service; this orchestrator never re-parses
# or re-emits it). Returns that installer's own exit code.
run_service() {
    local svc="$1" script mode_flag arg

    script="${INSTALL_ROOT}/services/${svc}/install.sh"
    mode_flag="--${MODE}"

    set -- "${mode_flag}"
    [ "${MODE}" = "apply" ] && set -- "$@" --yes

    while IFS= read -r arg; do
        [ -n "${arg}" ] && set -- "$@" "${arg}"
    done <<ARGS
$(service_args "${svc}")
ARGS

    log_info "install-selected: running ${svc}/install.sh $*"
    sh "${script}" "$@"
}

# --- prune -----------------------------------------------------------------

# dropped_services -> every service in SERVICES_ALL that is present on the
# node right now (uninstall_service_present, lib/uninstall.sh) but not in
# SELECTED, one per line. These are candidates --prune would remove.
dropped_services() {
    local svc

    # --remove names the one service to drop.
    if [ -n "${REMOVE}" ]; then
        if uninstall_service_present "${REMOVE}"; then
            printf '%s\n' "${REMOVE}"
        fi

        return 0
    fi

    for svc in ${SERVICES_ALL}; do
        service_is_selected "${svc}" && continue
        if uninstall_service_present "${svc}"; then
            printf '%s\n' "${svc}"
        fi
    done

    # Explicit and unconditional: finding zero dropped services is a normal,
    # non-error outcome, and this function is always used as
    # dropped=$(dropped_services) -- a nonzero exit from the last command in
    # a function's body aborts the whole script under `set -e` even inside a
    # plain assignment, confirmed directly (not assumed) via the exact same
    # bare-trailing-for-loop shape capability_provider had above.
    return 0
}

# remove_refuse_if_required -> fails closed when another service present on this node depends on a
# capability only REMOVE provides (mail needs nginx and bind9, Adminer and webmail need php-fpm,
# ...): removing it would break that service.
remove_refuse_if_required() {
    local svc token provider needed_by=""

    for svc in ${SERVICES_ALL}; do
        [ "${svc}" = "${REMOVE}" ] && continue
        uninstall_service_present "${svc}" || continue

        for token in $(manifest_extract_array "$(svc_manifest "${svc}")" depends_on); do
            provider=$(capability_provider "${token}")
            if [ "${provider}" = "${REMOVE}" ]; then
                needed_by=$(append_line "${needed_by}" "${svc}")
                break
            fi
        done
    done

    if [ -n "${needed_by}" ]; then
        add_error still_required "${REMOVE} is needed by $(printf '%s' "${needed_by}" | tr '\n' ' ' | sed 's/ $//') on this node; remove that first" ""
        emit_result_and_exit failed "${EXIT_PREFLIGHT_CONFLICT}"
    fi
}

run_prune() {
    local dropped svc dest detail data_root unconfirmed=""

    dropped=$(dropped_services)

    for svc in ${dropped}; do
        if uninstall_service_is_stateful "${svc}"; then
            confirmed_data_loss_for "${svc}" || unconfirmed=$(append_line "${unconfirmed}" "${svc}")
        fi
    done

    if [ "${MODE}" = "dry-run" ]; then
        for svc in ${dropped}; do
            detail="currently present, not in --services; would stop/disable its unit(s) and purge its own packages"
            if uninstall_service_is_stateful "${svc}"; then
                detail="${detail}, quarantining its real data root rather than deleting it (requires --confirm-data-loss ${svc})"
            fi
            add_change prune would_remove_service "${svc}" "${detail}"
        done

        if [ -n "${unconfirmed}" ]; then
            # Here-documents, not pipes: add_error must run in this shell, or
            # every error it records is lost with the pipeline's subshell.
            while IFS= read -r svc; do
                [ -n "${svc}" ] && add_error missing_confirm_data_loss "${svc} holds real data and would be removed; pass --confirm-data-loss ${svc} to actually apply this" ""
            done <<UNCONFIRMEDEOF
${unconfirmed}
UNCONFIRMEDEOF
        fi

        return 0
    fi

    # --apply: fail closed before any mutation if any stateful dropped
    # service still lacks its own explicit confirmation.
    if [ -n "${unconfirmed}" ]; then
        while IFS= read -r svc; do
            [ -n "${svc}" ] && add_error missing_confirm_data_loss "${svc} holds real data and would be removed by --prune; pass --confirm-data-loss ${svc} to proceed" ""
        done <<UNCONFIRMEDEOF
${unconfirmed}
UNCONFIRMEDEOF
        emit_result_and_exit failed "${EXIT_PREFLIGHT_CONFLICT}"
    fi

    for svc in ${dropped}; do
        dest=""
        if uninstall_service_is_stateful "${svc}"; then
            data_root=$(uninstall_service_data_root "${svc}")
            if [ -n "${data_root}" ] && [ -e "${data_root}" ]; then
                # Real data that could not be moved aside must never fall
                # through to removal, which deletes an unquarantined data
                # root: stop here, leaving this service fully in place.
                if ! dest=$(uninstall_quarantine_data_root "${svc}"); then
                    add_error quarantine_failed "${svc}'s data root ${data_root} could not be quarantined; ${svc} was left fully in place and nothing after it was pruned" "${data_root}"
                    emit_result_and_exit failed "${EXIT_MUTATION_FAILURE}"
                fi
            fi
        fi

        uninstall_remove_service "$(svc_manifest "${svc}")" "${svc}" "$([ -n "${dest}" ] && printf 1 || printf 0)"

        if [ -n "${dest}" ]; then
            add_change prune removed_service_data_quarantined "${dest}" "${svc}'s own real data root moved here rather than deleted; the node's own capability for ${svc} must still be removed by hand from the admin app"
        else
            add_change prune removed_service "${svc}" "stopped/disabled and packages purged; no real data root to quarantine"
        fi
    done
}

# --- result emission ---------------------------------------------------

emit_result_and_exit() {
    local status="$1" exit_code="$2" changes_json errors_json services_json order_json confirm_json result

    changes_json=$(json_array_from_lines "${CHANGES}")
    errors_json=$(json_array_from_lines "${ERRORS}")

    services_json=$(json_array_from_lines "$(printf '%s\n' "${SELECTED}" | tr -s ' ' '\n' | sed '/^$/d' | while IFS= read -r s; do json_str "${s}"; printf '\n'; done)")
    order_json=$(json_array_from_lines "$(printf '%s\n' "${ORDER}" | tr -s ' ' '\n' | sed '/^$/d' | while IFS= read -r s; do json_str "${s}"; printf '\n'; done)")
    confirm_json=$(json_array_from_lines "$(printf '%s\n' "${CONFIRM_DATA_LOSS}" | sed '/^$/d' | while IFS= read -r s; do json_str "${s}"; printf '\n'; done)")

    result=$(json_join_object \
        "$(json_kv_str "schema_version" "1")" \
        "$(json_kv_str "installer" "install-selected")" \
        "$(json_kv_str "mode" "${MODE:-unset}")" \
        "$(json_kv_str "status" "${status}")" \
        "$(json_kv_raw "exit_code" "${exit_code}")" \
        "$(json_kv_raw "services_requested" "${services_json}")" \
        "$(json_kv_raw "order" "${order_json}")" \
        "$(json_kv_raw "prune" "$([ "${PRUNE}" -eq 1 ] && printf true || printf false)")" \
        "$(json_kv_raw "confirm_data_loss" "${confirm_json}")" \
        "$(json_kv_raw "changes" "${changes_json}")" \
        "$(json_kv_raw "errors" "${errors_json}")")

    printf '%s\n' "${result}"
    exit "${exit_code}"
}

emit_version_and_exit() {
    MODE="version"
    printf '%s\n' "$(json_join_object "$(json_kv_str "schema_version" "1")" "$(json_kv_str "installer" "install-selected")" "$(json_kv_str "version" "${SCRIPT_VERSION}")")"
    exit "${EXIT_OK}"
}

# --- preflight -----------------------------------------------------------
#
# Minimal here on purpose: root and OS/arch only. Every leaf installer this
# script goes on to invoke already runs its own full preflight (capacity,
# port conflicts, identity, its own manual-prerequisite checks) before its
# own mutation -- duplicating that here would only drift out of sync with
# each leaf's own real checks.

run_preflight() {
    local os_id os_version_id supported

    if [ "$(id -u)" -ne 0 ]; then
        add_error not_root "install-selected.sh must run as root (uid 0)" ""
        emit_result_and_exit failed "${EXIT_UNSUPPORTED_PLATFORM}"
    fi

    os_id=$(preflight_os_release_field ID)
    os_version_id=$(preflight_os_release_field VERSION_ID)
    supported=$(manifest_extract_array "${BASE_MANIFEST}" "supported_ubuntu")

    if [ "${os_id}" != "ubuntu" ] || ! printf '%s\n' "${supported}" | grep -Fxq "${os_version_id}"; then
        add_error unsupported_os "detected ${os_id:-unknown} ${os_version_id:-unknown}; supported: $(printf '%s' "${supported}" | tr '\n' ' ')" "/etc/os-release"
        emit_result_and_exit failed "${EXIT_UNSUPPORTED_PLATFORM}"
    fi
}

# --- management port ---------------------------------------------------
#
# The control-plane web interface is not a node service, so no leaf
# installer's manifest declares its port. This registers it as its own
# fragment in the same per-service registry every installer unions into
# the one shared nftables table, so a later service installer re-rendering
# the table keeps it, and --prune (which only removes <service>.ports for
# services it removes) never touches it.

open_management_port() {
    if [ "${MODE}" != "apply" ]; then
        add_change firewall.baseline.v1 would_open "${FIREWALL_PORTS_DIR}/control-plane.ports" "tcp/${MANAGEMENT_PORT} would be opened for the control-plane web interface"
        return 0
    fi

    install -d -m 0750 -o root -g lesta "${FIREWALL_DIR}" || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${FIREWALL_DIR}" "failed to create ${FIREWALL_DIR}"
    install -d -m 0750 -o root -g lesta "${FIREWALL_PORTS_DIR}" || fail_step "${EXIT_MUTATION_FAILURE}" mkdir_failed "${FIREWALL_PORTS_DIR}" "failed to create ${FIREWALL_PORTS_DIR}"

    printf 'tcp %s\n' "${MANAGEMENT_PORT}" > "${FIREWALL_PORTS_DIR}/control-plane.ports.tmp"
    chmod 0640 "${FIREWALL_PORTS_DIR}/control-plane.ports.tmp"
    chown root:lesta "${FIREWALL_PORTS_DIR}/control-plane.ports.tmp" 2>/dev/null || true
    mv -f "${FIREWALL_PORTS_DIR}/control-plane.ports.tmp" "${FIREWALL_PORTS_DIR}/control-plane.ports"

    firewall_render_and_apply
    add_change firewall.baseline.v1 opened "${FIREWALL_PORTS_DIR}/control-plane.ports" "tcp/${MANAGEMENT_PORT} opened for the control-plane web interface"
}

# --- main -------------------------------------------------------------

main() {
    local svc rc

    parse_args "$@"
    validate_args

    if [ "${MODE}" = "version" ]; then
        emit_version_and_exit
    fi

    RUN_ID=$(run_generate_id)
    run_install_cleanup_trap

    run_preflight

    if [ -n "${REMOVE}" ]; then
        if [ "${MODE}" = "apply" ]; then
            getent group lesta >/dev/null 2>&1 || groupadd --system lesta
            log_init
        fi
        log_info "install-selected: run_id=${RUN_ID} mode=${MODE} remove=${REMOVE}"

        remove_refuse_if_required

        if ! uninstall_service_present "${REMOVE}"; then
            add_change "${REMOVE}" already_absent "" "${REMOVE} is not present on this node"
        fi

        run_prune

        if [ "${MODE}" = "apply" ]; then
            emit_result_and_exit applied "${EXIT_OK}"
        fi
        emit_result_and_exit would_change "${EXIT_OK}"
    fi

    resolve_order

    if [ "${MODE}" = "apply" ]; then
        # log_init group-owns its log by lesta, which on a fresh node no
        # leaf installer has created yet; the same idempotent step every
        # leaf's own ensure_lesta_group runs.
        getent group lesta >/dev/null 2>&1 || groupadd --system lesta
        log_init
    fi
    log_info "install-selected: run_id=${RUN_ID} mode=${MODE} services=${SELECTED} order=$(printf '%s' "${ORDER}" | tr '\n' ' ') prune=${PRUNE}"

    if [ "${PRUNE}" -eq 1 ]; then
        run_prune
    fi

    # Every selected service's own real install.sh is invoked here in both
    # modes, forwarded --dry-run or --apply exactly as given to this script:
    # a combined --dry-run must perform each leaf's own complete preflight
    # (INSTALLER-CONTRACT.md's own "Dry-run performs manifest verification
    # and complete preflight"), not a synthetic placeholder report, so an
    # operator who runs --dry-run first genuinely learns about a missing
    # include line or a port conflict before ever reaching --apply.
    if [ -n "${MANAGEMENT_PORT}" ]; then
        open_management_port
    fi

    for svc in ${ORDER}; do
        rc=0
        run_service "${svc}" || rc=$?
        if [ "${rc}" -ne 0 ]; then
            add_error leaf_installer_failed "${svc}/install.sh exited ${rc} in ${MODE} mode; every already-succeeded service in this run stays applied (apply mode) or was only checked, never mutated (dry-run mode). Fix the reported blocker and re-run install-selected.sh with the same --services: every leaf installer is idempotent and will skip or repair what already succeeded." ""
            emit_result_and_exit failed "${rc}"
        fi
    done

    for svc in ${ORDER}; do
        if [ "${MODE}" = "apply" ]; then
            add_change "${svc}" applied "${svc}/install.sh" "ran to completion"
        else
            add_change "${svc}" verified "${svc}/install.sh" "dry-run completed with no reported change beyond what --prune above already reported"
        fi
    done

    if [ "${MODE}" = "apply" ]; then
        emit_result_and_exit applied "${EXIT_OK}"
    fi
    emit_result_and_exit would_change "${EXIT_OK}"
}

main "$@"
