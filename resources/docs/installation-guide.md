# LESta Installation Guide

This is a working manual for setting up a real infrastructure node — the actual Ubuntu server LESta will manage.

---

## Chapter 1: Prerequisites

- **Operating system**: Ubuntu 24.04 or 26.04 (`.install/base/manifest.json`'s own `supported_ubuntu`). The versions differ by release: on 24.04 a node gets MariaDB 11.4 and PHP 8.1 to 8.4 (8.3 from Ubuntu, the others from packages.sury.org/php); on 26.04 it gets MariaDB 11.8 (11.4 has no package repository for 26.04) and PHP 8.5 from Ubuntu's own archive, with Dovecot 2.4. A node that still lists the frozen ondrej/php PPA is moved to packages.sury.org/php by the next installer run; the installed PHP packages stay. The panel only offers a domain the PHP versions its server reports.
- **A dedicated machine or VM per node.** LESta's own model is one agent per physical/virtual server; nothing here is written to share a node's identity across two separate LESta deployments.
- **Root or sudo access** on that server, since installers create system users, packages, and firewall rules.
- **Outbound network access** to Ubuntu's package archives (or a pre-built offline bundle — see Chapter 4).
- **The LESta control-plane app already running somewhere reachable over HTTPS.** The node's agent authenticates back to it with a bearer token, not mutual TLS (Chapter 3) — the control-plane URL you give the node **must** actually terminate real HTTPS, or the enrollment token and the long-lived credential it exchanges for both travel in plaintext. Not set up yet? `install-cp.sh`, at the repository root (see the repository's own README), walks through it: `.env`, dependencies, a production build, and migrations. In the ADR's own default single-node deployment, the control-plane app and this node's own MariaDB installation (Chapter 4) share the same physical machine — `install-cp.sh` picks up that installer's real generated database credentials automatically when they're present, instead of asking for them.
- **The panel's own user and PHP pool.** After `install-cp.sh`, run once, as root, from the panel's checkout:

    ```
    sudo .install/scripts/install-panel-user.sh --apply
    ```

    It creates the system user `lesta-panel`, gives it `.env` and `storage/`, and writes the PHP-FPM pool the web server passes to (`/run/lesta-panel/php.sock`, a folder Apache runs without). Nothing else on the host, the web server's own user included, reads the panel's secrets or runs code in its pool (Admin Guide, Chapter 9).

- **The operation signer running on the control-plane host.** Every operation the panel sends a node is signed by `lesta-signer`, a small service that holds the only signing key; a node runs nothing that is not signed with a key it pinned when it enrolled. After `install-cp.sh`, run once, as root, from the panel's checkout:

    ```
    sudo .install/scripts/install-signer.sh --apply
    ```

    It creates the `lesta-signer` user and key (in `/etc/lesta-signer`, readable by that user only), starts `lesta-signer.service`, and lets the panel's user (`lesta-panel`, or `www-data` where that user does not exist; pass `--panel-user` for another) ask it for signatures. Without it nodes cannot enroll, and the node pages say "Signer not reachable". It takes the panel's address from `APP_URL` in `.env` (or `--origin https://HOST[:PORT]`): passkeys confirm the most dangerous operations for that address only, so set `APP_URL` to the https address you use the panel at first, and run the script again when it changes. Then put your first passkey on the signer (Admin Guide, Chapter 5, "Passkey confirmation").

- **Getting `.install` onto the server:** there is no separate "LESta release bundle" artifact — see "Fetching `.install` onto the node" right below.

---

## Chapter 2: Fetching `.install` onto the node, without cloning the whole application

Full application source has no business sitting on a hosting node: the Laravel app, the full Go agent source tree, tests, and every design doc are irrelevant to a server that only ever runs `.install/`'s own scripts and the one prebuilt agent binary. `install.sh`, at the repository's own root, fetches exactly that subset via a real git partial clone plus cone-mode sparse-checkout — `.install/` and `agent/dist/lesta-agent-linux-amd64`, nothing else of substance (cone mode also leaves a handful of harmless top-level repository files present; never `app/`, `resources/`, `database/`, `tests/`, `vendor/`, `node_modules/`, or the Go agent's own source).

This is a two-step, explicit fetch-then-run, never a piped `curl | sh` — `.install/INSTALLER-CONTRACT.md`'s own "no dynamic remote script execution, or unpinned network fetch" rule applies in spirit even though this particular script does no system mutation at all (no package installs, no system users, no firewall changes — it only runs `git`):

```
curl -fsSL -o install.sh https://raw.githubusercontent.com/mikho/LESta/main/install.sh
less install.sh   # read it before running it -- it's short, and only ever runs git
chmod +x install.sh
sudo ./install.sh --dry-run --dest /opt/lesta
sudo ./install.sh --apply --yes --dest /opt/lesta
```

- `--dry-run` reports what would be fetched with zero network access and zero mutation — run this first, exactly like every real leaf installer.
- `--apply` requires `--yes`, same convention as every other script here.
- `--repo <url>` and `--ref <branch|tag|commit>` override the default repository/ref, for a fork or a pinned release.
- Re-running against the same `--dest` **updates it in place** (fetch + checkout) rather than re-cloning — the same "re-running is how you pick up an update" convention every real installer in this family follows.
- Requires git 2.25+ (partial clone and cone-mode sparse-checkout both shipped together in that release) — Ubuntu 24.04/26.04 ship well past this. `install.sh` checks and fails closed with a clear message if it isn't.

Once this finishes, continue with Chapter 3 below from inside `/opt/lesta` (or whichever `--dest` you chose).

---

## Chapter 3: Enroll the node

Do this in the LESta admin app first, before touching the server:

1. **Register the node**: `Nodes → Add node` (see the Admin Guide, Chapter 5) — just a name and hostname, no server contact happens yet.
2. **Issue an enrollment token**, either from the node's own edit page (**Issue enrollment token** button) or from the command line:
    ```
    php artisan lesta:nodes:issue-enrollment-token <node_uuid>
    ```
    Both produce the exact same one-time, 30-minute token. The raw token is shown/printed exactly once; issue a new one if it's lost.
3. **On the node**, run the agent daemon installer with that token:

    ```
    LESTA_ENROLLMENT_TOKEN=<token> .install/services/agent-daemon/install.sh --apply --yes \
        --node-uuid <node_uuid> \
        --control-plane-url https://your-lesta-domain.example
    ```

    The token goes in the environment, not on the command line, where any local user could read it while the installer runs. The control plane address must be https.

    Every installer run also adds the agent release keys listed in `.install/pins/release-keys` to `/etc/lesta/applier/release-keys`, and keeps the keys the node pins already. A run from a checkout whose agent is older than the node's is refused: update the checkout first (`git pull`). `--allow-downgrade` installs the older agent and pins exactly the checkout's keys. The node then accepts agent upgrades from the panel only when they are signed with one of those keys (Admin Guide, Chapter 5, "Upgrading the agent"). `--upgrade-public-key` from agents before 1.0.101 is gone, and a run removes the old `/etc/lesta/agent/upgrade-public-key`.

    This exchanges the token for a long-lived credential (written to `/etc/lesta/agent/node-credential`, root-only), pins the operation signer's public keys in `/etc/lesta/agent/operation-keys`, and starts the `lesta-agent-daemon` systemd service, which heartbeats the node's liveness, capabilities and service states back to LESta from here on.

    The installer also creates the node's result key in `/etc/lesta/applier/result.key` (root only), which the node signs every result with, and sends its public half to the panel.

    **A node enrolled before agent 1.0.99** must enroll again: one enrolled before 1.0.97 has no operation keys and runs no operation from the panel, and one enrolled before 1.0.99 has not sent its result key, so the panel drops all of its results. Issue it a new enrollment token and run the same command with it. The installer sees what is missing and enrolls again, which also replaces the node's credential.

    **Running it again later** (to upgrade the agent, or after updating the checkout) needs no token on an enrolled node: leave `LESTA_ENROLLMENT_TOKEN` out. A token you give always enrolls the node again, because issuing one revokes the node's credential (from agent 1.0.102 on; before, an enrolled node ignored the token and was left without a valid credential).

    The node must be able to resolve the panel's hostname and trust its TLS certificate. With a private certificate authority, install its certificate on the node first (`/usr/local/share/ca-certificates/`, then `update-ca-certificates`); otherwise enrollment fails with `enrollment_failed`.

**How the agent runs on the node.** The daemon (`lesta-agent-daemon`) runs as the unprivileged user `lesta-agent`, in a tight systemd sandbox, with no sudo rule and no write access to any live configuration. It only talks to the panel and hands each operation to a **root applier** over a local socket. The appliers are the same binary run as root, each in its own sandbox and each applying only its own capabilities:

| Unit                        | Applies                                                                                                                     |
| --------------------------- | --------------------------------------------------------------------------------------------------------------------------- |
| `lesta-applier`             | nginx, Apache, PHP-FPM, BIND, mail, the tenant database, certificates, service start/stop/restart                           |
| `lesta-applier-identity`    | the per-account system users and SFTP set-up                                                                                |
| `lesta-applier-tenant`      | the file manager, cron and usage measurement (work on tenants' own files)                                                   |
| `lesta-applier-backup`      | backups and restores                                                                                                        |
| `lesta-applier-maintenance` | uninstalling a service from the panel; the only one without a file-system sandbox, since removing a service purges packages |

The daemon passes on only operations signed for this node by the operation signer, and every applier checks the signature again, with its own record of the operations it already ran (in `/var/lib/lesta/applier/`), so a signed operation runs at most once. Only root may hand an applier an unsigned operation, which is what the installers' own self-tests do.

The daemon installer sets up the identity, tenant and maintenance appliers; each service's installer sets up the applier it needs. Installing a new agent binary restarts every applier that is running, so no part keeps the old version. The maintenance applier runs this installer's own remove mode from the directory recorded in `/etc/lesta/installer-root` (where the daemon installer was run from) and refuses to run it if anyone but root could have changed it.

This step alone doesn't give the node any real capability yet — it just makes the node exist and check in. Everything below adds an actual service.

---

## Chapter 4: The real installers, and the order they actually need to run in

| Service       | Installs                                                                                                         | Depends on                                                                                                                                                                                                                                                                                                                               |
| ------------- | ---------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `firewall`    | baseline nftables policy                                                                                         | base only — **runs automatically**, embedded in every other installer below, never invoked by hand                                                                                                                                                                                                                                       |
| `node-health` | agent registration/heartbeat plumbing                                                                            | base only — **also automatic**, embedded the same way                                                                                                                                                                                                                                                                                    |
| `nginx`       | nginx web server                                                                                                 | firewall, node-health                                                                                                                                                                                                                                                                                                                    |
| `apache`      | Apache web server                                                                                                | firewall, node-health                                                                                                                                                                                                                                                                                                                    |
| `bind9`       | BIND9 DNS server                                                                                                 | firewall, node-health                                                                                                                                                                                                                                                                                                                    |
| `mariadb`     | **both** the tenant database instance (port 3307) and this app's own control-plane database instance (port 3306) | node-health, firewall                                                                                                                                                                                                                                                                                                                    |
| `cron`        | account-scoped scheduled jobs                                                                                    | node-health                                                                                                                                                                                                                                                                                                                              |
| `acme`        | TLS certificates                                                                                                 | nginx and/or apache — **no standalone install script**; this is a Laravel-side queued job (`App\Jobs\IssueAcmeCertificate`), not something you run on the node at all. It works automatically once a web server is present.                                                                                                              |
| `mail`        | Exim + Dovecot mailboxes                                                                                         | **bind9, nginx, and acme, all already healthy**                                                                                                                                                                                                                                                                                          |
| `backups`     | encrypted whole-node snapshots                                                                                   | node-health only (deliberately minimal — it backs up whatever else happens to be present)                                                                                                                                                                                                                                                |
| `php-fpm`     | PHP 8.1 to 8.4 (24.04) or 8.5 (26.04), one isolated pool per site                                                | node-health                                                                                                                                                                                                                                                                                                                              |
| `adminer`     | Adminer, opened from a tenant database, on the node's own hostname                                               | php-fpm, nginx                                                                                                                                                                                                                                                                                                                           |
| `webmail`     | Roundcube webmail, on the node's own hostname                                                                    | mail, php-fpm, nginx                                                                                                                                                                                                                                                                                                                     |
| `statistics`  | usage/metrics collection                                                                                         | nginx and/or apache, mail, node-health, the tenant database — **no standalone install script either**; real support (access-log directives, a stats database account) is built into nginx/apache's and mariadb's own installers. Only the last step, declaring `metrics.usage.v1` in the admin UI (Admin Guide, Chapter 5), is separate. |

**Firewall and node-health never need to be run by hand at all** — every real installer below bootstraps both automatically and idempotently the first time it runs on a fresh node. The genuinely operator-run installers are: `nginx` and/or `apache`, `bind9`, `mariadb`, `cron`, `mail`, `backups`. `acme` and `statistics` are side effects of the others plus one admin-UI step, not their own install run.

**The dependency order that actually matters, if you want everything**: web server(s) first (nginx and/or apache) → DNS (bind9) → mail last of all, since mail alone needs bind9, a web server, _and_ a real ACME certificate all already working before it will even start. Databases (mariadb) and cron have no ordering relationship with the others and can go any time after the first web/DNS install has bootstrapped firewall+node-health. Backups can go literally any time.

Every installer shares the same invocation shape:

```
install.sh --dry-run|--apply|--version [--yes] [--help]
```

`--dry-run` reports what would change with zero mutation — always run this first on a new node. `--apply` requires `--yes` (no interactive prompts, ever). A handful of installers take extra required/optional flags:

- **nginx**: `--web-server nginx|apache|both` (required). Choosing `both` also installs and configures Apache as a loopback-only backend behind nginx — this is the one installer that dispatches to another (`apache/install.sh`) on your behalf.
- **apache** (only if you ever run it standalone, not via nginx's `both` dispatch): `--web-profile apache|both` (defaults to `apache`).
- **mail**: `--mail-hostname <fqdn>` (required with `--apply`) — a `WebDomain` for that exact hostname must already exist in LESta with a real, already-issued ACME certificate at `/var/lib/lesta/acme/certs/<fqdn>/{fullchain,privkey}.pem`. This is the concrete shape of "ACME must already be working" from the table above. Virus and spam scanning are optional and off on a new node, to keep its memory small: `--antivirus` installs ClamAV (clamd, about 1 GB of memory) and `--antispam` SpamAssassin (spamd, limited to two workers, about 130 MB). Without either flag a re-run keeps what the node already has; `--no-antivirus` and `--no-antispam` stop the scanner and remove the packages it brought. After adding one, declare `mail.antivirus.v1` or `mail.antispam.v1` on the node (Admin Guide, Chapter 5) so customers can switch it on per domain.
- **mariadb**, **cron**, **mail**: all accept `--offline-bundle <path>` for a fully offline install from a pre-verified package bundle (built by `.install/scripts/build-release.sh`), with zero network access needed at apply time.

**The web profile choice (nginx/apache/both) is permanent once applied.** There is no supported migration path from one to another after bootstrap — re-running the installer with a different profile is explicitly an unsupported operation, not a safe change.

**A node carries only what its services need.** Every installer installs its packages without Ubuntu's recommended extras, and the heavy parts are opt-in (virus and spam scanning, above). The first phase every installer shares also disables and stops Ubuntu services a hosting node does not use: ModemManager, udisks2, fwupd's daily refresh timer, multipathd (unless the server has multipath devices) and networkd-dispatcher (unless `/etc/networkd-dispatcher` holds hooks of your own). Nothing is uninstalled; `systemctl enable --now <unit>` brings one back. The one exception is snapd: when no snap is installed it is removed and pinned away in `/etc/apt/preferences.d/lesta-no-snapd`, because a disabled snapd starts again at boot (about 37 MB); a server with snaps keeps it. Delete that file and run `apt-get install snapd` to bring it back. unattended-upgrades is left alone. MariaDB gets small caches (a 64 MB buffer pool for the panel's database, 128 MB for customer databases, and small MyISAM, Aria and connection caches), and the Adminer and webmail PHP pools start their processes on demand. A full node (web with nginx and Apache, DNS, databases, cron, mail, backups and PHP) used about 550 MB after boot on Ubuntu 26.04 in testing, against about 1.8 GB before these defaults.

**You don't have to run these one at a time.** Chapter 5 covers `install-selected.sh`, which runs several of them together, in the correct order, from one invocation.

---

## Chapter 5: The combined installer (`install-selected.sh`)

`.install/scripts/install-selected.sh` replaces the manual, order-dependent repetition above with one invocation:

```
install-selected.sh --dry-run|--apply|--version --services <a,b,c> [options]
```

- `--services` is a comma-separated list drawn from the operator-run installers in Chapter 4's table: `nginx,apache,bind9,mariadb,cron,mail,backups,php-fpm,adminer,webmail`. `agent-daemon` (Chapter 3) is deliberately never selectable here — it takes per-node enrollment secrets, not a service choice, and stays its own separate, always-manual step.
- It resolves the real install order itself, from each selected service's own `manifest.json` (`depends_on`/`provides`). You don't have to know the ordering rule from Chapter 4 by heart; naming the services you want is enough.
- Every per-service flag from Chapter 4 still applies, just forwarded through: `--web-server`, `--web-profile`, `--mail-hostname`, `--antivirus`/`--no-antivirus`, `--antispam`/`--no-antispam`. `--offline-bundle` is scoped per service here, since one bundle is only ever built for one service: `--offline-bundle nginx=/path/to/bundle` (repeatable, one per service that needs it).
- `--management-port <port>` (opt-in, management node only): also opens that tcp port in the firewall for the control-plane web interface, e.g. `--management-port 8443`. The control-plane app is not a node service, so no installer opens its port otherwise. It is stored as its own `control-plane.ports` fragment and survives later installer runs and `--prune`. Still needs `--services`; name any service already installed on the node.
- The two MariaDB instances (3306 and 3307) listen on `127.0.0.1` only and are never opened in the firewall. Exposing one is a deliberate manual decision: add a `tcp <port>` line as your own file under `/etc/lesta/firewall/ports.d/` and re-run any installer.
- `--dry-run` genuinely runs each selected service's own real preflight — always run it first, exactly as for a single installer.
- **Fails closed before any mutation** if a selected service's own dependency isn't satisfiable by another selected service — for example, `--services mail` alone, without `bind9`/`nginx` also selected, exits `12` and names exactly what's missing. It never silently pulls in a service you didn't ask for.
- **An already-installed prerequisite satisfies a dependency without being re-listed.** If nginx and bind9 are already installed from an earlier run and you now want to add mail, `--services mail` alone is enough — the orchestrator checks the node's own real state (the same check `--prune` uses) before failing closed, so it only asks you to add a prerequisite to `--services` when that prerequisite genuinely isn't there yet.
- If one service in the run fails, every already-succeeded service in the same run stays applied — there's no automatic rollback across services. Fix the reported blocker and re-run with the same `--services`.
- `install-selected.sh` never runs `--prepare-config` on your behalf (Chapter 7's own manual prerequisite still applies per service).

Example — install nginx and cron together on a fresh node:

```
sudo apt-get install -y nginx
sudo .install/services/nginx/install.sh --prepare-config --yes
sudo .install/scripts/install-selected.sh --dry-run --services nginx,cron --web-server nginx
sudo .install/scripts/install-selected.sh --apply --yes --services nginx,cron --web-server nginx
```

---

## Chapter 6: Removing services (`--prune` and `--remove`)

> **This is a destructive operation. Read this whole chapter before using it.**

`install-selected.sh` also takes `--prune`, alongside the same `--services` selection: instead of only adding what you name, it also removes every LESta service present on the node that you didn't select, including its units, its own packages, its firewall ports and its files.

**It only ever removes LESta services.** OS packages that no LESta service owns (your shell, editors, monitoring agents, anything you installed yourself) are never touched, whatever you select.

**Always run `--prune --dry-run` first.** It performs zero mutation and lists by name which services would be dropped, and which of them would need the confirmation below.

**A service holding real data gets one extra, explicit gate — not a refusal.** `mariadb` (its tenant instance), `mail` (real received mail), `backups` (the backup artifacts themselves), and `webmail` (users' saved contacts and settings) can hold genuinely irreplaceable data. If dropping one of these from your selection would remove it, `--prune --apply` alone is not enough: you must also pass `--confirm-data-loss <service>`, once per such service. Miss one and the whole run fails closed before touching anything, naming exactly which service needs it.

**Even confirmed, that data is quarantined, not deleted.** A confirmed removal stops the service, purges its own packages, and moves its real data directory aside to `<data directory>-removed-<UTC-timestamp>` (for example `/var/lib/lesta/mail-removed-20261006T120000Z`) instead of deleting it outright. If that move fails, the service is left fully in place and the run stops. Recovering it back into a running state is a manual operation this tooling doesn't automate.

**MariaDB's control-plane instance is never a removal candidate, under any circumstance.** `mariadb-server`/`mariadb-client` are shared between the tenant database (a real, droppable capability) and this application's own control-plane database (never a `NodeCapability`, never something you'd select or drop). Dropping `mariadb` from your selection only ever stops the tenant instance and quarantines its data; the packages stay installed and the control-plane instance keeps running.

**Dropping `php-fpm`, `adminer` or `webmail` never removes PHP itself.** On a single-node install, the LESta application may run on the same php-fpm, and the PHP extensions these add are shared with every site's own PHP pool. So dropping `php-fpm` removes only LESta's own per-site pools and its own state, and dropping `adminer` or `webmail` removes only their own pool and files; php-fpm keeps running and is reloaded.

**Dropping `cron` never removes the OS's cron.** Ubuntu ships the `cron` package and service with the system, and other packages keep their own jobs in `/etc/cron.d` (`e2scrub_all`, `sysstat`, PHP's session cleaner). So dropping `cron` removes only LESta's own job files there (`lesta-<id>`) and its own state; the package, `cron.service` and every other file in `/etc/cron.d` stay.

**What two services share stays until neither needs it.** The root applier's systemd units (`lesta-applier.service`, used by nginx, Apache, BIND, mail, MariaDB and PHP-FPM; `lesta-applier-tenant.service`, used by cron and the agent daemon) are never removed with a single service, since the others still run through them.

**After a real removal, remove the capability from the node in the admin app yourself.** `--prune` has no path back into Laravel's own database, so go to `Nodes → [your node] → Capabilities` and reset the corresponding entry back to Not installed by hand (Admin Guide, Chapter 5).

### Removing one service: `--remove`

`install-selected.sh --remove <service>` removes exactly one service, with the same removal steps as `--prune` (and the same `--confirm-data-loss <service>` rule for a service holding data). It needs no `--services` list. It refuses, with exit code `12` and `still_required`, while another service present on the node depends on it (mail needs nginx and bind9; adminer needs php-fpm and nginx; webmail needs mail, php-fpm and nginx), and reports `already_absent` when the service is not there:

```
sudo .install/scripts/install-selected.sh --dry-run --remove cron
sudo .install/scripts/install-selected.sh --apply --yes --remove mariadb --confirm-data-loss mariadb
```

**Run by hand, it does not know what the panel has on the node.** Removing a service removes its configuration with it, including what it holds for each website (seen with Apache: every site's virtual host), and the panel still lists those resources. Web roots stay. Installing the service again does not bring them back: "Resync" sends changes to resources the node already has, and the node rejects them as `unknown_resource`. Delete or move those resources in the panel first, or use the panel's own Uninstall, which refuses while customers still use the service.

**From the panel.** `Nodes → [your node] → Installed services → Uninstall` runs exactly this on the node, through the maintenance applier (Admin Guide, Chapter 5). The panel refuses first while customers still use the service, confirms data loss for you on the four services that hold data, and removes the node's capabilities for the service by itself once the node reports success.

Example — a node currently running nginx, bind9, and mariadb, dropping bind9 and the mariadb tenant instance, keeping only nginx:

```
sudo .install/scripts/install-selected.sh --prune --dry-run --services nginx --web-server nginx
sudo .install/scripts/install-selected.sh --prune --apply --yes --services nginx --web-server nginx --confirm-data-loss mariadb
```

---

## Chapter 7: One real, per-service manual step you cannot skip

nginx, bind9, and apache each refuse to write to their own distribution's main config file (`/etc/nginx/nginx.conf`, `/etc/bind/named.conf`, `/etc/apache2/apache2.conf`) — this is deliberate, not a bug: a silent edit to an operator-owned file is exactly what the installer contract forbids. Before running any of these three with `--apply` (directly or via `install-selected.sh`), you must add one line to that file, either by hand or via `--prepare-config --yes` (a separate, explicit, idempotent mode that does only this one edit and nothing else):

| Service | File                                                         | Line to add                                   |
| ------- | ------------------------------------------------------------ | --------------------------------------------- |
| nginx   | `/etc/nginx/nginx.conf`, inside the `http {}` block          | `include /etc/nginx/lesta.d/*.conf;`          |
| bind9   | `/etc/bind/named.conf` itself — **never** `named.conf.local` | `include "/etc/bind/lesta.d/*.conf";`         |
| apache  | `/etc/apache2/apache2.conf`                                  | `IncludeOptional /etc/apache2/lesta.d/*.conf` |

Missing this line fails preflight with exit code `12` and a message naming the exact fix — it will not fail silently or partway through.

**Note, not a gap:** MariaDB's 11.4 LTS package repository publishes no Ubuntu 26.04 suite, so `mariadb/install.sh` pins 11.8 LTS there (11.4 on 24.04). Ubuntu's own default-archive MariaDB is never substituted.

---

## Chapter 8: After the installer succeeds

Running `install.sh --apply` on the node (directly, or via `install-selected.sh`) does **not** by itself make LESta aware the capability exists — declare it in the admin app (`Nodes → [your node] → Capabilities`, Admin Guide Chapter 5), matching exactly what you just installed:

| You ran                                                | Declare this capability                                                                                                                                  |
| ------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `nginx/install.sh`                                     | `web.nginx.v1`                                                                                                                                           |
| `apache/install.sh` (standalone or via nginx's `both`) | `web.apache.v1`                                                                                                                                          |
| `bind9/install.sh`                                     | `dns.bind9.v1`                                                                                                                                           |
| `mariadb/install.sh`                                   | `database.tenant.v1` (the control-plane instance is this application's own database — it never gets declared as a tenant-facing `NodeCapability` at all) |
| `cron/install.sh`                                      | `scheduler.account-cron.v1`                                                                                                                              |
| `mail/install.sh`                                      | `mail.smtp-imap.v1`                                                                                                                                      |
| `backups/install.sh`                                   | `backup.encrypted-artifacts.v1`                                                                                                                          |
| `php-fpm/install.sh`                                   | `web.php-fpm.v1`                                                                                                                                         |
| `adminer/install.sh`                                   | `tools.adminer.v1`                                                                                                                                       |
| `webmail/install.sh`                                   | `mail.webmail.v1`                                                                                                                                        |
| (nginx/apache + mariadb already installed)             | `metrics.usage.v1`, once you're ready to start collecting usage                                                                                          |

A capability's status only shows **Running** once the agent has actually reported it back to the control plane through a real heartbeat (Admin Guide, Chapter 5), declaring it here is necessary but not sufficient by itself; the agent's own confirmation is what actually flips it. After a `--prune` or `--remove` run on the node, the reverse applies: reset the capability back to Not installed in the admin app yourself (an uninstall started from the panel does this for you).

---

## Chapter 9: Verifying and re-running

- Every installer writes structured JSON output and a log at `/var/log/lesta/install/<run-id>.jsonl`. Secrets (tokens, credentials, private keys) are redacted before either ever gets written.
- All are safe to re-run: a rerun performs preflight again, repairs only LESta-owned state, and never touches or overwrites a file it doesn't own. Re-running is how you pick up an update, not a separate "upgrade" command.
- **Upgrading the agent.** Two ways. From the panel (agent 1.0.101 or later, on a node that pins a release key): the node's page, **Agent upgrade**, for a release signed with the offline release key and confirmed with your passkey (Admin Guide, Chapter 5). Or from the node: update the checkout (`git pull` in the directory the installer came from, or fetch `.install` again, Chapter 2) and re-run the agent installer; it compares the binary's checksum with the manifest, backs the running binary up as `lesta-agent.previous`, installs the new one and rolls back if the self-test fails. The installer is also the only way to move a node that runs agent 1.0.100 or older, and it re-pins the release keys from the checkout on every run. `/var/lib/lesta/agent/bin/lesta-agent version` prints the installed version.
- **Mail and system logins.** Dovecot's own default configuration also lets local system users log in over IMAP with their system password. The mail installer switches that off: it comments out the `!include auth-system.conf.ext` line in `/etc/dovecot/conf.d/10-auth.conf` (the original is kept beside it as `10-auth.conf.lesta-orig`), and fails its health check if `doveconf -n` still shows a PAM passdb. Only the mailboxes LESta created can log in. If a Dovecot package upgrade writes that file back, re-running the mail installer puts it right again.
- Exit codes are consistent across every installer, including `install-selected.sh`: `0` success, `10` invalid invocation, `11` unsupported platform, `12` a preflight conflict (like the missing include line above, or a `--prune` missing `--confirm-data-loss`), `13` a checksum/signature failure, `20` a mutation failure, `21` a health-check failure, `22` a rollback failure, `30` an interrupted run needing another pass.

---

## Chapter 10: Fixed since this guide was first written

1. ~~`mail/README.md` and `backups/README.md` were out of date~~ — **fixed.** Mail's own README now describes it as the real, shipped capability it is (Exim/Dovecot, DKIM, real ClamAV/SpamAssassin scanning, quotas, password rotation), documents `--mail-hostname`/`--offline-bundle`/`--prepare-config`, and is honest about what its own health check does and doesn't prove. Backups' own README no longer claims object storage — the real, shipped implementation is local-disk-only at `/var/lib/lesta/backups`, a deliberate, disclosed scoping decision — and documents its own (much smaller) flag set.
2. ~~No documented way to get the installer files onto a fresh server, and cloning the whole application was the only option~~ — **fixed.** See Chapter 2: `install.sh`, at the repository root, fetches only `.install/` and the one prebuilt agent binary via a real git partial clone plus sparse-checkout, never the full application source.
3. ~~`statistics`, `node-health`, `firewall`, and `acme` had manifests but no standalone `install.sh`, with nothing saying so~~ — **fixed.** Each of the four now has its own "No standalone installer" section explaining exactly where its real bootstrap happens instead (embedded in another installer, a Laravel-side job, or nothing to install at all).
