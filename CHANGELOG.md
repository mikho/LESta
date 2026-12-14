# Changelog

Notable changes for people who run LESta. The agent version is the one `lesta-agent version` prints. Older history is in the git log.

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
