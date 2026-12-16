#!/bin/sh
# shellcheck shell=sh
# dash (the only /bin/sh on Ubuntu 24.04/26.04) supports local; the single
# file-wide directive below (it appears before this file's first command)
# suppresses SC3043 for every `local` use in this file.
# shellcheck disable=SC3043
#
# install-cp.sh (repository root)
#
# Guides an operator through setting up the LESta control-plane application
# itself (the Laravel/Inertia app in this repository) -- a different thing
# from install.sh, which fetches .install/ onto a hosting NODE. This script
# assumes it is being run from inside a real, full checkout of this
# repository (composer.json, artisan, app/ all present) -- the control-plane
# app needs essentially all of it, unlike a node, so there is no sparse-fetch
# step here to guide through.
#
# Scope, deliberately: this script only ever touches files inside this
# checkout (.env) and runs composer/npm/artisan against them. It never
# touches system-wide web server, systemd, or crontab configuration --
# those are printed as copy-pasteable guidance at the end instead, the same
# "never silently mutate operator-owned system config" boundary
# .install/services/nginx (etc.) already draws around nginx.conf itself.
#
# If this box also ran .install/services/mariadb/install.sh (the ADR's own
# default single-node deployment: control-plane and tenant database share
# one physical node), its real, generated DB_* credentials at
# /etc/lesta/mariadb-control-plane-app.env are picked up automatically
# instead of asking you to hand-merge them, per that installer's own
# printed instruction.
set -eu

SCRIPT_VERSION="1.0.0"
CONTROL_PLANE_CREDENTIALS_FILE="/etc/lesta/mariadb-control-plane-app.env"

EXIT_OK=0
EXIT_INVALID_INVOCATION=10
EXIT_UNSUPPORTED_PLATFORM=11
EXIT_MUTATION_FAILURE=20

ASSUME_YES=0
SEED=""
ENV_FILE=".env"

usage() {
    cat <<USAGE >&2
Usage: install-cp.sh [--yes] [--seed|--no-seed] [--help] [--version]

Sets up the LESta control-plane application in this checkout: .env,
APP_KEY, composer/npm dependencies, a production asset build, and
database migrations. Run from the repository root.

  --yes        Non-interactive: accept every default / detected value
               without prompting (for scripted or repeat installs).
  --seed       Run the database seeders after migrating (fresh install).
  --no-seed    Skip seeding (upgrading an existing install).
               Without either, you are asked, unless --yes is given (in
               which case seeding is skipped, the safe default for a
               re-run against an existing database).
  --help       Print this message.
  --version    Print this script's own version and exit.

This never touches system-wide web server, systemd, or crontab
configuration -- it prints copy-pasteable guidance for those at the end
instead.
USAGE
}

fail_invocation() {
    printf 'install-cp.sh: %s\n' "$1" >&2
    usage
    exit "${EXIT_INVALID_INVOCATION}"
}

fail_mutation() {
    printf 'install-cp.sh: %s\n' "$1" >&2
    exit "${EXIT_MUTATION_FAILURE}"
}

parse_args() {
    while [ "$#" -gt 0 ]; do
        case "$1" in
            --yes)
                ASSUME_YES=1
                ;;
            --seed)
                SEED="yes"
                ;;
            --no-seed)
                SEED="no"
                ;;
            --help)
                usage
                exit "${EXIT_OK}"
                ;;
            --version)
                printf 'install-cp.sh %s\n' "${SCRIPT_VERSION}"
                exit "${EXIT_OK}"
                ;;
            *)
                fail_invocation "unrecognized argument: $1"
                ;;
        esac
        shift
    done
}

require_checkout() {
    if [ ! -f "artisan" ] || [ ! -f "composer.json" ]; then
        fail_invocation "run this from the root of a full LESta checkout (artisan and composer.json not found here) -- not the sparse .install-only checkout install.sh creates"
    fi
}

require_command() {
    command -v "$1" >/dev/null 2>&1 || {
        printf 'install-cp.sh: %s is required and was not found on PATH.\n' "$1" >&2
        exit "${EXIT_UNSUPPORTED_PLATFORM}"
    }
}

# require_platform_reqs: checks the committed composer.lock against this
# machine's real PHP version and extensions, before anything is written.
# A major/minor PHP check was not enough: composer.json says ^8.4, but 20
# locked symfony/* packages require >=8.4.1, so PHP 8.4.0 passed that check
# and only failed later, at `composer install`, after configure_env_file had
# already rewritten .env. `check-platform-reqs --lock` checks the exact
# locked requirements (extensions included), and Composer deliberately
# ignores config.platform for it, so a platform override can't mask a real
# mismatch. Composer 2.x supports --lock; Composer 1.x does not, and fails this
# check too, which is the right outcome.
require_platform_reqs() {
    [ -f "composer.lock" ] || fail_invocation "composer.lock not found -- this checkout is incomplete"

    if ! composer check-platform-reqs --lock --no-dev >&2; then
        printf 'install-cp.sh: this machine does not meet the committed composer.lock requirements (see the failed lines above). Nothing was changed.\n' >&2
        exit "${EXIT_UNSUPPORTED_PLATFORM}"
    fi
}

preflight() {
    require_checkout
    require_command php
    require_command composer
    require_platform_reqs
    require_command node
    require_command npm
}

# ask <prompt> <default> -> prints the answer (default kept on Enter, or
# always the default when --yes was given, so this same function serves both
# the interactive and non-interactive paths without a second code path).
ask() {
    prompt="$1"
    default="$2"

    if [ "${ASSUME_YES}" -eq 1 ]; then
        printf '%s\n' "${default}"
        return
    fi

    printf '%s [%s]: ' "${prompt}" "${default}" >&2
    read -r answer
    if [ -z "${answer}" ]; then
        printf '%s\n' "${default}"
    else
        printf '%s\n' "${answer}"
    fi
}

# current_env_value <key> <fallback> -> the key's current value in
# ${ENV_FILE} if it's already set to something real, else <fallback> --
# lets every prompt default to "keep what's already there" on a re-run
# instead of forgetting it.
current_env_value() {
    key="$1"
    fallback="$2"
    existing=$(grep "^${key}=" "${ENV_FILE}" 2>/dev/null | head -n1 | cut -d= -f2- || true)
    if [ -n "${existing}" ]; then
        printf '%s\n' "${existing}"
    else
        printf '%s\n' "${fallback}"
    fi
}

# set_env_value <key> <value> -> replaces KEY=... in ${ENV_FILE} (or appends
# it if absent). Uses awk with the key/value passed through the environment,
# never interpolated into the awk program text or a sed pattern, so a value
# containing /, &, or other pattern-special characters (a hand-typed DB
# password, say) can never corrupt the substitution.
set_env_value() {
    key="$1"
    value="$2"

    # Written under umask 077 and given the final mode before it replaces the .env, so the secrets
    # are never world-readable, not even while the script waits at a prompt.
    (umask 077 && env_key="${key}" env_value="${value}" awk '
        BEGIN { done = 0; k = ENVIRON["env_key"]; v = ENVIRON["env_value"] }
        index($0, k "=") == 1 { print k "=" v; done = 1; next }
        { print }
        END { if (!done) print k "=" v }
    ' "${ENV_FILE}" > "${ENV_FILE}.tmp") || fail_mutation "failed to update ${key} in ${ENV_FILE}"
    restrict_env_mode "${ENV_FILE}.tmp"
    mv "${ENV_FILE}.tmp" "${ENV_FILE}" || fail_mutation "failed to write ${ENV_FILE}"
}

# The panel's own user (.install/scripts/install-panel-user.sh) once it exists; before that, and on
# an install that never ran that script, the web server's group.
PANEL_USER="lesta-panel"

panel_user_exists() {
    id -u "${PANEL_USER}" >/dev/null 2>&1
}

# restrict_env_mode <file>: the panel's user alone (mode 0600), or mode 0640 with group www-data
# while the panel still runs as the web server's user.
restrict_env_mode() {
    if panel_user_exists; then
        if ! chown "${PANEL_USER}:${PANEL_USER}" "$1" || ! chmod 0600 "$1"; then
            fail_mutation "failed to give $1 to ${PANEL_USER} alone"
        fi

        return 0
    fi

    chmod 0640 "$1" || fail_mutation "failed to restrict $1 to mode 0640"

    if getent group www-data >/dev/null 2>&1; then
        chgrp www-data "$1" || printf 'install-cp.sh: warning: could not give group www-data read access to %s; the web server may not be able to read it\n' "$1" >&2
    fi
}

# The .env holds APP_KEY (which decrypts every encrypted column: backup keys, storage keys, tenant
# database passwords) and the control-plane database password. Rewriting it with mv resets its mode
# to the umask, so this runs after every step that rewrites it, and once more at the end: artisan
# run by root leaves root's files in storage/. Nobody but the panel may read either, in particular
# no tenant account on a node that shares this host.
secure_env_file() {
    [ -f "${ENV_FILE}" ] || return 0

    restrict_env_mode "${ENV_FILE}"

    # storage/ holds logs and staged backup files; bootstrap/cache the compiled configuration.
    if [ -d storage ]; then
        if panel_user_exists; then
            chown -R "${PANEL_USER}:${PANEL_USER}" storage bootstrap/cache 2>/dev/null || true
        elif getent group www-data >/dev/null 2>&1; then
            chgrp -R www-data storage 2>/dev/null || true
        fi

        chmod -R o-rwx storage || fail_mutation "failed to restrict storage/ to its owner and group"
    fi
}

configure_env_file() {
    if [ ! -f "${ENV_FILE}" ]; then
        # The production template; .env.example is the development file.
        env_template=".env.production.example"
        [ -f "${env_template}" ] || env_template=".env.example"
        [ -f "${env_template}" ] || fail_mutation "${env_template} not found -- cannot create ${ENV_FILE}"
        (umask 077 && cp "${env_template}" "${ENV_FILE}") || fail_mutation "failed to create ${ENV_FILE}"
        restrict_env_mode "${ENV_FILE}"
        printf 'install-cp.sh: created %s from %s\n' "${ENV_FILE}" "${env_template}"
    fi

    app_url=$(ask "Application URL (APP_URL)" "$(current_env_value APP_URL http://localhost)")
    set_env_value APP_URL "${app_url}"
    set_env_value APP_ENV "production"
    set_env_value APP_DEBUG "false"
    # Production defaults that .env.example (written for development) does not have: sessions
    # encrypted at rest, and logs at warning so request data and debug detail are not kept.
    set_env_value SESSION_ENCRYPT "true"
    set_env_value LOG_LEVEL "warning"
    # One log file a day with old ones removed, in place of one file that grows for ever. A stack
    # the administrator chose (daily,slack) is left alone.
    if [ "$(current_env_value LOG_STACK single)" = "single" ]; then
        set_env_value LOG_STACK "daily"
    fi
    # config/provisioning.php's own default ("fake", never touches a real
    # node, always reports success) is correct for automated tests, never
    # for a real deployment -- found the hard way deploying to a real node
    # for the first time: every provisioning operation silently no-ops and
    # reports success regardless. Forced explicitly here rather than
    # relying solely on .env.example's own default, since an existing .env
    # created before this fix (or by some other means) would otherwise
    # keep silently defaulting to fake forever.
    set_env_value PROVISIONING_DRIVER "daemon"

    if [ -r "${CONTROL_PLANE_CREDENTIALS_FILE}" ]; then
        printf 'install-cp.sh: found %s (written by .install/services/mariadb/install.sh on this node) -- using its real, generated DB credentials instead of asking.\n' "${CONTROL_PLANE_CREDENTIALS_FILE}"
        # Shaped as plain KEY=VALUE lines by that installer's own write step
        # (DB_CONNECTION/DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD)
        # -- read here the same restricted way, never sourced as a script.
        while IFS='=' read -r cred_key cred_value; do
            case "${cred_key}" in
                DB_CONNECTION | DB_HOST | DB_PORT | DB_DATABASE | DB_USERNAME | DB_PASSWORD)
                    set_env_value "${cred_key}" "${cred_value}"
                    ;;
            esac
        done <"${CONTROL_PLANE_CREDENTIALS_FILE}"
    else
        printf 'install-cp.sh: %s not found -- this node did not run the MariaDB node installer, or the control-plane database lives elsewhere. Enter its connection details:\n' "${CONTROL_PLANE_CREDENTIALS_FILE}" >&2
        db_host=$(ask "Database host (DB_HOST)" "$(current_env_value DB_HOST 127.0.0.1)")
        db_port=$(ask "Database port (DB_PORT)" "$(current_env_value DB_PORT 3306)")
        db_database=$(ask "Database name (DB_DATABASE)" "$(current_env_value DB_DATABASE lesta)")
        db_username=$(ask "Database username (DB_USERNAME)" "$(current_env_value DB_USERNAME lesta)")
        db_password=$(ask "Database password (DB_PASSWORD)" "$(current_env_value DB_PASSWORD '')")
        set_env_value DB_CONNECTION mariadb
        set_env_value DB_HOST "${db_host}"
        set_env_value DB_PORT "${db_port}"
        set_env_value DB_DATABASE "${db_database}"
        set_env_value DB_USERNAME "${db_username}"
        set_env_value DB_PASSWORD "${db_password}"
    fi
}

install_dependencies() {
    printf 'install-cp.sh: composer install --no-dev --optimize-autoloader\n'
    composer install --no-dev --optimize-autoloader || fail_mutation "composer install failed"
}

# After ensure_app_key: the build runs "php artisan wayfinder:generate", which starts the
# application and fails on a new host while APP_KEY is still empty.
build_frontend() {
    printf 'install-cp.sh: npm ci && npm run build\n'
    npm ci || fail_mutation "npm ci failed"
    npm run build || fail_mutation "npm run build failed"
}

ensure_app_key() {
    if ! grep -q '^APP_KEY=base64:' "${ENV_FILE}" 2>/dev/null; then
        printf 'install-cp.sh: generating APP_KEY\n'
        php artisan key:generate --force || fail_mutation "php artisan key:generate failed"
    fi
}

run_migrations() {
    do_seed="${SEED}"
    if [ -z "${do_seed}" ]; then
        if [ "${ASSUME_YES}" -eq 1 ]; then
            do_seed="no"
        else
            do_seed=$(ask "Fresh install -- seed default roles/packages too? (yes/no)" "yes")
        fi
    fi

    printf 'install-cp.sh: php artisan migrate --force\n'
    php artisan migrate --force || fail_mutation "php artisan migrate failed"

    if [ "${do_seed}" = "yes" ]; then
        printf 'install-cp.sh: php artisan db:seed --force\n'
        php artisan db:seed --force || fail_mutation "php artisan db:seed failed"
    fi
}

print_next_steps() {
    app_dir=$(pwd)

    cat <<NEXT

install-cp.sh: done. The control-plane application is installed and its database is migrated.

Three things this script deliberately does not touch (steps 1 to 3) -- they depend on your
own web server, init system, and existing configuration, so here is what to
add rather than an automatic change to files it does not own:

0. The panel's own user and PHP-FPM pool, before anything else below: nothing
   else on this host may read .env or run code in the panel's pool.

     sudo ${app_dir}/.install/scripts/install-panel-user.sh --apply

   It creates the user lesta-panel, gives it .env and storage/, and writes the
   pool that listens on /run/php/lesta-panel.sock.

1. Web server (nginx + php-fpm example; document root MUST be public/, never the repo root):

   If this same server also runs any hosting-node service (the single-node
   default), put this app on its own port (8443 shown) instead of 443 --
   nginx can multiplex it with every tenant WebDomain's own vhost on 443 via
   SNI, but keeping the admin/management interface off the tenant-facing
   port is worth doing anyway, and costs nothing on a node with spare ports.
   Match APP_URL above to whichever port you actually use. Running this app
   standalone, with nothing else on this server? Skip the redirect block and
   use plain "listen 443 ssl;" directly instead.

     server {
         listen 80;
         server_name your-lesta-domain.example;
         return 301 https://\$host:8443\$request_uri;
     }

     # Every other host name on this port is refused, during the TLS handshake or, with the
     # right name there and another Host header, without an answer. The panel builds the links
     # it mails from the host it is asked for, and refuses other hosts itself as well.
     server {
         listen 8443 ssl default_server;
         server_name _;
         ssl_reject_handshake on;
         return 444;
     }

     server {
         listen 8443 ssl;
         server_name your-lesta-domain.example;
         ssl_certificate     /path/to/your/certificate.crt;
         ssl_certificate_key /path/to/your/certificate.key;
         root ${app_dir}/public;
         index index.php;

         # The browser file manager uploads a file (up to 4 MB) as base64 in one request.
         # nginx's 1m default would refuse it with a 413 before PHP ever saw it; this
         # matches PHP's default post_max_size of 8M.
         client_max_body_size 8m;

         location / {
             try_files \$uri \$uri/ /index.php?\$query_string;
         }

         location ~ \.php\$ {
             # Not "include snippets/fastcgi-php.conf;": if this same server
             # also runs the nginx hosting-node capability (the single-node
             # default), that stock file's own nested relative include
             # breaks web.nginx.v1's own config validation for every other
             # resource on the node. Inlined here instead; see the
             # Installation Guide's Chapter 11 for why.
             fastcgi_split_path_info ^(.+?\\.php)(/.*)\$;
             try_files \$fastcgi_script_name =404;
             set \$path_info \$fastcgi_path_info;
             fastcgi_param PATH_INFO \$path_info;
             fastcgi_index index.php;
             include /etc/nginx/fastcgi_params;
             fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
             fastcgi_pass unix:/run/php/lesta-panel.sock;
             # The response headers (security policy, encrypted session cookies) can exceed
             # nginx's default FastCGI header buffer, which is a 502 for the visitor.
             fastcgi_buffer_size 16k;
             fastcgi_buffers 8 16k;
         }

         location ~ /\.(?!well-known).* {
             deny all;
         }
     }

   Put a real TLS certificate in front of this (the node agent's own
   enrollment, and every ACME-issued tenant certificate, both depend on
   APP_URL actually terminating HTTPS).

   On a server running the LESta firewall baseline, that port is closed until
   you open it, once, with the node installer (run from the node's own
   /opt/lesta checkout; --services takes any service already installed there):

     sudo .install/scripts/install-selected.sh --apply --yes --services <one-installed-service> --management-port 8443

2. Queue worker (systemd unit, since QUEUE_CONNECTION=database in .env means
   queued jobs -- ACME issuance, provisioning -- sit in the database until a
   real worker processes them):

     [Unit]
     Description=LESta control-plane queue worker
     After=network.target mariadb.service
     # Never give up: a database restart (an unattended package update) must
     # not leave the worker stopped for good.
     StartLimitIntervalSec=0

     [Service]
     User=lesta-panel
     WorkingDirectory=${app_dir}
     ExecStart=/usr/bin/php ${app_dir}/artisan queue:work --tries=3 --sleep=3
     Restart=always
     RestartSec=5
     # The worker writes below storage and bootstrap/cache only.
     NoNewPrivileges=yes
     ProtectSystem=strict
     ReadWritePaths=${app_dir}/storage ${app_dir}/bootstrap/cache
     PrivateTmp=yes
     PrivateDevices=yes
     ProtectHome=yes
     ProtectKernelTunables=yes
     ProtectKernelModules=yes
     ProtectControlGroups=yes
     RestrictSUIDSGID=yes
     LockPersonality=yes
     RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6

     [Install]
     WantedBy=multi-user.target

   And a second worker for certificate orders, which wait on the certificate
   authority for minutes and must not hold the first one. The same unit as
   lesta-queue-slow.service with this line, then ACME_QUEUE=slow in .env:

     ExecStart=/usr/bin/php ${app_dir}/artisan queue:work --queue=slow --sleep=5 --timeout=600

3. Scheduler (one line in the crontab of lesta-panel, sudo crontab -u lesta-panel -e
   -- ACME renewal, usage metrics, backups, and DKIM rotation are all real
   Schedule::command() entries in routes/console.php that never run without this):

     * * * * * cd ${app_dir} && php artisan schedule:run >> /dev/null 2>&1

4. The operation signer: it signs everything the panel sends a node, and
   /up answers 500 until it runs.

     sudo ${app_dir}/.install/scripts/install-signer.sh --apply

5. Escrow the secrets (after install-signer.sh, and again after every key
   change): without them a lost panel disk makes every backup unreadable.

     sudo ${app_dir}/.install/scripts/escrow-panel-secrets.sh export --out /root/lesta-escrow.enc

   Move the file off this host and keep its passphrase apart from it.

Once the web server is up, log in and continue with the in-app Admin Guide
(/docs/admin-guide) to create your first hosting account, or the
Installation Guide (/docs/installation-guide) to enroll your first node.
NEXT
}

main() {
    parse_args "$@"
    preflight
    configure_env_file
    secure_env_file
    install_dependencies
    ensure_app_key
    secure_env_file
    build_frontend
    run_migrations
    secure_env_file
    print_next_steps
}

main "$@"
