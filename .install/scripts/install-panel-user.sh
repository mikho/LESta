#!/bin/sh
# shellcheck shell=sh
# shellcheck disable=SC3043
#
# .install/scripts/install-panel-user.sh
#
# Gives the control-plane application its own system user and PHP-FPM pool, so that nothing else
# on the host (a tenant's PHP, the web server's own user) reads the panel's secrets or runs code
# in its pool. Run as root from the panel's own checkout, after install-cp.sh and before
# install-signer.sh; on an existing install, run it once to move the panel off www-data:
#
#   sudo .install/scripts/install-panel-user.sh --apply [--php-version 8.4] [--nginx-vhost /etc/nginx/sites-available/lesta]
#
# What it does, each step idempotent:
#   - creates the system user and group lesta-panel (no shell, no home);
#   - gives it the .env (mode 0600), storage/ and bootstrap/cache, and nobody else;
#   - writes the pool lesta-panel for the chosen PHP version: its socket /run/lesta-panel/php.sock
#     is the web server's (www-data) to connect to, its open_basedir is the checkout and its temp
#     folder is storage/framework/tmp;
#   - hides /run/lesta-panel from apache2 (a systemd drop-in with InaccessiblePaths), since a
#     tenant's .htaccess can make Apache proxy to any socket www-data opens, with FastCGI
#     parameters that override the panel's .env; nginx, which serves the panel, keeps it;
#   - with --nginx-vhost, points that file's one fastcgi_pass at the new socket and reloads nginx
#     (without it, prints the line to change);
#   - moves a lesta-queue*.service of this checkout and www-data's schedule:run crontab line to
#     the new user;
#   - runs install-signer.sh again when the signer is installed, since it admits one uid;
#   - disables the PHP version's stock www pool when no vhost points at it any more.
set -eu

PANEL_USER="lesta-panel"
POOL_SOCKET_DIR="/run/lesta-panel"
POOL_SOCKET="${POOL_SOCKET_DIR}/php.sock"
TMPFILES_CONF="/etc/tmpfiles.d/lesta-panel.conf"
APACHE_DROPIN_DIR="/etc/systemd/system/apache2.service.d"
APACHE_DROPIN="${APACHE_DROPIN_DIR}/lesta-panel-socket.conf"
WEB_GROUP="www-data"
APPLY=0
PHP_VERSION=""
NGINX_VHOST=""

fail() {
    printf 'install-panel-user.sh: %s\n' "$1" >&2
    exit 1
}

usage() {
    cat <<'USAGE' >&2
Usage: install-panel-user.sh --apply [--php-version <X.Y>] [--nginx-vhost <file>]

  --apply         Required: this script changes system configuration.
  --php-version   The PHP-FPM version the panel runs on. Default: the php on the PATH.
  --nginx-vhost   The panel's own nginx server file. Its fastcgi_pass is pointed at the new
                  pool's socket and nginx is reloaded. Without it the line to change is printed.
USAGE
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --apply)
            APPLY=1
            shift
            ;;
        --php-version)
            [ "$#" -ge 2 ] || fail "--php-version requires a value"
            PHP_VERSION="$2"
            shift 2
            ;;
        --nginx-vhost)
            [ "$#" -ge 2 ] || fail "--nginx-vhost requires a value"
            NGINX_VHOST="$2"
            shift 2
            ;;
        --help)
            usage
            exit 0
            ;;
        *)
            usage
            fail "unrecognized argument: $1"
            ;;
    esac
done

[ "${APPLY}" -eq 1 ] || { usage; fail "--apply is required"; }
[ "$(id -u)" = "0" ] || fail "must run as root"

repo_root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
[ -f "${repo_root}/artisan" ] || fail "${repo_root} is not the panel's checkout"
[ -f "${repo_root}/.env" ] || fail "${repo_root}/.env is missing; run install-cp.sh first"

case "${repo_root}" in
    *[!A-Za-z0-9._/-]*) fail "the checkout path ${repo_root} has characters a pool file cannot carry" ;;
esac

[ -n "${PHP_VERSION}" ] || PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null) || fail "no php on the PATH; pass --php-version"
printf '%s' "${PHP_VERSION}" | grep -Eq '^[0-9]+\.[0-9]+$' || fail "--php-version must look like 8.4 (got: ${PHP_VERSION})"

pool_dir="/etc/php/${PHP_VERSION}/fpm/pool.d"
[ -d "${pool_dir}" ] || fail "${pool_dir} does not exist; install php${PHP_VERSION}-fpm first"
getent group "${WEB_GROUP}" >/dev/null 2>&1 || fail "the group ${WEB_GROUP} does not exist; install the web server first"

if [ -n "${NGINX_VHOST}" ]; then
    [ -f "${NGINX_VHOST}" ] || fail "--nginx-vhost: ${NGINX_VHOST} is not a file"
    [ "$(grep -c '^[[:space:]]*fastcgi_pass[[:space:]]' "${NGINX_VHOST}")" = "1" ] \
        || fail "--nginx-vhost: ${NGINX_VHOST} must have exactly one fastcgi_pass line; change it by hand"
fi

# --- the user -----------------------------------------------------------------------------------

getent group "${PANEL_USER}" >/dev/null 2>&1 || groupadd --system "${PANEL_USER}"

if ! id -u "${PANEL_USER}" >/dev/null 2>&1; then
    useradd --system --gid "${PANEL_USER}" --home-dir /nonexistent --no-create-home --shell /usr/sbin/nologin "${PANEL_USER}"
    printf 'install-panel-user.sh: created the system user %s\n' "${PANEL_USER}"
fi

# --- the socket's folder, out of Apache's reach --------------------------------------------------

# A tenant's .htaccess can make Apache proxy ([P] or [H]) to any socket www-data may open, with a
# script name and FastCGI parameters of its choosing; in the panel's pool those parameters would
# override .env (APP_KEY, the session driver). The pool's socket is therefore in a folder of its
# own, which apache2 runs without (its unit's InaccessiblePaths); nginx serves the panel and keeps
# it. The folder is made at every boot, before either web server starts.
printf 'd %s 0750 root %s -\n' "${POOL_SOCKET_DIR}" "${WEB_GROUP}" > "${TMPFILES_CONF}"
systemd-tmpfiles --create "${TMPFILES_CONF}" || fail "systemd-tmpfiles could not create ${POOL_SOCKET_DIR}"

mkdir -p "${APACHE_DROPIN_DIR}"
cat > "${APACHE_DROPIN}.tmp" <<DROPIN
# Written by .install/scripts/install-panel-user.sh: the panel's PHP pool socket is not Apache's to
# reach, whatever a tenant's .htaccess proxies to.
[Service]
InaccessiblePaths=-${POOL_SOCKET_DIR}
DROPIN
chmod 0644 "${APACHE_DROPIN}.tmp"
mv -f "${APACHE_DROPIN}.tmp" "${APACHE_DROPIN}"
systemctl daemon-reload

# A running Apache keeps the namespace it started with: only a restart takes the folder away.
if systemctl is-active --quiet apache2.service; then
    systemctl restart apache2.service || fail "apache2.service did not restart with ${APACHE_DROPIN}"
    printf 'install-panel-user.sh: apache2 restarted without access to %s\n' "${POOL_SOCKET_DIR}"
fi

# --- the pool -----------------------------------------------------------------------------------

temp_dir="${repo_root}/storage/framework/tmp"

cat > "${pool_dir}/lesta-panel.conf.tmp" <<POOL
; Written by .install/scripts/install-panel-user.sh. The control-plane application's own pool.
[lesta-panel]
user = ${PANEL_USER}
group = ${PANEL_USER}
listen = ${POOL_SOCKET}
listen.owner = ${WEB_GROUP}
listen.group = ${WEB_GROUP}
listen.mode = 0660
; ondemand: an idle panel holds no worker. Eight is enough for a few administrators and the
; pages' own polling; each worker is about 40 MB.
pm = ondemand
pm.max_children = 8
pm.process_idle_timeout = 60s
pm.max_requests = 500
; Only the panel's own files run here, whatever script name a request carries, and its temp
; files stay out of the shared /tmp.
php_admin_value[open_basedir] = ${repo_root}
php_admin_value[sys_temp_dir] = ${temp_dir}
php_admin_value[upload_tmp_dir] = ${temp_dir}
POOL
chmod 0644 "${pool_dir}/lesta-panel.conf.tmp"
mv -f "${pool_dir}/lesta-panel.conf.tmp" "${pool_dir}/lesta-panel.conf"

"php-fpm${PHP_VERSION}" -t >/dev/null 2>&1 || fail "php-fpm${PHP_VERSION} refuses its configuration with ${pool_dir}/lesta-panel.conf; see php-fpm${PHP_VERSION} -t"

# --- what the panel owns ------------------------------------------------------------------------

# The .env holds APP_KEY and the database password: the panel's user alone reads it. storage/ holds
# logs, sessions' files and staged backups.
chown "${PANEL_USER}:${PANEL_USER}" "${repo_root}/.env"
chmod 0600 "${repo_root}/.env"

install -d -m 0700 -o "${PANEL_USER}" -g "${PANEL_USER}" "${temp_dir}"
chown -R "${PANEL_USER}:${PANEL_USER}" "${repo_root}/storage" "${repo_root}/bootstrap/cache"
chmod -R o-rwx "${repo_root}/storage"

systemctl reload-or-restart "php${PHP_VERSION}-fpm.service" || fail "php${PHP_VERSION}-fpm.service did not reload"

for _ in 1 2 3 4 5 6 7 8 9 10; do
    [ -S "${POOL_SOCKET}" ] && break
    sleep 0.5
done
[ -S "${POOL_SOCKET}" ] || fail "the pool did not create ${POOL_SOCKET}; see journalctl -u php${PHP_VERSION}-fpm"
printf 'install-panel-user.sh: the pool lesta-panel listens on %s\n' "${POOL_SOCKET}"

# --- the web server -----------------------------------------------------------------------------

if [ -n "${NGINX_VHOST}" ]; then
    cp -p "${NGINX_VHOST}" "${NGINX_VHOST}.before-lesta-panel"
    sed -i "s|^\([[:space:]]*\)fastcgi_pass[[:space:]].*;|\1fastcgi_pass unix:${POOL_SOCKET};|" "${NGINX_VHOST}"

    if nginx -t >/dev/null 2>&1; then
        systemctl reload nginx
        rm -f "${NGINX_VHOST}.before-lesta-panel"
        printf 'install-panel-user.sh: %s now passes to %s\n' "${NGINX_VHOST}" "${POOL_SOCKET}"
    else
        mv -f "${NGINX_VHOST}.before-lesta-panel" "${NGINX_VHOST}"
        fail "nginx refuses its configuration with the new fastcgi_pass; ${NGINX_VHOST} was put back"
    fi
else
    printf 'install-panel-user.sh: NEXT: in the panel'"'"'s web server file, set\n' >&2
    printf 'install-panel-user.sh:     fastcgi_pass unix:%s;\n' "${POOL_SOCKET}" >&2
    printf 'install-panel-user.sh: and reload the web server. Until then the panel answers with an error.\n' >&2
fi

# --- queue worker and scheduler -----------------------------------------------------------------

for unit in /etc/systemd/system/lesta-queue*.service; do
    [ -f "${unit}" ] || continue
    grep -q "^WorkingDirectory=${repo_root}\$" "${unit}" || continue

    if ! grep -q "^User=${PANEL_USER}\$" "${unit}"; then
        sed -i "s|^User=.*|User=${PANEL_USER}|" "${unit}"
        systemctl daemon-reload
        printf 'install-panel-user.sh: %s now runs as %s\n' "$(basename "${unit}")" "${PANEL_USER}"
    fi

    systemctl restart "$(basename "${unit}")" || fail "$(basename "${unit}") did not restart"
done

schedule_line=$(crontab -u "${WEB_GROUP}" -l 2>/dev/null | grep -F "cd ${repo_root} " | grep -F "artisan schedule:run" | head -n 1 || true)

if [ -n "${schedule_line}" ]; then
    { crontab -u "${PANEL_USER}" -l 2>/dev/null | grep -vF "artisan schedule:run" || true; printf '%s\n' "${schedule_line}"; } | crontab -u "${PANEL_USER}" -
    { crontab -u "${WEB_GROUP}" -l 2>/dev/null | grep -vF "${schedule_line}" || true; } | crontab -u "${WEB_GROUP}" -
    printf 'install-panel-user.sh: the scheduler line moved to the crontab of %s\n' "${PANEL_USER}"
elif ! crontab -u "${PANEL_USER}" -l 2>/dev/null | grep -qF "artisan schedule:run"; then
    printf 'install-panel-user.sh: NEXT: add the scheduler to the crontab of %s (sudo crontab -u %s -e):\n' "${PANEL_USER}" "${PANEL_USER}" >&2
    printf 'install-panel-user.sh:     * * * * * cd %s && php artisan schedule:run >> /dev/null 2>&1\n' "${repo_root}" >&2
fi

# --- the signer admits one uid ------------------------------------------------------------------

if [ -f /etc/systemd/system/lesta-signer.service ]; then
    "${repo_root}/.install/scripts/install-signer.sh" --apply --panel-user "${PANEL_USER}" >/dev/null \
        || fail "install-signer.sh --panel-user ${PANEL_USER} failed; run it by hand"
    printf 'install-panel-user.sh: the operation signer now admits %s\n' "${PANEL_USER}"
fi

# --- the stock pool -----------------------------------------------------------------------------

# A PHP interpreter running as the web server's user with no open_basedir, which a tenant's
# .htaccess can reach where Apache serves tenants. Left alone while any vhost still passes to it.
stock_pool="${pool_dir}/www.conf"

if [ -f "${stock_pool}" ]; then
    stock_socket=$(sed -n 's/^[[:space:]]*listen[[:space:]]*=[[:space:]]*\(\/[^[:space:]]*\).*/\1/p' "${stock_pool}" | head -n 1)
    in_use=0

    for dir in /etc/nginx/sites-enabled /etc/nginx/conf.d /etc/apache2/sites-enabled /etc/apache2/conf-enabled; do
        [ -d "${dir}" ] || continue
        if [ -n "${stock_socket}" ] && grep -RqsF "${stock_socket}" "${dir}"; then
            in_use=1
        fi
    done

    if [ "${in_use}" -eq 0 ]; then
        mv -f "${stock_pool}" "${stock_pool}.disabled-by-lesta"
        # The php-fpm installer's open_basedir drop-in for the stock pool: alone it is a [www]
        # pool with no listen line, and php-fpm would not start.
        rm -f "${pool_dir}/zz-lesta-www.conf"
        systemctl reload-or-restart "php${PHP_VERSION}-fpm.service" || fail "php${PHP_VERSION}-fpm.service did not reload without its stock pool"
        printf 'install-panel-user.sh: disabled the stock www pool of php%s (renamed, not deleted)\n' "${PHP_VERSION}"
    else
        printf 'install-panel-user.sh: the stock www pool of php%s is still used by a web server file and was left on\n' "${PHP_VERSION}" >&2
    fi
fi

printf 'install-panel-user.sh: done. The panel runs as %s.\n' "${PANEL_USER}"
