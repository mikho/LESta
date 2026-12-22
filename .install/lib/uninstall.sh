# shellcheck shell=sh
# dash (the only /bin/sh on Ubuntu 24.04/26.04) supports local; the single
# file-wide directive below (it appears before this file's first command)
# suppresses SC3043 for every `local` use in this file.
# shellcheck disable=SC3043
#
# .install/lib/uninstall.sh
#
# The reverse of every leaf-service install.sh, built here for the first
# time: nothing in this project has ever uninstalled a capability before
# install-selected.sh's own --prune mode (.install/INSTALLER-CONTRACT.md's
# own "Uninstall and destructive migration are separate operator workflows
# and are never implied by --apply" had, until now, nothing to name).
#
# Each real service's own package list, systemd unit(s), and whether it
# holds real, non-reconstructible tenant state are NOT read from
# manifest.json: every manifest.json in this repository declares
# packages: [] (confirmed by reading all seven directly -- the field exists
# in the schema but nothing populates it; offline-bundle.sh's own dependency
# closure is computed dynamically via apt-cache depends --recurse instead,
# never from this field). The small, explicit tables below are this file's
# own single source of truth instead, deliberately kept in one place and
# reviewable rather than buried in per-service logic.
#
# "Stateful" here means: this service's own real data cannot be
# reconstructed from Laravel's own control-plane database the way every
# other capability's config can (confirmed architecture from this project's
# own restore/resync work: web/DNS/cron desired state is always fully
# re-derivable from Laravel, so removing and later re-adding nginx/apache/
# bind9/cron loses nothing real). mariadb (its tenant instance only), mail
# (real received mail), and backups (the encrypted artifacts themselves,
# this node's own recovery safety net) are the three exceptions.

# uninstall_service_packages <service_id> -> real apt package names, one
# per line, or nothing if the service installs no package of its own.
#
# mariadb is deliberately absent here: mariadb-server/mariadb-client are
# shared between the tenant instance (removable) and the control-plane
# instance (this application's own database, never removable, never a
# NodeCapability an operator selects in the first place) -- purging these
# packages to remove the tenant instance would take the control-plane
# instance down with it. Removing the tenant instance never touches the
# package, only mariadb@tenant.service and the tenant's own files (see
# uninstall_remove_service below).
uninstall_service_packages() {
    case "$1" in
        nginx)
            printf '%s\n' nginx
            # The WAF connector install_waf_rules adds; useless without nginx. modsecurity-crs, the
            # rule set, stays: it is only data, and an operator's Apache ModSecurity may use it.
            printf '%s\n' libnginx-mod-http-modsecurity
            ;;
        apache) printf '%s\n' apache2 ;;
        bind9)
            printf '%s\n' bind9
            printf '%s\n' bind9-utils
            ;;
        # cron: never the cron package. Ubuntu ships it with the OS (the
        # ubuntu-standard metapackage depends on it), and the OS's own jobs
        # (e2scrub_all, sysstat, php's session cleaner) run through it.
        mail)
            printf '%s\n' exim4-daemon-heavy
            printf '%s\n' dovecot-imapd
            printf '%s\n' dovecot-lmtpd
            printf '%s\n' dovecot-sieve
            ;;
        # php-fpm, adminer and webmail never purge a package: php<v>-fpm
        # may also run the control-plane app's own default www pool on a
        # single-node install, and the PHP extensions adminer/webmail add
        # are shared with every tenant's own PHP pool.
        backups | mariadb | php-fpm | adminer | webmail) return 0 ;;
        *) return 0 ;;
    esac
}

# uninstall_service_units <service_id> -> real systemd unit name(s), one per
# line, or nothing if the service has no daemon of its own (backups is pure
# Go with no listener at all, per its own README).
uninstall_service_units() {
    case "$1" in
        nginx) printf '%s\n' nginx ;;
        apache) printf '%s\n' apache2 ;;
        # named.service is the real unit; bind9.service is only a systemd
        # alias (see bind9/install.sh's own identical comment).
        bind9) printf '%s\n' named ;;
        # cron: never cron.service, the OS's own scheduler (see
        # uninstall_service_packages).
        mail)
            printf '%s\n' exim4
            printf '%s\n' dovecot
            ;;
        # Only the tenant instance -- mariadb.service (control-plane) must
        # never be stopped or disabled by this file under any circumstance.
        mariadb) printf '%s\n' mariadb@tenant.service ;;
        *) return 0 ;;
    esac
}

# uninstall_service_extra_paths <service_id> -> files and folders the service's installer writes
# outside its manifest's owned_roots, removed with it (audit A-49).
uninstall_service_extra_paths() {
    case "$1" in
        nginx)
            # The WAF rule file, its audit logs and their rotation; the password hashes of
            # protected directories; the http-level hardening (nginx/install.sh).
            printf '%s\n' /etc/lesta/waf /var/log/lesta/waf /etc/logrotate.d/lesta-waf /etc/lesta/nginx-auth /etc/nginx/conf.d/lesta-hardening.conf
            ;;
        apache)
            printf '%s\n' /etc/apache2/conf-enabled/zz-lesta-hardening.conf /etc/apache2/conf-available/zz-lesta-hardening.conf
            ;;
        *) return 0 ;;
    esac
}

# uninstall_remove_mail_scanners -> stops, disables and purges ClamAV and spamd where the mail
# installer added them (its --antivirus/--antispam markers, which are mail's owned roots and so
# must be read before those are removed). They ran on after the mail service was gone (audit
# A-49). Without a marker the packages are the operator's and stay.
uninstall_remove_mail_scanners() {
    local units="" packages="" unit pkg present=""

    if [ -d /var/lib/lesta/mail-antivirus ]; then
        units="${units} clamav-daemon.service clamav-freshclam.service"
        packages="${packages} clamav-daemon clamav-freshclam"
    fi

    if [ -d /var/lib/lesta/mail-antispam ]; then
        units="${units} spamd.service spamassassin.service"
        packages="${packages} spamd spamassassin"
    fi

    [ -n "${packages}" ] || return 0

    for unit in ${units}; do
        systemctl disable --now "${unit}" >/dev/null 2>&1 || true
    done

    for pkg in ${packages}; do
        if dpkg-query -W -f '${Status}' "${pkg}" 2>/dev/null | grep -q ' installed$'; then
            present="${present} ${pkg}"
        fi
    done

    if [ -n "${present}" ]; then
        # shellcheck disable=SC2086 # one word per package, intended
        apt-get purge -y ${present} >/dev/null 2>&1 || true
    fi
}

# uninstall_service_is_stateful <service_id> -> exit 0 (true) for a service
# whose own real data cannot be reconstructed from Laravel's own database.
uninstall_service_is_stateful() {
    case "$1" in
        # webmail: roundcube.db holds users' own contacts and settings.
        mariadb | mail | backups | webmail) return 0 ;;
        *) return 1 ;;
    esac
}

# uninstall_service_data_root <service_id> -> the one real data directory to
# quarantine (never delete outright) for a stateful service. Empty for a
# non-stateful service.
uninstall_service_data_root() {
    case "$1" in
        # Tenant only -- never /var/lib/lesta/mariadb/control-plane.
        mariadb) printf '%s\n' /var/lib/lesta/mariadb/tenant ;;
        mail) printf '%s\n' /var/lib/lesta/mail ;;
        backups) printf '%s\n' /var/lib/lesta/backups ;;
        webmail) printf '%s\n' /var/lib/lesta/webmail ;;
        *) return 0 ;;
    esac
}

# uninstall_root_is_shared <manifest> <path> -> exit 0 (true) when another
# service's manifest.json also owns <path>: the shared applier units
# (lesta-applier.service is nginx's, apache's, bind9's, mail's, mariadb's and
# php-fpm's; lesta-applier-tenant.service is cron's and agent-daemon's).
#
# The default applier (lesta-applier.service and its drop-in folder) is shared only while another
# service that owns it is installed on this node (uninstall_service_present), not merely listed in
# the checkout: every one of its six owners can be told present, so the last of them to go takes it
# along (audit A-49; it ran on for good before). The tenant unit keeps the manifest rule:
# agent-daemon, its other owner, has no presence check, and must never lose it to cron's removal.
uninstall_root_is_shared() {
    local manifest="$1" path="$2" other other_service

    for other in "$(dirname "$(dirname "${manifest}")")"/*/manifest.json; do
        [ -f "${other}" ] || continue
        [ "${other}" = "${manifest}" ] && continue

        if manifest_extract_array "${other}" owned_roots | grep -qxF "${path}"; then
            case "${path}" in
                /etc/systemd/system/lesta-applier.service | /etc/systemd/system/lesta-applier.service.d)
                    other_service=$(basename "$(dirname "${other}")")
                    uninstall_service_present "${other_service}" || continue
                    ;;
            esac
            return 0
        fi
    done

    return 1
}

# uninstall_service_owned_roots <service_id> -> every other owned path (not
# the data root above) this service's own manifest.json declares, minus the
# mariadb control-plane paths, which install-selected.sh's own uninstall
# path must never remove even when only the tenant instance is dropped.
uninstall_service_owned_roots() {
    local manifest="$1"
    local service_id="$2"

    # The array's last item comes without a newline, which read reports as end of input while
    # still setting the variable: without the second test the last owned root is never removed.
    manifest_extract_array "${manifest}" owned_roots | while IFS= read -r path || [ -n "${path}" ]; do
        [ -n "${path}" ] || continue

        if [ "${service_id}" = "mariadb" ]; then
            case "${path}" in
                *control-plane*) continue ;;
            esac
        fi

        # A root another service's manifest also owns (the shared applier
        # units) is never removed with one service: the others still need it.
        if uninstall_root_is_shared "${manifest}" "${path}"; then
            continue
        fi

        # cron: never /etc/cron.d itself, which holds the OS's own jobs; only
        # LESta's own lesta-<resource_id> fragments go (uninstall_remove_service).
        if [ "${service_id}" = "cron" ] && [ "${path}" = "/etc/cron.d" ]; then
            continue
        fi

        # php-fpm: never a whole pool.d (it may hold the control-plane app's
        # own pool, and adminer/webmail's), and never the packages.sury.org/php
        # apt source the control-plane app may also install from. Its own
        # per-domain pools are removed by uninstall_remove_php_fpm_pools.
        if [ "${service_id}" = "php-fpm" ]; then
            case "${path}" in
                */fpm/pool.d | *sury-php*) continue ;;
            esac
        fi

        printf '%s\n' "${path}"
    done
}

# uninstall_service_present <service_id> -> exit 0 (true) if this service
# looks currently installed on this node: any of its own real packages is
# installed (dpkg-query), or, for the two services with no package of their
# own, its own real data root exists. Used by install-selected.sh's own
# --prune to decide which non-selected services are actual removal
# candidates rather than services that were simply never installed at all.
uninstall_service_present() {
    local service_id="$1" pkg data_root

    for pkg in $(uninstall_service_packages "${service_id}"); do
        if dpkg-query -W -f '${Status}' "${pkg}" 2>/dev/null | grep -q ' installed$'; then
            return 0
        fi
    done

    case "${service_id}" in
        mariadb)
            [ -d /var/lib/lesta/mariadb/tenant ] && return 0
            ;;
        backups)
            [ -d /var/lib/lesta/backups ] && return 0
            ;;
        # Their own state roots, never a package: php-fpm's packages can be
        # present for the control-plane app alone, and cron's always are (the
        # OS's own cron).
        cron)
            [ -d /var/lib/lesta/cron ] && return 0
            ;;
        php-fpm)
            [ -d /var/lib/lesta/php-fpm ] && return 0
            ;;
        adminer)
            [ -d /var/lib/lesta/adminer ] && return 0
            ;;
    esac

    data_root=$(uninstall_service_data_root "${service_id}")
    [ -n "${data_root}" ] && [ -e "${data_root}" ] && return 0

    return 1
}

# uninstall_remove_service <manifest> <service_id> <data_root_quarantined:
# 0|1> -> stops/disables the service's own unit(s), purges its own real
# packages (mariadb: never purges mariadb-server/mariadb-client, see
# uninstall_service_packages), removes its firewall port registration and
# re-renders the shared table, and removes every owned root except a
# stateful service's own real data root, which the caller must already have
# quarantined (data_root_quarantined = 1) before calling this, or confirmed
# absent (data_root_quarantined = 0, meaning there was nothing to move).
# Never calls fail_step itself: mutation failures here are reported by the
# caller via add_error, since a partial prune (one service removed, the next
# failing) must still emit a real, honest result rather than aborting mid
# function with no record of what already changed.
uninstall_remove_service() {
    local manifest="$1" service_id="$2" data_root_quarantined="$3"
    local unit pkg pkgs data_root path

    for unit in $(uninstall_service_units "${service_id}"); do
        systemctl disable --now "${unit}" >/dev/null 2>&1 || true
    done

    # Only the packages that are installed: apt-get purge refuses the whole list over one name it
    # does not know (libnginx-mod-http-modsecurity on a node whose installer skipped the WAF).
    pkgs=""
    for pkg in $(uninstall_service_packages "${service_id}"); do
        if dpkg-query -W -f '${Status}' "${pkg}" 2>/dev/null | grep -q ' installed$'; then
            pkgs="${pkgs} ${pkg}"
        fi
    done
    if [ -n "${pkgs}" ]; then
        # shellcheck disable=SC2086
        apt-get purge -y ${pkgs} >/dev/null 2>&1 || true
    fi

    if [ -d "${FIREWALL_PORTS_DIR:-/var/lib/lesta/firewall/ports.d}" ]; then
        rm -f "${FIREWALL_PORTS_DIR:-/var/lib/lesta/firewall/ports.d}/${service_id}.ports"
        firewall_render_and_apply || true
    fi

    data_root=$(uninstall_service_data_root "${service_id}")

    # Before the owned roots: the scanners' markers are among them.
    if [ "${service_id}" = "mail" ]; then
        uninstall_remove_mail_scanners
    fi

    uninstall_service_owned_roots "${manifest}" "${service_id}" | while IFS= read -r path; do
        [ -n "${path}" ] || continue
        [ "${path}" = "${data_root}" ] && continue
        # An applier unit only this service owns stops with it; its process ran on without a
        # unit file otherwise.
        case "${path}" in
            /etc/systemd/system/lesta-applier*.service)
                systemctl disable --now "$(basename "${path}")" >/dev/null 2>&1 || true
                ;;
        esac
        rm -rf "${path}"
    done

    for path in $(uninstall_service_extra_paths "${service_id}"); do
        rm -rf "${path:?}"
    done

    # A removed applier unit leaves systemd's view until it is reloaded.
    systemctl daemon-reload >/dev/null 2>&1 || true

    if [ "${service_id}" = "cron" ]; then
        rm -f /etc/cron.d/lesta-*
    fi

    uninstall_remove_applier_dropins "${manifest}"

    # The addresses given remote database access go with the tenant database.
    if [ "${service_id}" = "mariadb" ]; then
        nft flush set inet lesta db_remote_v4 >/dev/null 2>&1 || true
        nft flush set inet lesta db_remote_v6 >/dev/null 2>&1 || true
        rm -f "${FIREWALL_DB_REMOTE_PATH:-/etc/lesta/firewall/db-remote.nft}"
    fi

    if [ -n "${data_root}" ] && [ "${data_root_quarantined}" != "1" ] && [ -e "${data_root}" ]; then
        rm -rf "${data_root}"
    fi

    case "${service_id}" in
        php-fpm | adminer | webmail)
            [ "${service_id}" = "php-fpm" ] && uninstall_remove_php_fpm_pools
            # The manifest names the pool under one PHP version; the installer writes it under
            # the release's own (8.5 on Ubuntu 26.04). A pool left behind has no socket folder
            # and stops php-fpm from starting again.
            if [ "${service_id}" != "php-fpm" ]; then
                rm -f /etc/php/*/fpm/pool.d/"lesta-${service_id}.conf"
            fi
            uninstall_reload_php_fpm
            ;;
    esac
}

# uninstall_remove_applier_dropins <manifest> -> removes the drop-ins that gave the appliers what
# the service's capabilities needed (paths, Linux capabilities, address families, system calls),
# named after the capabilities its manifest provides, and restarts every applier that is running so
# none keeps those privileges.
uninstall_remove_applier_dropins() {
    local manifest="$1" capability dir suffix removed=0 unit

    for capability in $(manifest_extract_array "${manifest}" provides); do
        for dir in /etc/systemd/system/lesta-applier*.service.d; do
            [ -d "${dir}" ] || continue
            for suffix in "" -capabilities -families -syscalls -setid -protected; do
                if [ -e "${dir}/${capability}${suffix}.conf" ]; then
                    rm -f "${dir}/${capability}${suffix}.conf"
                    removed=1
                fi
            done
        done
    done

    [ "${removed}" -eq 1 ] || return 0

    systemctl daemon-reload >/dev/null 2>&1 || true
    for unit in $(systemctl list-units --state=active --plain --no-legend 'lesta-applier*.service' 2>/dev/null | awk '{print $1}'); do
        # The maintenance applier is the one running this removal; it holds no drop-ins of a service.
        [ "${unit}" = "lesta-applier-maintenance.service" ] && continue
        systemctl restart "${unit}" >/dev/null 2>&1 || true
    done
}

# uninstall_remove_php_fpm_pools -> removes web.php-fpm.v1's own per-domain
# pool fragments (<resource_id>.conf, a UUID) from every version's pool.d,
# leaving anything else there (the default www pool, adminer's and
# webmail's own pools) untouched.
uninstall_remove_php_fpm_pools() {
    local pool

    for pool in /etc/php/*/fpm/pool.d/????????-????-????-????-????????????.conf; do
        [ -f "${pool}" ] || continue
        rm -f "${pool}"
    done
}

# uninstall_reload_php_fpm -> reloads every php-fpm version that is running,
# so a removed pool's workers and socket go away. Never stops or disables
# one: the control-plane app may be running on it.
uninstall_reload_php_fpm() {
    local unit

    for unit in $(systemctl list-units --type=service --state=active --plain --no-legend 'php*-fpm.service' 2>/dev/null | awk '{print $1}'); do
        systemctl reload "${unit}" >/dev/null 2>&1 || true
    done
}

# uninstall_quarantine_data_root <service_id> -> moves a stateful service's
# own real data root to its sibling <data root>-removed-<UTC timestamp>
# rather than deleting it, and prints the destination path (empty, and a
# non-zero exit, if there was nothing to quarantine or the move failed). A
# sibling, never a path inside the data root: mail's, backups' and webmail's
# data roots are their whole /var/lib/lesta/<service>, and mv refuses to move
# a directory into itself, which once made this fail for all three. Must be called before
# uninstall_remove_service so that function's own owned-roots cleanup never
# races the move.
uninstall_quarantine_data_root() {
    local service_id="$1" data_root dest

    data_root=$(uninstall_service_data_root "${service_id}")
    [ -n "${data_root}" ] || return 1
    [ -e "${data_root}" ] || return 1

    dest="${data_root}-removed-$(date -u +%Y%m%dT%H%M%SZ)"
    mv "${data_root}" "${dest}" || return 1

    printf '%s\n' "${dest}"
}
