# Changelog

Notable changes for people who run LESta. The agent version is the one `lesta-agent version` prints. Older history is in the git log.

## Unreleased (security scan of 2026-12-23)

Fixes from the security scan of 2026-12-23 (findings `F1` to `F81`).

### Upgrading

1. On the panel host, run `sudo .install/scripts/install-panel-user.sh --apply --nginx-vhost <the panel's nginx server file>` again (F4). The panel's PHP pool now listens on `/run/lesta-panel/php.sock`; the script points the nginx file at it and restarts Apache without that folder. Without `--nginx-vhost`, change the file's `fastcgi_pass` by hand, as the script prints.
2. A web domain renamed before this release kept the certificate record of its old name (F1). Review mail domains verified without a TXT record whose web domain was renamed, and delete those you do not trust.

### Security

- **A renamed web domain no longer proves control of its new name (scan F1, F2, F3, F44).** Renaming a web domain kept the record of the certificate issued for its old name. A tenant could rename a domain they own to one they do not (`gmail.com`), add it as a mail domain, have it verified without a TXT record, and receive the mail other sites on the node sent there; nginx would also have been pointed at whatever certificate files existed under the new name. A rename now clears the certificate, and a new order for the new name starts when the change is applied. An order under way for the old name ends instead of certifying the new one.
- **Apache can no longer reach the panel's PHP pool (scan F4).** A rewrite rule in a tenant's `.htaccess` (`[P,NE]`) can make Apache proxy to any PHP socket the web server user opens, with a script name and FastCGI parameters of the tenant's choosing; in the panel's pool those parameters override `.env` (`APP_KEY`, the session driver), which is enough to forge an administrator's session. The pool's socket is now in a folder Apache runs without (a systemd drop-in, `InaccessiblePaths`); nginx, which serves the panel, still reaches it. Such a rule can still reach another site's pool, where that pool's `open_basedir` keeps it to that site's own files.

## Unreleased (agent 1.0.105 rebuilt, 2026-12-22)

Fixes from the security audit of 2026-12-17.

### Upgrading

1. Update the panel as usual, and run `php artisan migrate`. Before that, check that `.env` sets `DB_CONNECTION=mariadb` and `PROVISIONING_DRIVER=daemon`: the panel now refuses to start in production without them (RF-6, RF-7). Page history encryption (A-52) needs HTTPS; on a panel served over plain HTTP set `INERTIA_ENCRYPT_HISTORY=false`. Once a queue worker also runs `--queue=default,webhooks`, set `WEBHOOK_QUEUE=webhooks` (A-17).
2. On every node, run the installer of each service the node has, as in step 2 of 1.0.105. The firewall, cron and webmail changes are in the installers.
3. Run `php artisan lesta:nodes:resync-web-domains --node <node>` for each web node, so every account's domains folder is closed (A-02) at once rather than at its next change.
4. After the nodes run this agent, run `php artisan lesta:nodes:resync-databases`, so every database's users get the narrower grants (A-32) at once.
5. On an nginx node, run `nginx/install.sh --prepare-config --yes` (it comments out Ubuntu's stock `ssl_protocols TLSv1 TLSv1.1 …` line, and on Ubuntu 26.04 its stock `server_tokens build;`) and then `--apply` again, so the TLS floor (A-48) applies. Rerun the apache and mail installers for theirs.
6. `sudo ./install-cp.sh` on a checkout that root owns now stops (A-46): give the checkout to your deploy user, or pass `--build-user <user>`.
7. If the panel's mail goes to this host's Exim, set `MAIL_MAILER=sendmail` and `MAIL_SENDMAIL_PATH="/usr/sbin/sendmail -bs -i"` in `.env` (A-47).
8. Run `install-signer.sh --apply` on the panel host: the signer is rebuilt (A-12). The next agent-daemon install rewrites the applier units; only a comment changes (RF-10), and `check-applier-units.sh` reports them as different until then.

### Security

- **Tenants can no longer read each other's websites (audit A-02).** Every site's files were readable by every local user. A tenant's cron job could read another tenant's `wp-config.php` or `.env` and take over its database. Each account's `domains` folder is now owned by root with mode 0750, and an access list lets in only the account itself (its PHP, SFTP and cron) and the web server, which may pass through but not list it. The node's file system must support access lists (ext4 and XFS do by default).
- **The cron installer no longer changes file modes inside tenant folders (audit A-03).** On every run it set mode 0644 on the files in each account's cron log folder, by name, as root. A tenant could swap a log file for a link to a root-only file, such as the tenant database administrator's password file, and have it made readable. That step is removed. The webmail installer no longer works inside Roundcube's `temp` and `logs` folders, which the webmail user writes.
- **Apache's backend port is closed to tenants (audit A-14).** On a node with nginx in front of Apache, Apache listens on `127.0.0.1:8080` without the protected folders, IP rules and WAF, which live in nginx. A tenant's script could ask it directly. The firewall now lets only root and the web server user connect to that port.
- **Firewall baseline (audit A-36).** Tenants can no longer send mail directly to other servers on port 25; their mail goes through Exim, which with root and the panel user may still connect out on that port. SSH is open on the port sshd really uses, as well as on 22. More than 30 new SSH connections a minute from one address are dropped. If the rule set fails to load at boot, a minimal one (SSH only) is loaded and the firewall unit is shown as failed, where before the node ran with no rules.
- **A busy node takes its changes in time (audit A-04).** A node was handed at most 10 changes a minute, and every change must reach it within 5 minutes, so a resync after a restore (a few hundred changes) or one tenant scripting the API made other tenants' changes fail. A node is now handed 25 at a time (`PROVISIONING_HEARTBEAT_BATCH_SIZE`) and, while more are waiting, asked back after 10 seconds instead of a minute. Changes past their deadline or waiting for a passkey no longer take places in the batch.
- **Signing in as a customer opens only the customer's hosting (audit A-06).** An administrator signed in as a customer was kept from a fixed list of pages, and the list missed some: setting a new mailbox or database password (shown on screen), mail forwarding, the file manager, the backup storage and copies, and removing members. While signed in as a customer, only the hosting pages (sites, DNS, mail, databases, cron, IP rules, making and restoring backups) are open now, without those actions. Anything else is refused, including pages added later.
- **A mailbox can no longer send as another tenant's domain (audit A-08).** A mailbox that signed in to send mail could use any sender address, and the node signed the message with the DKIM key of the sender's domain, so it passed as genuine mail from that domain. The sender address must now be in the signed-in mailbox's own domain; to send as another domain of the same account, use a mailbox of that domain.
- **Only Exim delivers into mailboxes (audit A-34).** Dovecot's delivery socket could be written by any local user, so a tenant could put mail into any mailbox past Exim's checks and scanners. It now belongs to Exim's user, mode 0600.
- **Root no longer writes through names the agent's own user controls (audit A-09).** `/etc/lesta/agent` was handed to the unprivileged `lesta-agent` user on every agent-daemon installer run, while root wrote files there under fixed temporary names. It stays root's (group `lesta`, 0750), and the agent writes every file through a new temporary file with a random name.
- **A tenant's files cannot hang or mislead the backup and the file manager (audit A-10, A-11).** Where root or the file manager read or write a file in a folder a tenant controls, a file swapped at the last moment for a link or a named pipe was followed, or blocked the backup or the file manager. Such files are now opened without following links and without waiting, checked to be ordinary files, and read only up to the size limit; a pipe left where a restore writes a file is replaced.
- **Websites no longer serve dotfiles (audit A-37).** Files and folders whose names start with a dot, such as `.git`, `.env` and `.htpasswd`, are refused by nginx and Apache; `.well-known/` is still served. Existing sites get it with the resync in step 3.
- **The identity and tenant appliers have no IP network (audit A-35).** The root processes that manage accounts, cron, the file manager and usage figures use local sockets only; they can no longer open a network connection.
- **Adminer and webmail cannot run programs through `passthru` (audit A-51)**, like the other ways to run a program, which were already off.
- **The node waits as long as the applier works (audit A-38).** For the default and identity appliers the agent gave up after one minute, while they may work for ten; an operation over a minute lost its result.
- **A cron time with a sign is refused (audit A-61).** A field such as `+5` was accepted, and cron then ignored the account's whole cron file.
- **One cron job no longer stops the run history of the whole node (audit A-19).** A job that printed a lot was stored as 65,553 bytes, over the column's 65,535, and a job that printed nothing was refused as missing output. Either one failed the node's whole report, again every minute, so no job on the node got new history. The panel now stores up to 64 KiB per run, cut on a character boundary, and accepts empty output; the agent keeps its note inside that limit. Run `php artisan migrate`.
- **A database user reaches only its own database (audit A-32).** MariaDB reads `_` in a database grant as "any character", so the user of `lesta_5_a_b` could also use, and create, `lesta_5_axb`, which the panel did not know of. Grants now escape it, and every update of a database grants its users again; step 4 sends each database one.
- **Two databases of one account can no longer share a database user (audit A-33).** A database's users are named after it (`shop`, `shop_ro`, `shop_report`), so a database named `shop_ro` or `shop_report` took over a user of `shop`, and deleting either dropped it. The panel now refuses such a database name, and a user name that makes the name of another of the account's databases.
- **A tenant cannot write or hide another tenant's cron history (audit A-39).** The node named each run after the log file's name, which the tenant chooses; with another account's job id a tenant could add runs to that job's history. The node now says which account's folder held the log, and the panel skips an entry whose account does not own the job.
- **A suspension of one resource holds (audit A-07).** When the provider or reseller suspended one site, zone, mail domain, database or cron job, the account owner could delete it and add it again, unsuspended. An owner can now delete a suspended resource only if they could lift the suspension, and cannot give another cron job the command of one held back that way.
- **Tenant text cannot blank a page (audit A-29).** A cron command or a member name containing `<!--<script>` made the browser read the rest of the page data as a comment, so every page showing it, including admin pages, came up empty. The page data now escapes `<`, `>` and `&`.
- **The file manager no longer damages files it cannot show (audit A-30).** Every file opened in the text editor; bytes that were not UTF-8 (a picture, a Latin-1 PHP file) were replaced, and saving wrote the damaged copy back. A file that is not UTF-8 text, holds a NUL byte or is over 1 MB is no longer opened for editing; a byte order mark is kept.
- **A broken file on the node is named, not blamed on the next change (audit A-16).** nginx, Apache, PHP-FPM, BIND and SSH check every change together with all live configuration, so one live file that went bad (a pool whose user is gone, a site whose certificate was removed) refused every later change of that service for every tenant, each reported as that change's own error. When the live configuration fails the check without the change too, the error now says so (`*_live_config_invalid`) and names the file to repair or remove.
- **A database deadlock no longer loses an applied change (RF-9).** When storing a node's result hit a deadlock, the database had already undone the whole step, but the panel carried on and acknowledged the result, so the change later showed as failed although the node had applied it. The result is now not acknowledged and the node sends it again. A follow-up step that fails has its own writes undone and the others still run.
- **Account users get their own numbers (audit A-15).** Each account's Linux user was a system user numbered from 101-999, shared with packaged services, so a node held about 900 accounts, and a number freed by a deleted account went to the next new one, which then owned the files the old account left. A new account's user and group are now numbered 200000 plus the account id, never reused. Existing users keep their numbers.
- **The audit log resists a stolen database password (audit A-20).** Its hash chain used plain SHA-256 and kept everything in the database, so anyone with the database password could change an event and recompute every hash after it, or date events back so the nightly clean-up erased them; nothing checked the chain unless an administrator ran it. New events are signed with a key kept outside the database (`AUDIT_CHAIN_KEY`, or one derived from `APP_KEY`; older `APP_PREVIOUS_KEYS` still verify) and also cover their time and account. The clean-up only removes events that verify and records where the log now starts. `audit:verify-chain` runs every night, logs a critical error when the chain is broken, and writes the verified head to the panel log as a checkpoint outside the database. Events written before this version keep their plain hashes.
- **A node's clock set back cannot run an old operation again (RF-4).** A node forgets an operation's id once it has expired; with the clock set back, a captured operation (a file manager change, for example) looked valid again. The node now keeps the latest time it has seen and refuses anything expired by then. If a node's clock was once far ahead and every operation is now refused as expired, the error names the file to remove. A stored result now answers only the request it was recorded for, not another one that reuses its key.
- **Root no longer writes by name where others can (RF-5).** The mail capability staged each Sieve script under a fixed name in a folder the mail user can write, and the web server's log files were created and given their owner by name; a link left at that name would have been followed as root. Both now work through a newly created file or the opened file. The root helper that writes cron files accepts only a line the cron capability renders, for an account's user.
- **Smaller robustness fixes (audit A-55).** A node sending a stream of bad results writes at most 20 audit events an hour; the rest go to the panel log. A finished backup whose report has a field of the wrong type is still recorded as finished, without that field, where it stayed "running". The audit log's action filter has an index.
- **Account backups cover only the account's own databases (audit A-12).** The node accepted any database name in a per-account backup, import, download, copy or restore, so a signed request for one account could back up or overwrite `mysql` or another customer's database. The node and the signer now accept only `lesta_<id>_<label>` databases whose id is the account's own. Mail domains are still checked for shape only: the node keeps no record of which account owns a mail domain.
- **Imported backups can no longer flood a node (audit A-13).** An imported or restored account archive had no limit on its number of entries and trusted the sizes it claimed, and could put Dovecot's own index files into mailboxes. Imports and restores now stop after 1,000,000 entries, count the bytes really written against a 20 GiB budget, stop when the operation is cancelled or times out, and refuse (import) or skip (restore) Dovecot index files, which a backup never holds.
- **Backup downloads and imports talk only to the panel (audit A-31).** The node sent a decrypted backup to whatever https address an operation named and fetched imports from any host. It now uses only the host and port of the control plane it enrolled with, and refuses any other address before connecting. The panel's `APP_URL` must therefore use the same host and port as the enrollment URL.
- **The stock PHP pool kept for an operator site has an open_basedir (C-02).** Where a web server file still passes PHP to php-fpm's stock `www` pool (the panel on a single-node install before `install-panel-user.sh`), a tenant's `.htaccess` on an Apache node could hand that pool PHP running as www-data with no `open_basedir`. The php-fpm installer now limits it to the folders those files serve plus a temp folder of its own (`pool.d/zz-lesta-www.conf`), refuses to finish on an Apache node when it cannot tell those folders, and checks that every pool www-data can reach sets `open_basedir`.
- **install-cp.sh keeps the database password off the screen and package scripts off root (audit A-46).** The password is read without echo and never shown as a default. Run as root, composer, npm and artisan run as the checkout's owner (or `--build-user`). `.env` values with spaces, `#`, `$` or quotes are quoted so the panel reads them whole.
- **Password resets and address confirmations reach the local mail server (audit A-47).** `.env.production.example` sent mail over SMTP to 127.0.0.1:25, which LESta's Exim refuses as relaying; it now uses `MAIL_MAILER=sendmail`.
- **TLS 1.2 and 1.3 only, and no version banners (audit A-48).** nginx (`conf.d/lesta-hardening.conf`), Apache (`zz-lesta-hardening`), Exim (`tls_require_ciphers`, a greeting without the version) and Dovecot (`ssl_min_protocol`) each get a LESta-owned setting. A TLS 1.2 floor on port 25 can keep very old sending servers from using STARTTLS.
- **Removing a service removes what it added (audit A-49).** Removing mail stops and purges the ClamAV and spamd it installed; removing nginx removes its WAF files and the protected folders' password hashes; the default applier unit goes with the last service that uses it.
- **Enrollment tokens stay out of the process list (audit A-63).** The agent-daemon installer reads the token from `LESTA_ENROLLMENT_TOKEN` or `--enrollment-token-file`; `--enrollment-token` still works but warns. CI also runs ShellCheck on `install-panel-user.sh` and `check-applier-units.sh`, and Dependabot watches composer, npm and Go modules.
- **The applier sandbox comment says what the sandbox gives (RF-10).** It stops an instance from rewriting units, sudo rules or the agent binary, not from writing configuration that a root-run service acts on.
- **Webhooks have their own queue and a limit (audit A-17).** An account can have at most 10 webhooks, and so can the platform-wide set (`WEBHOOKS_PER_ACCOUNT`). Deliveries wait at most 5 seconds for an answer. With `WEBHOOK_QUEUE=webhooks` and a worker on that queue, slow receivers no longer hold up operations; until then deliveries stay on the default queue.
- **The monthly usage rollup no longer loads everything into memory (audit A-21).** `metrics:rollup` adds up each month in the database and skips months already rolled up; a new index makes it and `metrics:prune` fast. The 90 days of raw readings can be set with `RETENTION_USAGE_SNAPSHOTS_DAYS`.
- **Sign-in is harder to probe (audit A-24).** One client address can try 20 sign-ins a minute, whatever addresses it types. An address with no login is answered as slowly as a wrong password, and the attempt is logged with the client address.
- **A password change revokes API tokens (audit A-25).** Changing a password revokes all of the user's API tokens, as a reset already did. Administrators past their grace period without two-factor authentication get `401 two-factor-required` from the API until they turn it on.
- **Node admins must use two-factor authentication (audit A-26).** Users with admin rights on a node have the same rule as platform administrators; existing ones get the usual grace period from the day of the upgrade.
- **Deleting a login allows six password tries a minute (audit A-27).**
- **"Remember me" is off for staff signing in with a passkey (audit A-28).**
- **More changes are in the audit log (audit A-40).** Saving or removing an account's backup storage (never the keys), changing the backup schedule, changing a package limit, and a node completing enrollment.
- **Admin views of customer resources are audited (audit A-41).** Opening a customer resource's page is recorded, and a cron job shows its program but not its arguments, which can hold tokens.
- **Node admins no longer see other people's details (audit A-42).** Only users who may manage nodes see the other node admins and the customer names of leftover system users on the node page.
- **Expired cache rows are removed (audit A-43).** An hourly task, `cache:prune-expired`, deletes expired rows from the database cache, where rate limit counters piled up.
- **A failed certificate is retried on time (audit A-44).** The six-hour wait after a failed Let's Encrypt order has its own column, so editing the domain no longer restarts it.
- **Rate limits no longer share one counter (audit A-50).** Each limited page has its own count: a large backup upload no longer blocks a password change, nor a node's backup upload its agent download.
- **The back button after sign-out shows nothing (audit A-52).** Page data in the browser history is encrypted, and signing out clears it.
- **A stopped queue worker no longer piles up copies of one operation (audit A-54).** While no worker runs, a waiting operation is queued again at most every ten minutes, and the backstop goes through every overdue operation in one run.
- **Old personal data and node records are removed (audit A-56).** Invitations and API tokens go 30 days after they expire; usage collections, service actions and agent upgrades 90 days after they finished, with their operations (`RETENTION_INVITATIONS_DAYS`, `RETENTION_API_TOKENS_DAYS`, `RETENTION_NODE_ACTIONS_DAYS`).
- **Search engines are asked not to index the panel (audit A-58).** `robots.txt` disallows everything, and every page sends `X-Robots-Tag: noindex, nofollow`.
- **New ways to create logins must mark the address verified (RF-1).** The panel does not ask users to confirm their e-mail address, so every way of creating a login marks it confirmed; a test names those places.
- **Production refuses unsafe settings (RF-6, RF-7).** The panel will not start in production on SQLite or with `PROVISIONING_DRIVER=fake`.
- **Node secrets stay out of any output (RF-8).** A node's credential and enrollment token hashes are hidden when a node is turned into page or API data.
- **Opening SSH always needs a passkey (audit A-05).** A request whose payload named `open` twice in different letter case (`{"open":true,"Open":false}`) was read as closing, so the signer signed it without a passkey, and the node read it as opening. JSON with a repeated key, or two keys that differ only in case, is now refused by the signer and by the node, and such a key counts as opening. The signer is rebuilt: run `install-signer.sh --apply` on the panel host.

## Agent 1.0.105 (2026-12-15)

The agent's structure, from the December 2026 security audit.

### Upgrading

1. Update the panel from git as usual (`composer install --no-dev`, `npm ci`, `npm run build`, `php artisan optimize:clear`, restart the queue workers) and run `install-signer.sh --apply` (the signer is rebuilt). No migration. The scheduler's crontab line must be in place: the dashboard now says so when it is not.
2. On every node, as root from an updated checkout, run the installer of each service the node has and the agent-daemon installer, for example `./.install/scripts/install-selected.sh --apply --yes --web-server nginx --services nginx,php-fpm,bind9,mail,mariadb,cron,backups` and then `./.install/services/agent-daemon/install.sh --apply --yes --node-uuid <uuid> --control-plane-url <url>`. This is needed once: it writes the new sandbox into every applier unit and starts the new service helper.
3. Run `sudo .install/scripts/check-applier-units.sh` on the node. It must say that every unit matches. A unit that still differs belongs to a service whose installer has not been run again.

An upgrade started from the panel installs agent 1.0.105 and works, but it does not rewrite the units: such a node keeps the old sandbox until step 2 is done.

### Security

- **A sandboxed applier can no longer reach systemd.** The applier instances run as root in a sandbox. Until now they could still talk to systemd over the system bus, and root that can do that can start a process with no sandbox at all. The bus and systemd's own sockets are now hidden from the default, identity, tenant and backup instances. When a capability has to reload or restart a service, it asks a new small unit, `lesta-service-helper.service`, which accepts start, stop, restart, reload and a state query for a fixed list of services (nginx, apache2, named, mariadb@tenant, cron, exim4, dovecot, the PHP-FPM versions; for ssh only reload) and nothing else. The helper writes nothing, holds no Linux capability and has no network.
- **The applier identifies its caller by a process handle, not a process number.** The check that keeps one applier instance from calling another now holds the caller through a pidfd from the socket, so a process number that is reused cannot be mistaken for the caller. Without that kernel support (Linux older than 6.5) the call is refused.
- **Archive extraction is in one package with a fuzz test.** What unpacks a tenant's backup as root (`agent/internal/safepath`) is now shared by the account restore and the whole-node mail restore: every path goes through a directory handle the kernel will not let it leave, and no link on the way is followed.
- **Bounded reads.** Replies from the panel and input to the root helpers are read up to a fixed size.
- **An account's SFTP key and SFTP settings can be changed again.** Since 1.0.102 the identity applier kept all of `/etc/ssh` read-only, and with it the folder that holds each account's SFTP block (`/etc/ssh/sshd_config.d/lesta.d`). Setting up an account on a node and changing its SSH key failed on the node with "read-only file system". That one folder is writable again; the rest of `/etc/ssh` stays read-only. The agent-daemon installer applies it (step 2 above).
- **A website on Apache works on a node that runs nginx in front of Apache.** With `--web-server both` Apache listens on `127.0.0.1:8080` alone, but the agent bound each site to the node's public address and checked it there. The check never connected, the operation ran until the node gave up after a minute, and no request reached the site. In that profile the agent now binds and checks sites on `127.0.0.1`. Sites created before need one change saved (or an `update` of `web.apache.v1`) to be rendered again.
- **The file manager refuses a path outside the site on the form.** A path with `..`, a leading slash or a null byte was sent to the node, which refused it. The panel now refuses it first, on listing, upload, rename and delete.
- **A suspension from above is not lifted from below.** The owner of an account that its provider suspended could lift the suspension of a single mailbox or DNS record. Both now follow the rule every other resource has: a suspension is lifted at its own level or above.
- **No SFTP key while signed in as a customer.** An administrator signed in as a customer could set the SFTP key of the customer's site. It is refused like the other actions that open the customer's data.
- **Certificate keys are no longer copied into a file every local user can read (audit A-01).** For each certificate it installed, the agent kept a history entry under `/var/lib/lesta/acme/domains` that held the whole request, private key included, in a file with mode 0644. A tenant's cron job could read every certificate key on its node. The history now records the kind, the domain or token and a hash of the certificate, never the key or the challenge's key authorization. The agent's history folders for every service are now 0700 and their files 0600, except for DNS and Apache, whose services read files there. The first change the agent makes for a service after the upgrade closes that service's whole history folder, older entries included; until then the old entries stay readable, so make one change (for example renew a certificate) soon after upgrading. On a node where tenants had cron or SFTP before this, request the certificates again (save each domain with Let's Encrypt on), because their keys may have been read.
- **The audit log does not tell which account ids exist.** Filtering on another account answered 403 and on a missing one 404; both answer 404.

### Structure

- **One list of capabilities.** Which applier instance runs a capability, whether it is long-running, its deadline and whether it uses the fast lane are in `agent/internal/registry`, written out as `docs/protocol/capabilities.json` (`lesta-agent capabilities`). Tests on both sides fail when the agent and the panel disagree, which is how the backups once failed.
- **An agent binary that cannot install its rollback timer is rolled back by the installer.** When an installer run swapped in a new agent binary and that binary failed at `rollback-units`, the run stopped with the new binary in place. It now restores the previous binary, like a failed self-test does, and the message says so. A first install, with no previous binary, fails as before.

### Operations

- **Removing Adminer or webmail no longer stops PHP on Ubuntu 26.04.** The removal looked for the tool's PHP pool under PHP 8.3 only, so on a node with PHP 8.5 the pool file stayed behind without its socket folder, and PHP-FPM failed at its next restart: every PHP site on the node was down until the file was removed by hand. The removal now deletes the pool under every PHP version. If you removed Adminer or webmail from a 26.04 node before this, check for `/etc/php/8.5/fpm/pool.d/lesta-adminer.conf` or `lesta-webmail.conf` and delete it, then restart `php8.5-fpm`.
- **A removal takes the last path a service owns too.** The last entry of a service's owned paths was skipped: Adminer's and webmail's `tmpfiles.d` rule, the backup service's applier drop-ins (which carry its extra privileges), and the `acme` and `statistics` folders stayed after a removal. No agent release is needed; nodes get the fix with the checkout.
- **A certificate order holds no queue worker while it waits (audit H-06).** The order used to wait inside the job for the node and for the certificate authority, up to seven minutes, and on a panel with one worker every other change waited with it. Each run now does one step and puts the job back in the queue; it looks again every two or three seconds. Where the order stands is kept encrypted on the domain (new column `acme_order_state`, run `php artisan migrate`). The time limits are the same (`ACME_OPERATION_TIMEOUT`, `ACME_CHALLENGE_TIMEOUT`, `ACME_ORDER_TIMEOUT`), and a job the queue gives up now removes its challenge. A second worker for orders (`ACME_QUEUE=slow`) is still supported, no longer needed for this.
- **One certificate order a domain, even when its job waits for hours (audit A-18).** The lock that keeps a domain to one certificate job ran out after an hour, while a job waiting for room in the hourly issuance budget lives for six, so a save in between could start a second order for the same domain. The lock now lasts as long as the job, and two runs never move one order at once. A certificate that is not for the key the order made is never installed, the order is saved before its challenge is sent to the node, and the install is waited for until its operation's deadline (five minutes), not sixty seconds.
- **Removing the backup service stops its applier.** The service's own applier (`lesta-applier-backup`) kept running without a unit file after a removal, until the next restart of the node. The removal now stops and disables it first. No agent release is needed; nodes get it with the next update of their checkout.
- **`install-cp.sh` works on a new host again.** It built the frontend before it made `APP_KEY`, and the build starts the application: a first install stopped at `npm run build failed`. The key is made first now. The steps it prints at the end name the operation signer as a step of its own (`install-signer.sh --apply`), since `/up` answers 500 until it runs.
- **Log files by day.** New panels log to one file a day and keep 14 (`LOG_STACK=daily`, `LOG_DAILY_DAYS`). `install-cp.sh` changes `LOG_STACK=single` to `daily`; on an existing panel change the line in `.env` yourself. To be told about errors, add a second channel: `LOG_STACK=daily,slack` with `LOG_SLACK_WEBHOOK_URL` and, if you want, `LOG_ALERT_LEVEL` (default `error`).
- **Panel status on the dashboard.** A provider admin sees whether the scheduler and each queue worker ran in the last five minutes, and how many jobs have failed.
- **`/up` checks something.** It answers 500 when the database does not answer or lesta-signer does not accept a connection on its socket. Point your monitoring at it.
- **A failed scheduled account backup is logged.** The customer still reads "backups are not available"; the reason is now in the log.
- **Backup storage must be on a public address.** The form for an account's own storage refuses an address that is private, reserved or does not resolve, as the node already did when connecting. If your nodes allow private storage (`/etc/lesta/backup-allow-private-storage`), set `BACKUP_STORAGE_ALLOWS_PRIVATE_ADDRESSES=true` on the panel. The node and the panel now also refuse the NAT64 and 6to4 ranges, in which a private IPv4 address can hide.
- **Webhooks go to port 443 only.** A webhook with another port is refused when it is saved, and one saved earlier stops being delivered: ask its owner to change the address. A receiver that cannot be reached is shown to the owner as "The receiver could not be reached"; the reason is in the panel's log.
- **Security headers on every response**, also the API's, `/up` and error pages. `Strict-Transport-Security` now says `includeSubDomains`: host names below the panel's own must be served over HTTPS too. The content security policy is sent in production even when a `public/hot` file was left behind.
- **A production `.env` template**, `.env.production.example`, which `install-cp.sh` copies for a new panel.
- **Lifetimes in config** (`config/lifetimes.php`): the enrollment token (30 minutes), signing in as a customer (60 minutes), a passkey challenge (2 minutes) and the webmail and database hand-off (60 seconds), each with an environment variable.
- **Ready for a second panel host, not there yet.** Every scheduled task runs on one server (`onOneServer`), and the panel's files go through one named disk (`PANEL_DISK`). The cache, the queue and the rate limits are still in the database.
- **A new site, zone, database, mailbox or cron job goes to a server where the service runs.** The panel chose the first server that has the service on its list, also one where the service was added and never installed or is down. The operation then waited on a server that could not carry it out. With real nodes the panel now picks a server whose agent reports the service as running. If none does, the form says that no server is available. Resources that already exist stay on their server.
- **Queue workers run sandboxed.** The worker units `install-cp.sh` prints have systemd hardening: a read-only file system except `storage` and `bootstrap/cache`, no new privileges, a private `/tmp`, no home folders. An existing panel gets it by adding the block to its two units (admin guide, "Queue workers and certificate orders").
- **A site's page changes nothing when it is opened.** Opening a website's settings page created the account's login on the node when it was missing. The page now only reads; the login is created when the SFTP key is saved or the site is next changed.

### Validation and clean-up

- **The forms refuse what the node would refuse.** Cron schedule fields are checked against their ranges, a cron command may not contain a line break, a website's template must be one the node has, a website takes at most 100 aliases, a mailbox quota at most 1 TiB, an SSH key's comment is one printable line, and a node's host name must be a host name. Before, such a value was saved and the operation failed on the node.
- **A forward or catch-all address is one plain address.** Letters, digits and `. _ % + -` before the `@`, on the panel and on the node. Before upgrading the nodes, look for a mailbox that forwards to anything else (a comma-separated list, for example): changes to its mail domain fail on agent 1.0.105 until the address is corrected.
- **Patterns end at the end of the value.** 45 patterns in the panel ended in `$`, which also matches before a trailing line break; they now end in `\z`.
- **A backup download is a POST.** The one-time download of a node backup removed the prepared copy on a GET request, which a browser may make on its own. The Download button now posts a form.
- **Smaller page files.** The node page, the account backups page and the website settings page are split into components (`resources/js/components/node-*.tsx`, `account-backup-*.tsx`, `domain-*.tsx`); nothing in them changed. The unused `PermissionPolicy` is removed.
- **Dead code and packages removed.** `IdempotencyService`, `CreateNewUser` (registration is off) and five unused interface components are gone, with the packages only they used (`@radix-ui/react-collapsible`, `-toggle`, `-toggle-group`, `-navigation-menu`, `concurrently`). Build tools and Playwright are now `devDependencies`: keep installing with `npm ci` before `npm run build`, not `npm ci --omit=dev`.

## Agent 1.0.104 (2026-12-15)

The rest of the December 2026 security audit, package by package.

### Upgrading

1. Update the panel from git as usual (`composer install --no-dev`, `npm ci`, `npm run build`, `php artisan optimize:clear`).
2. Give the panel its own user and PHP pool, once, as root from the panel's checkout: `sudo .install/scripts/install-panel-user.sh --apply --nginx-vhost <the panel's nginx server file>`. It creates the user `lesta-panel`, gives it `.env` and `storage/`, writes the pool on `/run/php/lesta-panel.sock`, points the nginx file at it, moves the queue worker and the scheduler's crontab line to the new user, runs `install-signer.sh` again and disables the PHP version's stock `www` pool when nothing uses it. Without `--nginx-vhost` it prints the `fastcgi_pass` line to change by hand. Take a snapshot or an escrow file first.
3. From now on run artisan as the new user: `sudo -u lesta-panel php artisan ...`.
4. `install-signer.sh --apply` installs the new signer (it is run by step 2; run it yourself if you skip step 2).
5. Run the migrations: `sudo -u lesta-panel php artisan migrate --force` (invitations, pending email addresses, the two-factor grace date, mail domain verification, four indexes). Mail domains that exist already stay on and are marked verified; look through them once. The migration that encrypts read-back data re-writes every operation row that has data; on a large panel it takes a while.
6. Tell your staff: two-factor authentication becomes mandatory for platform users 7 days after the migration (`AUTH_STAFF_TWO_FACTOR_GRACE_DAYS`).
7. The panel host needs outbound HTTPS to the resolver in `DOMAIN_VERIFICATION_RESOLVER` (Cloudflare's DNS over HTTPS by default), to check mail domains' TXT records.
8. Optional, recommended: give certificate orders their own queue worker. Create `lesta-queue-slow.service` (a copy of `lesta-queue-worker.service` with `queue:work --queue=slow --sleep=5 --timeout=600`), start it, then set `ACME_QUEUE=slow`. The admin guide has the steps. Without it everything works as before.
9. Run the agent-daemon installer on every node for the new agent build (the version stays 1.0.104 through this audit work; the binary changes).

### Security

- The panel no longer shares the web server's user. `.env` (with `APP_KEY` and the database password) and `storage/` belong to `lesta-panel` alone, and the panel's PHP pool runs only files inside the checkout, with its own temp folder. This closes what 1.0.103 left open on a host where Apache serves customer sites: a customer's rewrite rule that reaches the panel's pool can no longer run the customer's own file there, and `www-data` cannot read the panel's secrets
- A node admin with a grant on one node saw every node when searching the node list. The search is now inside the grant filter
- The signer never signs an operation to be valid past its deadline, and refuses one whose deadline has passed (`deadline_passed`). Before, a node could start an operation up to five minutes after the panel had failed it
- A rerun of the agent-daemon installer without a token refuses another `--node-uuid` or `--control-plane-url` than the node enrolled with. Before, it rewrote both, and the node then sent its credential to the new address
- "Forgot password" answers the same for an unknown address as for a known one
- The private disk no longer has a file-serving route (`serve` off); nothing used it
- Models that decrypt a secret hide it from serialization (mail and database passwords, backup key, ACME account key, signed hand-out)
- `WebDomain::resolveDnsZone()` only finds a zone of the domain's own account

### Sign-in and permissions

- **Invitations.** Inviting someone to an account no longer adds them at once or creates a login. It mails a link that works once, for 7 days; the person joins when they accept it, signed in with that address or by choosing a password. Open invitations are listed and can be withdrawn. The answer is the same for every address. A member can leave an account. 20 invitations an hour per user
- **Two-factor authentication is mandatory for platform users**, after a grace period of 7 days. "Remember me" is not honoured for them. The security page lists sessions and can sign out the others
- A new email address takes effect only when the link mailed to it is opened; until then the old one stays. Before, the change was immediate and could park a login on someone else's address. The route is limited to 6 a minute
- A role editor can grant only permissions they hold, and cannot edit a role they hold. Before, `roles.update` alone was every permission
- A node admin grant no longer allows issuing an enrollment token, changing the node's hostname or lifting a suspension. The first of these let a grant holder receive every customer password sent to the node
- Only an account owner reads a site's files. A plain member could open `wp-config.php` through the file manager
- While signed in as a customer, staff can no longer invite members, open webmail or Adminer, download backups or export personal data. An impersonation does not survive the administrator's own password change, and logging out ends it properly
- Deleting an account in the panel asks for its name and your password
- Limits: the two-factor challenge also has an hourly limit (20), sign-in also has a limit per address across clients (60 an hour), password confirmation is limited to 6 a minute and lasts 15 minutes (was 3 hours), the passkey limit is keyed on the client address
- A password reset removes the user's API tokens; a password change cancels a pending reset link

### Domain control

- **A new mail domain needs proof of control.** It waits, off on the node, until the TXT record its page shows (`_lesta-verify.<domain>`) is found through a public resolver; the scheduler looks every five minutes for 30 days and the page has a **Check now** button. No record is asked for when the account's website for the name, or a parent of it, holds a Let's Encrypt certificate. `php artisan mail:verify-domains --approve=<domain>` approves by hand. Before, any customer could add a domain nobody here held, such as a large mail provider's, and receive the mail other sites on the node sent to it. The API's mail domain has `verified` and `verification_record`
- Public suffixes (`co.uk`, `com.au` and others, `RESERVED_DOMAIN_NAMES`) cannot be added as a web domain, mail domain or DNS zone. Before, the account that added one blocked every name under it
- Requests that claim a domain name run one at a time, so two accounts cannot take the same name in two tables at the same moment
- The limits on redirects per domain, IP rules per account and mailing lists per domain lock the parent row, so parallel requests cannot pass them

### Audit log, privacy and retention

- **The audit log's hash chain no longer forks.** Each write locks a one-row chain head, so two changes at the same moment cannot take the same parent. `audit:verify-chain` also notices events cut off the end of the log
- **The audit log records where a change came from** (address and browser, for web and API requests; both are part of the row's hash) **and sign-in events**: sign-in, failed sign-in, lockout, sign-out, password change and reset, two-factor and passkey changes, email change, data export. Role events say which permissions were added and removed; membership events name the person and the role. Before, the columns existed and the privacy page said they were filled, but nothing set them
- **A mail to the user** when their password, address, two-factor setting or a passkey changes. An address change is mailed to the old address
- **Encrypted at rest:** what a node reads back (file contents opened in the file manager, web log lines) and passkey-confirmed signatures, which carry the signed payload. The migration re-writes existing rows
- **Retention** (`RETENTION_*`, see the admin guide): read-back data is cleared after 24 hours, operations after 90 days (the newest of a living resource stays), cron runs after 30 days, audit events after 2 years (the chain keeps an anchor and still verifies), hand-off tokens after 1 day, failed jobs after 30 days, expired reset tokens daily. Before, none of these was ever removed
- Deleting an account deletes the logins of members who have no other account. Deleting a login removes its sessions on every device. The data export adds sessions and the events about the login. The privacy page states the real retention times, from the configuration

### Queue and operations

- **Certificate orders can run on their own queue worker** (`ACME_QUEUE=slow` and a second unit, see step 8 above). On the one worker, a tenant with a few domains whose DNS pointed elsewhere delayed every change on the platform by minutes
- A domain has one certificate order at a time. An order with nothing to do (wrong mode, in its backoff, certificate not due) uses none of the hourly budget, an order over the budget waits in the queue, one account is limited to 5 orders an hour (`ACME_RATE_LIMIT_PER_ACCOUNT_PER_HOUR`), and the daily renewal starts with the certificates that expire soonest. Before, one tenant could use up the hour's budget and a job stopped by it vanished without a trace
- **Agent upgrades:** the daemon reports an upgrade's result at once, not after the rest of its batch (the agent restarts three seconds later, and a slow batch lost the result). The panel also probes an upgrade whose result never came once the node reports the new version, and marks the install applied when the probe confirms it. Before, such an upgrade was rolled back after five minutes for no visible reason
- A rollback check accepts only a confirmation written after its own upgrade started, an upgrade removes what an earlier one left, and a rollback that keeps failing is retried after 1, 5 and 15 minutes and then hourly, not every minute. These apply from the next upgrade on, since the check runs from the previous binary
- A passkey-confirmed restore or whole-node restore is not handed to a node that is still running another backup or restore. It waits, and asks for the passkey again if its signature runs out first. Before, it expired unseen in the node's queue and failed after 230 minutes
- An operation's result and everything that follows from it (the backup row, the DKIM record, the webhook event) are stored in one transaction, so a crash between them cannot leave an operation finished and its resource pending
- With real nodes, new resources are placed only on a node with a recent heartbeat

### Installers and the release chain

- **An installer run refuses to install an older agent over a newer one, and never removes a release key the node pins** (it adds the checkout's keys to them). An old checkout left on a node could undo a key rotation or put back an older agent. `--allow-downgrade` on `install-selected.sh` and the agent-daemon installer does both on purpose; removing a stolen release key from a node now needs it (admin guide, "A stolen release key")
- CI builds the agent with the exact Go version of the build host (1.27.1) and fails when the committed binary or its hash in the node-health manifest is not what the source builds. The build is the same on the build host, the CI image and a Mac
- What each root applier instance may write is listed in one file, `.install/lib/applier-sandbox.conf`, that the installers read. `.install/scripts/check-applier-units.sh` compares a node's units with it; CI runs it after installing
- `escrow-panel-secrets.sh`: the secrets go to OpenSSL through a pipe and are never written in the clear, the sealed file carries an HMAC and is refused when changed, a dropped session cleans up, and an export without the panel's `.env` fails. Files sealed before still open, with a warning. **Export a new escrow file**
- The agent-daemon installer removes the receipts folder from before 1.0.102 once every receipt in it is older than 30 days

### Performance and limits

- A page that polls while a change is applied (the dashboard, a domain's page) now runs the queries of the polled part only. Before, every 3-second poll also ran the sidebar, the permission checks and every other part of the page. The numbers are kept as test limits: 15 queries for a dashboard poll, 7 for a domain poll
- A heartbeat writes the node row once and its capabilities once (before: up to five writes of the node and one a capability). The node credential lookup has an index, and an idle file-manager poll no longer writes the cache table every two seconds
- The audit log shows Newer and Older without counting the whole table, so it no longer shows a total
- `nodes:ping` pings 20 nodes at a time
- **A signed-in user can make 240 changes a minute in the panel.** Reads are not counted and a route with its own limit keeps that one. Over the limit the panel answers 429 until the minute has passed
- The file manager and the log page stop asking the server about an operation after two minutes, or as soon as you leave the page. Before, they asked every 750 ms for as long as the operation was unfinished
- The pages receive only the user's name, address and avatar, not the whole user row

### Fixes

- Adding a web domain with an empty name shows a form error, not a 500 page
- A scheduler lock left by a killed run expires after 5 minutes for the per-minute commands (60 for hourly, 720 for daily), not after 24 hours
- Adding a cron job, DNS zone, mail domain, database or web domain when no server can take it shows a form error, not a 500 page
- `lesta:nodes:resync-web-domains` warns for a node whose agent is older than 1.0.103, which renders its own older templates

## Agent 1.0.103 (2026-12-15)

The five first fixes from the second and third passes of the December 2026 security audit, and dependency updates.

### Upgrading

1. Before you update: if any node reaches the panel under another name than the host in `APP_URL` (an IP address, an internal name), add it to the panel's `.env` as `TRUSTED_HOSTS=name1,name2`. The panel now refuses every other host name.
2. Update the panel from git: `composer install --no-dev`, `npm ci`, `npm run build`, `php artisan optimize:clear`, restart `lesta-queue-worker`. No migration.
3. On every node, rerun the agent-daemon installer from an updated checkout: `sh .install/services/agent-daemon/install.sh --apply --yes --node-uuid <uuid> --control-plane-url <url>`.
4. On every node with Adminer or webmail, rerun their installers so their PHP pools get their own temp folder: `./.install/scripts/install-selected.sh --apply --yes --services adminer,webmail --mail-hostname <mail host>` (leave out the one the node does not have).
5. On the panel, run `php artisan lesta:nodes:resync-web-domains`. It now sends every site's PHP pool again as well as its web server configuration.
6. Add the catch-all `server` block to the panel's nginx configuration (Admin Guide, Chapter 9, "The panel's host name and proxies").
7. If a separate reverse proxy sits in front of the panel, set `TRUSTED_PROXIES` to its address. The default is now empty.

### Security

- **Critical:** restoring or importing an account backup could write files outside the mail folder as root, owned by any user the archive named. An archive could create a link and then write through it. Every entry is now resolved inside its destination folder without passing through any link, the mail part restores no links, and everything in it is owned by the mail user whatever the archive says.
- **Critical on Apache nodes:** a site's `.htaccess` could run code in another site's PHP pool, and in the panel's on a shared host. Three changes close it for tenant pools:
  - `.htaccess` may no longer use `SetHandler`, `AddHandler`, `Action`, `ForceType` or other `FileInfo` directives outside a fixed list (Admin Guide, "Web server templates"). An `.htaccess` that uses one answers 500 until the line is removed.
  - Apache no longer passes `PHP_VALUE` and `PHP_ADMIN_VALUE` to PHP, so a request cannot lift a pool's `open_basedir`.
  - Every PHP site gets its own temp folder (`domains/<id>/tmp`) for uploads and temp files, and its PHP can no longer use the shared `/tmp`. An application with `/tmp` hard-coded must be changed. The Adminer and webmail pools get their own temp folders the same way.
  - Still open: on an Apache node a rewrite rule can reach another pool's socket, and the pool then runs only its own site's files. The panel's default PHP pool has no such limit, so do not run the panel on a host where Apache serves customer sites.
- **High:** an account could add a name another account already used: its web domain as a mail domain (and receive its mail on the node), or a name under it as a site, alias or DNS zone. A name, and every name under it, now belongs to the first account that holds it as a web domain, alias, mail domain or DNS zone. This does not prove who owns a domain outside the platform; that check is planned.
- **High:** the panel built links, the password reset link included, from the request's `Host` header. It now answers only for the host in `APP_URL` and those in `TRUSTED_HOSTS`, and the nginx example has a catch-all server.
- `127.0.0.1` and `::1` are no longer trusted proxies by default, and `X-Forwarded-Host` is never believed. On a shared host a customer's script could present any client address to the login throttle.
- **High:** 1.0.102's new applier sandbox did not reach the backup instance, because the agent-daemon installer did not write that unit. It now writes every applier unit the node has. The agent refuses an upgrade from the panel (`applier_units_outdated`) while a sandboxed unit may still write the agent's folder.

### Dependencies

- `laravel/framework` 13.42.0 to 13.46.0, `web-auth/webauthn-lib` 5.3.17 to 5.3.19, `spomky-labs/pki-framework` 1.6.3 to 1.6.4, `spomky-labs/cbor-php` 3.4.2 to 3.5.0, Guzzle, `league/commonmark`, Carbon and the development tools, for published advisories. `npm audit` reports none.
- One advisory remains: `lcobucci/jwt`, which `acmephp/core` 2.1.0 pins to an affected range. It concerns verifying a token someone else signed; the panel only signs its own ACME requests with it.

## Agent 1.0.102 (2026-12-14)

Fixes from the December 2026 security audit.

### Upgrading

1. Update the panel from git, run `php artisan migrate --force`, then rerun `.install/scripts/install-signer.sh --apply`.
2. On every node, rerun the agent-daemon installer from an updated checkout, without an enrollment token: `sh .install/services/agent-daemon/install.sh --apply --yes --node-uuid <uuid> --control-plane-url <url>`.
3. On the panel, run `php artisan lesta:nodes:resync-web-domains`, so every existing site gets the new web server templates.
4. Where the panel runs on a node that also hosts tenant sites, rotate `APP_KEY` and the database password (Admin Guide, Chapter 9).
5. Export the secret escrow file and keep it offline (Admin Guide, Chapter 9, "Escrowing the secrets").

### Security

- **Critical:** a tenant could read any file `www-data` can read, including the panel's `.env`, through a symbolic link in their site. nginx now refuses a link to a file another user owns (`disable_symlinks if_not_owner`). On Apache, `.htaccess` can no longer turn `FollowSymLinks` back on. An `.htaccess` with `Options +FollowSymLinks` now answers 500; change it to `Options +SymLinksIfOwnerMatch`.
- Applier instances run as root. A process inside one could send any other instance an unsigned operation, including the unsandboxed maintenance instance (ssh, service removal, agent upgrade). Now an applier refuses unsigned operations from any process inside an applier unit, judged by its control group. An administrator's root shell is still accepted.
- Every sandboxed applier instance could write all of `/var/lib/lesta`. It can no longer write `/var/lib/lesta/agent` (binary, upgrade marker, confirmation) or `/var/lib/lesta/applier`, except its own state directory. Receipts moved to each instance's own state directory, `/var/lib/lesta/applier/<instance>/receipts`; the old shared folder is still read during the move.
- The identity instance can no longer write `/etc/ssh`, `/etc/lesta/agent` (the pinned operation keys) or `/etc/lesta/applier` (release keys, result key).
- New `.install/scripts/escrow-panel-secrets.sh` seals `APP_KEY`, the database password, `PASSKEYS_USER_HANDLE_SECRET`, the signer's keys and its passkeys into one passphrase-encrypted file, with a recovery runbook in the admin guide. Until now, losing the panel's disk made every backup unreadable.

### Agent upgrades roll back unless the new version proves itself

- Before the swap, the node writes an upgrade marker and starts `lesta-agent-rollback.timer`.
- When the heartbeat reports the new version, the panel sends a signed probe (no passkey). The new agent accepts it only when every enabled agent unit is running.
- Five minutes after the swap, and after every boot, the previous binary checks the marker. It rolls back an unconfirmed upgrade, including one whose binary is missing.
- A failed rollback starts the units again, and the check repeats every minute while a marker waits.
- The panel retries a failed probe up to three times within the window. The node page shows **Waiting for the node to confirm**, **Confirmed** or **Rolled back**.
- If the panel cannot reach the node for those five minutes, the upgrade is rolled back.

### Long operations

- Backups and restores run beside the heartbeat, one at a time, so a node stays reachable while a large one works.
- The panel gives them 200 minutes (`PROVISIONING_BACKUP_DEADLINE_MINUTES`) instead of 5. Before, a backup over five minutes showed as failed and its real result was dropped.

### Installers

- On an enrolled node, the agent-daemon installer runs without an enrollment token. A token you give always enrolls the node again, because issuing it revoked the node's credential. Before, an enrolled node ignored the token and was left without a valid credential.
- The agent-daemon installer now also refreshes the default applier instance's unit, so one run brings every instance's sandbox up to date.
- `install-cp.sh` and `install-signer.sh` remind you to export the escrow file.
