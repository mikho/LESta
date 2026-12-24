# LESta Admin Guide

This is a working manual for a platform administrator (`provider_admin`, or a custom platform-scope role — see Chapter 1) of LESta, the hosting control panel.

---

## Chapter 1: Roles overview

LESta has no single "admin" flag. Access is built from a few independent pieces that combine:

- **Platform permissions** (`provider_admin` role, or a custom platform-scope role with specific permissions — see below). A user with the full permission catalog can manage every account, node, backup, package, role, and cross-account usage view. This is the role this guide assumes you have.
- **Node-admin delegation.** A user with no platform role at all can still be granted full admin of one specific node (infrastructure only — they never gain access to the accounts/domains/mail/databases hosted on it). See Chapter 6.
- **Account membership** (`owner` or `member`, scoped to one account). This is the tenant/customer side, covered in the separate **User Guide**, not this document.
- **Reseller.** An account can be marked as managing other accounts. A user with an `owner` membership on the reseller account automatically gets the same access to every account it manages, with no separate grant needed. See Chapter 4.

**Custom platform-scope roles**: `Roles` in the sidebar (`/roles`) lets you create a role narrower than "everything" — a name, description, and a checkbox per permission from the full catalog (`App\Models\Permission::CATALOG`). This is separate from `provider_admin` itself, which stays the fixed, always-everything foundational role and is never editable or deletable through this screen. Assign a custom role to a user the same way any platform-scope membership is assigned (a membership with no `account_id`). Whoever edits roles can only hand out permissions they hold themselves, and nobody edits a role they hold: otherwise `roles.update` alone would be every permission. A permission a role already has may stay when someone without it edits the role.

---

## Chapter 2: Logging in and your own settings

- **Log in** at `/login` with email and password. There is no public self-registration — only an administrator can create a new login (Chapter 3), and there is no "forgot my account exists" recovery path other than someone with database access checking directly.
- **Forgot password**: the "Forgot your password?" link on the login page sends a reset email (real password-reset flow, not a stub).
- **Two-factor authentication and passkeys**: `Settings → Security` (`/settings/security`) lets you enable 2FA (with recovery codes) and register passkeys. **For a platform user two-factor authentication is mandatory.** A new platform user, and every existing one at the upgrade to 1.0.104, has 7 days (`AUTH_STAFF_TWO_FACTOR_GRACE_DAYS`); a banner shows the date. After that every page leads to the security settings until it is on. "Remember me" is not honoured for platform users. The same page lists your sessions, with **Sign out everywhere else**.
- **Profile**: `Settings → Profile` (`/settings/profile`) — name, email, and account deletion (deletes your own login, not any hosting account).
- **Appearance**: `Settings → Appearance` — light/dark/system theme, cosmetic only.
- **API tokens**: `Settings → API tokens`: tokens for your own scripts. As a platform user you can also give a token the **Platform administration** abilities. See the **API Guide**.
- **Webhooks**: `Settings → Webhooks`. With the `webhooks.manage` permission you can add **platform-wide** webhooks, which receive the events of every account and whole-node backups; account owners add their own account's. See the API Guide's webhooks chapter.
- **Audit log**: `Audit log` in the sidebar. With `audit_events.view_any` you see every event on the platform, with the account, the person, how it was made (panel, which API token, or the platform itself) and the address it came from; filter by account id, action and how. Customers see their own accounts' events, with staff shown only as "Platform administrator". The log also holds sign-ins, failed sign-ins (for an address that has a login), lockouts, sign-outs, password changes and resets, two-factor and passkey changes, email changes and data exports, as `auth.*` and `user.*` events about the user; role and membership events say what changed. Events made in a web or API request carry the client's address and browser, in clear. `php artisan audit:verify-chain` checks that no entry was changed, removed from the middle or cut off the end; run it after restoring a database and when you suspect tampering.

### The dashboard

As a platform administrator your dashboard shows **Node status** for every node (a node admin sees only their own nodes): whether the node's agent is **online** (it reported in the last three minutes), the **ping** time from the panel to the node (checked every minute), and every service the node runs, with failed or stopped ones in red. Below each online node a line shows the host's current **load** (1-minute average, and as a share of its cores), **memory** in use, the number of **threads**, and **uptime**, as the agent last read them from the kernel (agent 1.0.86 and later; an older agent shows nothing). It refreshes every 30 seconds. The node's name links to its page (Chapter 5).

---

## Chapter 3: Managing hosting accounts

Accounts are the top-level "customer" object — every domain, mailbox, database, and cron job belongs to exactly one account.

### Viewing accounts

`Accounts` in the sidebar (`/accounts`) shows every account on the platform, searchable by name or contact email. Opening one (`/accounts/{account}`) shows its package, suspension status, resource counts, and its members. Opening an account this way is logged as a support view (a real, separate audit trail entry from a tenant just looking at their own account) — unless the account is genuinely your own.

If an account has no hosting set up at all yet, its tenant-facing pages (Domains, DNS, Mail, Databases, Cron jobs, Usage, and the dashboard) show a plain "no hosting account" message to whoever's logged in as it, instead of an error page.

### Creating an account

`Accounts → Create account` (`/accounts/create`). You provide:

- **Account name**
- **Contact email** (optional)
- **Package** (a dropdown of active packages — see Chapter 8 if this list looks wrong)
- **Owner name** and **owner email**

If the owner email already belongs to an existing user, that person is simply added as the account's owner. If not, a brand-new login is created for them with an unusable random password, and a real password-reset email is sent so they can set their own password the first time they use it — the same mechanism used to create your own admin login. You never see or set anyone's password directly.

**Gap (disclosed, not yet built):** there is no way for a reseller to create a new account themselves yet, only a platform admin can. The API cannot create accounts yet either (it is being built in steps, see the API Guide).

### Editing / suspending / deleting an account

From `/accounts/{account}`:

- **Update** name, contact email, or package.
- **Suspend / Unsuspend** — cascades to every web domain, DNS zone, mail domain, tenant database, and cron job the account owns (they get suspended/unsuspended too, tagged as "cascade" so you can tell them apart from something a tenant suspended manually).
- **Delete**: deletes the account and everything it owns. Cannot be undone. On the servers this also removes the account's website files, its SFTP key and every backup of the account (copies the customer sent to their own storage are not touched).

None of these require the account to have zero resources first; delete cascades through everything.

**The "LESta platform" account** holds each node's own tools domain (webmail and Adminer on the node's hostname). It is internal: it is not listed among the accounts or in the cross-account lists, and its package is not listed and cannot be edited or deleted.

### Members

Still on `/accounts/{account}`, under **Members**: invite a person (name, email, role, member or owner), withdraw an invitation that is not accepted yet, or remove a member. An invitation is a mailed link that works once for 7 days; the person becomes a member only when they accept it, and no login is created before that (see the User Guide). This is the same screen and ability an account owner has for their own account; an admin with the `memberships.create`/`memberships.delete` permission can do it for any account. At most 20 invitations an hour can be sent by one user.

### Supporting a customer directly (impersonation)

Next to each member, with the `memberships.impersonate` permission: **Impersonate**. This asks for a short reason, then signs you in as that person for real — not the read-only support view above, an actual session swap, so you see exactly what they see and can act as them. A persistent banner appears on every page for as long as this is active, naming who you're really are, with a **Return to admin** button to end it. Starting and stopping is always recorded in the audit log. You can't impersonate another admin's platform-level login this way — only a real account membership is a valid target. While signed in as a customer you cannot change how they sign in, invite members, open their webmail or Adminer, download their backups or export their personal data. If you change your own password in another browser meanwhile, **Return to admin** signs this session out instead. Logging out ends the impersonation first (it is recorded) and then logs you out, not the customer's remembered devices.

---

### Domain names and proof of control

A domain name, and every name under it, belongs to the first account that adds it as a website, an alias, a mail domain or a DNS zone. That stops one customer from taking another's name, but it does not show who controls the domain outside the platform. For mail the panel asks for proof, because a wrong claim would receive other people's messages: mail from any site on the same node to that domain stays on the node.

- A new mail domain waits as **Waiting for DNS record**. The node gets it as suspended, so it is in no mail config file. The customer adds the TXT record the domain's page shows (`_lesta-verify.<domain>`), and `mail:verify-domains` (every five minutes, in the schedule) switches the domain on when it finds the record. It stops looking after 30 days (`DOMAIN_VERIFICATION_CHECK_DAYS`); the customer's **Check now** button still works.
- The record is read through a public resolver over HTTPS (`DOMAIN_VERIFICATION_RESOLVER`, Cloudflare's by default), never the host's own resolver: a node's name server answers for any zone a customer adds, so its answer proves nothing. The panel host needs outbound HTTPS to that address. Point it at your own public resolver if you do not want to send domain names to a third party; it must speak the JSON form of DNS over HTTPS.
- No record is asked for when the account's website for the name, or for a parent of it, holds a Let's Encrypt certificate: the certificate authority reached this platform under that name. Holding the name in the panel alone is not proof. The platform's own account is never asked.
- To approve a domain by hand, for a customer who cannot add the record: `sudo -u lesta-panel php artisan mail:verify-domains --approve=<domain>`. The audit log records it as `mail_domain.verified` with the method (`dns` or `manual`).
- Mail domains that existed before this version are marked verified from their creation date. Look through the mail list once for names that are not your customers'.
- `RESERVED_DOMAIN_NAMES` lists public suffixes nobody may add (`co.uk`, `com.au` and the like), so that one account cannot hold a suffix and block every name under it. Setting it replaces the built-in list; add the suffixes your customers register under.

## Chapter 4: Reseller management

A reseller is not a separate object — it's an ordinary account that other accounts point at. Any user with an `owner` membership on the reseller account automatically gets full access to every account it manages, exactly as if they were a direct owner (no separate setup per managed account).

From an account's own page (`/accounts/{account}`), under **Reseller**:

- **Assign**: start typing the target account's name or ID and pick it from the suggestions to make _this_ account manage that one. Nesting is one level only — a reseller-managed account cannot itself become a reseller, and an existing reseller cannot become someone else's managed account.
- **Unassign**: removes the relationship.

**Gap (disclosed, deliberately deferred):** a reseller cannot create new accounts themselves yet — only assign existing ones. This was an explicit scoping decision, not an oversight, but it means "reseller" today only means "manages accounts an admin already created and handed over."

---

## Chapter 5: Managing infrastructure nodes

A node is one physical/virtual server running the LESta agent. `Nodes` in the sidebar (`/nodes`).

### Creating a node

`Nodes → Add node`: **Name** and **Hostname**. This just registers the node in the database — it does not install or configure anything on the actual server.

### Enrolling the real server

On a node's own page (`/nodes/{node}/edit`), under **Enrollment**: **Issue enrollment token** generates a one-time token, shown once in a dialog. This token is what you hand to the real server's own installer script (`.install/services/.../install.sh`) so the agent can authenticate itself back to LESta. The page also shows enrollment status, last-seen time, and the agent/protocol version once it has actually checked in. If the agent hasn't been heard from recently, this page shows a clear warning, since every capability status below becomes untrustworthy the moment the agent goes quiet.

### Declaring capabilities

Still on the node's edit page, under **Capabilities**: a dropdown lets you tell LESta "this node can now do X" after you've run the real installer for that service on the actual machine (this is a manual declaration, nothing here runs an installer for you). The admin-declarable capabilities:

- `web.nginx.v1`, `web.apache.v1`, `web.php-fpm.v1`
- `dns.bind9.v1`
- `tls.acme.v1`
- `database.tenant.v1`
- `scheduler.account-cron.v1`
- `mail.smtp-imap.v1`, `mail.webmail.v1`, `mail.antivirus.v1`, `mail.antispam.v1` (the last two only after the mail installer ran with `--antivirus` or `--antispam`; without them a mail domain's virus and spam switches show as not available, see the Installation Guide)
- `backup.encrypted-artifacts.v1`
- `metrics.usage.v1`
- `files.manager.v1`, `tools.adminer.v1`

Two capability-shaped strings deliberately don't appear here: `system.account-identity.v1` (dispatched automatically the first time an account needs its own system user on a node, nothing for an admin to declare) and `database.control-plane.v1` (a fixed internal key for this application's own database, never a real per-node capability).

**Status, not just a suspend toggle.** Each capability shows a real status, confirmed by the node's own agent, never just an admin's say-so:

- **Not installed** — declared, but the agent has never confirmed it's actually running. Nothing new is placed on it.
- **Running**: the agent's heartbeat reported it installed **and every service behind it running** (for example nginx; exim4 and dovecot for mail). Only the agent's heartbeat can ever set this.
- **Stopped**: the agent reported it, but a service behind it is down, or a later heartbeat no longer reports it. You can also set this by hand, or reset a capability back to **Not installed**. These two buttons only change what the panel records; they do nothing on the server.
- **Suspended**: an admin's own suspend action, shown regardless of what the agent reports underneath; unsuspending reveals whatever the real status underneath actually is. Suspending is a hold inside the panel; it does not stop anything on the server.
- **Unknown** — the node's agent hasn't been reachable recently, so any `running`/`stopped` value on file can't be trusted right now. This overrides everything except an active suspension.

`metrics.usage.v1` is the one exception: it has no standalone install step of its own (it's built into the web server and database installers), so it's simply labeled "Not tracked" rather than carrying a status.

### Services: start, stop, restart

Under **Services** the node page lists the services the node last reported, each with its state. Unused PHP versions are left out. For the customer-facing services, nginx, Apache, BIND (`named`), each PHP-FPM version in use, the tenant database (`mariadb@tenant`), cron, Exim and Dovecot, you get **Start** (when it's down), **Restart**, and **Stop** (when it's up). Stop asks first and says what on the node depends on the service, for example "2 web domains using PHP 8.3".

The node's own LESta services (its appliers and firewall), `ssh` and the panel's own database are shown but cannot be controlled from here: stopping them would cut the panel off from the node, with no way to start them again from the panel.

The node carries the action out a moment later; the row shows "stop requested" until it has, then the new state. Every action is recorded in the audit log. Provider admins with `nodes.update` and the node's own admins can do this.

### Disks and packages

Under **Disks and packages** the node page shows each disk of the node with how full it is, as `df` counts it, and turns red at 90 percent. The dashboard shows the same figure next to the node's load and memory. Below the disks are the LESta stack packages installed on the node (nginx, Apache, BIND, MariaDB, Exim, Dovecot, the virus and spam scanners, cron and each PHP-FPM version), with the version the node has. The node reports both with every heartbeat, which needs agent 1.0.96 or later.

### Signed operations

Every operation the panel sends a node is signed by the operation signer (`lesta-signer`) on the control-plane host, at the moment it is handed out, and the node runs only operations signed for it with a key it pinned when it enrolled. If the signer does not answer, the node page says **Signer not reachable** and nothing is sent to any node until it answers again; the operations wait and go out on the next heartbeat after that (check it with `systemctl status lesta-signer`). An operation the signer refuses (its payload fails the checks the node itself would make) is shown as rejected with the code `sign_refused`, and the refusal is in the audit log as `operation.sign_refused`. A node enrolled before agent 1.0.97 must enroll again with a new token to pin the signer's keys (Installation Guide, Chapter 3).

**Rotating the signing key.** A node pins up to four keys, and the signer signs with the newest _active_ one. A key made while another exists is _staged_: the panel already hands it to nodes, but nothing is signed with it until you activate it. Run the `lesta-signer` steps as root on the control-plane host:

1. `runuser -u lesta-signer -- /usr/local/lib/lesta-signer/lesta-signer keygen`, then `systemctl restart lesta-signer`. The new key (say 2) is staged.
2. `sudo -u lesta-panel php artisan lesta:nodes:push-operation-keys` sends every enrolled node the list {1, 2}. A key change needs a passkey confirmation (below), so confirm it on each node's page. Wait until every node shows the operation as applied; a node that is offline gets it when it comes back.
3. `runuser -u lesta-signer -- /usr/local/lib/lesta-signer/lesta-signer activate 2` and `retire 1`, then `systemctl restart lesta-signer`. From now on operations are signed with key 2.
4. `sudo -u lesta-panel php artisan lesta:nodes:push-operation-keys` again sends the list {2}; once you confirm it on each node's page, the nodes stop trusting key 1.

A node refuses a list that drops the key the operation was signed with, or that gives a key number it already pins another key, so a mistake here cannot lock a node out. A node that missed step 2 refuses everything signed with key 2: run step 2 for it with `--node <uuid>` before step 3, or enroll it again afterwards.

**If the signing key was stolen**, the thief can sign the rotation too, so the nodes are rekeyed over ssh instead. Stop the signer, make a new key with `keygen`, `activate` it and `retire` every old key, then put the new key's line from `lesta-signer public-keys` in a file on each node. Then run `sudo sh .install/services/agent-daemon/install.sh --rekey-operation-keys <file> --yes` from the node's LESta checkout. It replaces the pinned keys and changes nothing else. Start the signer again afterwards.

**Signed results.** The node signs every result too, with its own result key (`/etc/lesta/applier/result.key`, readable by root only), and the panel checks the signature before a result changes anything. The node sends the key's public half when it enrolls, and only a new enrollment token can replace it; a replacement is in the audit log as `node.result_key_replaced`. A result the panel cannot accept (a bad signature, another node's, an operation that was not handed out to that node or already has its result) is dropped and recorded in the audit log as `result.dropped` with the reason. One that is signed but does not describe its operation completes the operation as failed with the code `result_broken`, audited as `result.broken`. A node enrolled before agent 1.0.99 has every result dropped until it enrolls again with a new token: its operations stay dispatched until then.

**Passkey confirmation.** The signer signs the most dangerous operations only after a platform admin confirms them with a passkey the signer itself accepts: an agent upgrade, uninstalling a service, opening ssh, a change of the operation keys, and restoring a whole node (a restore of one account needs none). A stolen panel login, or a compromised panel, cannot run them without that passkey. When you ask for one, the panel opens **Confirm with a passkey**; your browser asks for the passkey, and the operation goes to the node at its next heartbeat. If you close the dialog, the operation waits under **Waiting for a passkey confirmation** on the node page, and fails after 30 minutes if nobody confirms it. Only a platform admin who may manage the node can confirm; a delegated node admin cannot. Each confirmation is in the audit log as `operation.confirmed` with the passkey's name (a refusal as `passkey_confirmation.refused`), and the signer's own log (`journalctl -u lesta-signer`) names the passkey too.

The signer keeps its own list of passkeys (`/var/lib/lesta-signer/passkeys`, up to 16). Put the first one on it from the shell:

1. Register a passkey for yourself under **Settings → Security**.
2. On the control-plane host, `sudo -u lesta-panel php artisan lesta:passkey:export` lists the passkeys with their IDs; `sudo -u lesta-panel php artisan lesta:passkey:export <ID> > /tmp/passkey` writes yours to a file.
3. As root, `/usr/local/lib/lesta-signer/lesta-signer passkey add /tmp/passkey`, then delete the file. `lesta-signer passkey list` shows the list, and `lesta-signer passkey remove <name>` takes one off.

After that, **Settings → Security** marks the passkeys the signer accepts (**Confirms operations**), and **Add to signer** and **Remove from signer** change the list, each confirmed with a passkey already on it. A passkey the signer accepts cannot be deleted until it is removed from the signer. Keep at least two on the list (on different devices): if the last one is lost, only root on the control-plane host can add a new one. The signer accepts passkeys for the panel's own address only (`APP_URL`, see the Installation Guide); a browser that cannot use passkeys cannot confirm.

### SSH access: open and close port 22

Port 22 is open on every node as recovery access. Under **SSH access** on the node page, **Close ssh** has the node's agent drop new connections to port 22, and **Open ssh** lifts that, after a passkey confirmation. Closing also stops SFTP for every account on the node, so it asks first. Sessions that are already open stay open, and the closed state survives a reboot. This cannot cut the panel off from the node: the agent reaches the panel by polling it, so the panel can always open the port again. The page shows the port as the node last reported it, and this needs agent 1.0.92 or later on the node.

### Installed services: uninstall

Under **Installed services**, each LESta service on the node (nginx, Apache, BIND, MariaDB, cron, mail, backups, PHP-FPM, Adminer, webmail) has an **Uninstall** button. Removing one stops it, purges its packages and removes its firewall ports and configuration on the node. Cron is the exception for the package: the OS's own cron and its other jobs stay, only LESta's cron jobs and state go. For MariaDB, mail, backups and webmail the data is moved aside on the node (to `<data directory>-removed-<time>`), never deleted, so it can be recovered by hand. Confirm by typing the node's name, then with a passkey.

Uninstall is refused, with the reason shown, while:

- customer resources on the node use the service ("In use by 3 web domains", "In use by 2 databases", backups for the backups service), or
- another installed service needs it (mail needs nginx and BIND; Adminer needs PHP-FPM and nginx; webmail needs mail, PHP-FPM and nginx). The node checks this again itself.

Only one removal runs on a node at a time. When the node reports success, the panel removes the service's capabilities from the node by itself. A failed removal shows the node's error on the row.

### Upgrading the agent

The node's page has an **Agent upgrade** card. It shows the agent version the node reports, and **Upgrade agent** replaces the agent with the signed release this control plane carries (the newer build you got by updating the panel from git).

The agent version the dashboard and the node page show is what the agent itself reports in its heartbeat. The panel offers an upgrade only when it carries a release signed with a release key in `.install/pins/release-keys`, whose binary matches its manifest, and which is newer than the version the node reports. Otherwise the dialog says why not.

A node never installs anything the panel alone asks for. Two signatures stand between the panel and the node:

- **The operation** is signed by the operation signer only after you confirm it with a passkey (see "Passkey confirmation" above).
- **The release** is signed with the offline release key. The node pins the release keys from the checkout it was installed from (`.install/pins/release-keys`, added to `/etc/lesta/applier/release-keys` by every installer run), so the first trust comes from git, not from the panel. An installer run never removes a key the node pins and never installs an older agent over a newer one: an old checkout left on a node cannot undo a key rotation or put back an agent with holes fixed since. `--allow-downgrade` (on `install-selected.sh` and the agent-daemon installer) does both on purpose: it pins exactly the checkout's keys and installs its agent.

To upgrade, press **Upgrade agent**, check the version, commit and sha256 shown against the release you signed, press **Upgrade**, then confirm with your passkey. The node downloads the release's manifest, its signature and the binary from the panel host and refuses the upgrade when:

- the manifest is not exactly in its one canonical form;
- it is for another version, file or target;
- it is not signed by a key the node pins;
- the binary does not have the manifest's size and sha256, or does not itself report that version;
- the version is not newer than the one running.

After a successful swap the node pins the release keys the manifest lists, keeps the previous binary and restarts its units onto the new one. Each upgrade is one node at a time, and the node's recent operations list shows whether it was applied or refused, with the node's reason.

**The new version must prove itself, or the node rolls it back.** Before the swap the node writes an upgrade marker and starts a timer (`lesta-agent-rollback.timer`). When the heartbeat reports the new version, the panel sends a signed probe (no passkey needed). The new agent accepts it only when every enabled agent unit is running, and then records its confirmation. Five minutes after the swap, and five minutes after every boot, the timer runs the **previous** binary's `update-check`, so the check works even when the new binary does not start at all:

- confirmed: the upgrade stays;
- not confirmed: the node stops its agent units, puts the previous binary back and starts them again. If the binary cannot be written, the units are started again anyway and the check tries again a minute later;
- an installer has replaced the binary since: nothing to roll back.

A failed probe (a unit still starting, say) is sent again, up to three probes, while the five minutes last. The upgrade history on the node page shows **Waiting for the node to confirm**, **Confirmed** or **Rolled back**; the audit log has `node.agent_upgrade_confirmed` and `node.agent_upgrade_rolled_back`. A panel that cannot reach the node for those five minutes means a rollback: that is on purpose, an upgrade nobody could confirm is not kept. Upgrade again once the node is reachable. The node's own record is in the journal: `journalctl -u lesta-agent-rollback`.

**Upgrading to agent 1.0.102** (from a checkout with it): run the agent-daemon installer once on each node, as root from the node's checkout: `sh .install/services/agent-daemon/install.sh --apply --yes --node-uuid <uuid> --control-plane-url <url>`. An enrolled node needs no enrollment token any more; a token you do give enrolls the node again, because issuing it revoked the node's credential. It installs the rollback timer and gives every applier instance its new sandbox (from 1.0.103 really every one: 1.0.102's installer left out the backup instance, which the backups installer writes): a sandboxed instance can no longer write the upgrade marker, another instance's receipts or replay record, or send another instance an unsigned operation. Then run `php artisan lesta:nodes:resync-web-domains` on the panel, which renders every existing site again with the symlink protection described in "Web server templates" below. Until both have run, a node keeps the old behaviour.

**Upgrading to agent 1.0.103**: update the panel first (`composer install --no-dev`, `npm ci`, `npm run build`, `php artisan optimize:clear`, restart the queue worker), then run the same agent-daemon installer command once on each node, then the Adminer and webmail installers where a node has them (`./.install/scripts/install-selected.sh --apply --yes --services adminer,webmail --mail-hostname <mail host>`), then `php artisan lesta:nodes:resync-web-domains` on the panel, which from this version sends each site's PHP pool again too. The installer now writes the unit of every applier instance the node has again, the backup one included. From 1.0.103 the agent refuses an upgrade from the panel (`applier_units_outdated`) while any sandboxed applier unit on the node may still write the agent's folder; the installer run is what clears it. The resync gives every PHP site its own temp folder and every Apache site the new `.htaccess` rules described below. Two settings changed on the panel, see "The panel's host name and proxies" in Chapter 9.

**Upgrading to agent 1.0.104**: update the panel, then give it its own user and PHP pool, once (Chapter 9, "The panel's own user"). Nodes need nothing for this version's panel changes. Run the migrations (`sudo -u lesta-panel php artisan migrate --force`). Platform users without two-factor authentication get 7 days from the migration to turn it on.

**Upgrading to agent 1.0.105**: update the panel and run `install-signer.sh --apply` on the panel host. Change `LOG_STACK=single` to `LOG_STACK=daily` in `.env`. Webhooks to another port than 443 stop being delivered. On every node run the installer of each service it has and the agent-daemon installer again, once, then `sudo .install/scripts/check-applier-units.sh`: this version hides systemd from the sandboxed applier instances and adds `lesta-service-helper.service`, and only an installer run writes that into the units. An upgrade from the panel alone leaves the old sandbox in place.

Nodes on agent 1.0.100 or older verify upgrades with the browser-held upgrade key that 1.0.101 removed, so the panel cannot upgrade them. Run an installer on them once from an updated checkout (Installation Guide, Chapter 3). That installs 1.0.101, pins the release keys and removes `/etc/lesta/agent/upgrade-public-key`. A node installed from a checkout whose `.install/pins/release-keys` is empty pins nothing and refuses upgrades from the panel until it is run again from a checkout that lists a key.

### Web server templates

Every site's nginx configuration refuses a symbolic link in the site's files that points at a file another user owns (`disable_symlinks if_not_owner`): nginx and Apache read as `www-data`, which reads every site's files. A tenant's link to their own file still works. On Apache, a site's `.htaccess` may set rewrites, authentication, indexes, `Limit` and `Options Indexes`, `MultiViews` and `SymLinksIfOwnerMatch`, but no longer `FollowSymLinks`: an `.htaccess` that sets `Options +FollowSymLinks` (Drupal's does) now answers 500 until that line reads `Options +SymLinksIfOwnerMatch`. From agent 1.0.103 an Apache site's `.htaccess` may use only these directives beside authentication, indexes, `Limit` and those `Options`: `RewriteEngine`, `RewriteBase`, `RewriteCond`, `RewriteRule`, `RewriteOptions`, `Redirect`, `RedirectMatch`, `RedirectPermanent`, `RedirectTemp`, `ErrorDocument`, `Header`, `RequestHeader`, `AddType`, `AddCharset`, `AddDefaultCharset`, `AddEncoding`, `AddLanguage`, `DefaultLanguage`, `FileETag`, `AddOutputFilterByType`, `SetEnv`, `SetEnvIf`, `SetEnvIfNoCase`, `BrowserMatch`, `BrowserMatchNoCase` and `UnsetEnv`. Any other directive that needed `FileInfo` (`SetHandler`, `AddHandler`, `Action`, `ForceType`, `php_value` style lines) answers 500 for that folder until the line is removed. Those directives could hand a request to another site's PHP pool. Apache also no longer passes `PHP_VALUE` and `PHP_ADMIN_VALUE` on to PHP, so `.htaccess` cannot change PHP settings; a site sets them in a `.user.ini` file in its folder.

Every PHP site has its own temp folder beside its web root (`domains/<id>/tmp`, owner only), where PHP keeps uploads and temp files. A site's PHP can no longer read or write the server's shared `/tmp`: a script placed there could be run by another site's PHP pool. An application with `/tmp` written into its configuration must use `sys_get_temp_dir()` or a folder of its own.

What this does not do on an Apache node: a rewrite rule or `AddType` can still send a request to another pool's socket, because Apache connects to every pool as the same user. The pool then runs only files inside its own site (or, for the panel's pool, inside the panel's checkout), with its own settings. A request that reaches the panel's pool this way is an ordinary request to the panel with a client address the customer chose, so the login throttle counts it under that address; it carries no session and no credential.

After an upgrade that changes the templates, run `php artisan lesta:nodes:resync-web-domains` (optionally `--node=<uuid>`), which renders every site again from what the panel holds.

### Agent releases and the release key

The release key is an Ed25519 key that never touches the panel host or CI. It is kept encrypted on two USB volumes, and you sign each release with it on an offline machine.

**Key ceremony** (once, and again for a rotation):

1. On an offline machine (no network, booted from a live image), run `openssl genpkey -algorithm ED25519 -aes-256-cbc -out lesta-release-key.pem`. Enter the passphrase at the prompt, never on the command line.
2. Copy `lesta-release-key.pem` to both USB volumes.
3. Print the public key as hex: `openssl pkey -in lesta-release-key.pem -pubout -outform DER | tail -c 32 | od -An -tx1 | tr -d ' \n'`. Write it and its date on paper.
4. Back online, add the hex as one line to `.install/pins/release-keys` in a normal commit. Nodes pin it at their next installer run.

**Releasing a version:**

1. Raise `agentVersion` in `agent/cmd/lesta-agent/main.go` and the artifact version in `.install/services/node-health/manifest.json`, and push.
2. When the `agent` CI job has passed, download its `lesta-agent-release` artifact (`gh run download <run> -n lesta-agent-release -D /tmp/release`). It holds the binary, the version the binary itself reported (`VERSION`) and the commit (`COMMIT`).
3. `.install/scripts/build-agent-release.sh --artifact /tmp/release`. It refuses unless the binary, the source and the manifest name the same version. It then puts the binary in `agent/dist`, records its sha256 in the node-health manifest and writes `agent/dist/lesta-agent-linux-amd64.manifest`.
4. On the offline machine, with a copy of the repository and a key volume: `.install/scripts/sign-agent-release.sh --key-volume /media/usb`. Compare the version, commit and sha256 it prints with the CI run before you answer `y`. It writes `agent/dist/lesta-agent-linux-amd64.manifest.sig`.
5. Commit the binary, the manifest, its signature and the node-health manifest, and update the panel from git. The panel now offers the release.

**Rotating the release key:** do the key ceremony for the new key. Then build one release with `--release-keys FILE`, where the file lists the new key first and the old key second, and sign it with the old key. Nodes that install it pin both keys. Put the new key into `.install/pins/release-keys`, sign later releases with it, and drop the old key from both when every node has upgraded.

**A stolen release key:** a thief with the key can only sign a release that a node also has to be sent, and sending it needs the operation signer and a passkey confirmation. Still, treat it as urgent:

1. Do the key ceremony for a new key and replace `.install/pins/release-keys` with only the new key.
2. Run the agent-daemon installer on every node from that checkout with `--allow-downgrade`. Without the flag the new key is added and the stolen one stays; with it the node pins exactly the checkout's keys.
3. Review the signer's log for agent upgrades since the suspected time.

### Checking a node's applier sandboxes

What each root applier instance may write, and with which Linux capabilities and system calls, is listed in one file, `.install/lib/applier-sandbox.conf`. The installers read it and write the units from it. To see that a node's units are what the checkout describes, run as root on the node:

```
sudo .install/scripts/check-applier-units.sh
```

The sandboxed instances (default, identity, tenant, backup) cannot reach systemd: the system bus and systemd's sockets are hidden from them. To reload or restart a service they ask `lesta-service-helper.service`, which does that for a fixed list of services and nothing else. If reloads fail on a node, check that this unit is active (`systemctl status lesta-service-helper`); every installer run starts it. The maintenance instance, which removes services and upgrades the agent, has no sandbox by design. The tenant instance writes `/etc/cron.d`, so treat it as able to run commands as root through cron.

It changes nothing. It prints one line an instance and exits 1 when a unit or drop-in differs, is missing, or is not in the file. A node that differs was installed from another checkout or changed by hand: run the agent-daemon installer and the service's installer again. CI runs the same check after installing.

### Node admin delegation

Further down the same page, **Node admins** (only visible if you can manage this): grant a user (by email) full admin of this one node — they can manage it, its capabilities, and suspend it, but never reach any tenant's domains/mail/databases hosted on it. Only a platform admin can grant or revoke this; a delegated node admin can never grant further node admins themselves, nor confirm an operation with a passkey. Three things stay with the provider (the `nodes.update` and `nodes.unsuspend` permissions) because they reach beyond the node: issuing an enrollment token (whoever holds it can enroll a machine as this node and then receives every password and key sent to it), changing the hostname (where customers' one-time webmail and Adminer tokens are posted), and lifting a suspension.

### Orphaned account identities

Each tenant account gets its own dedicated system user on a node the first time it needs one there (a web domain or a cron job). If everything the account had on that node is later removed, the system user is left behind (not automatically cleaned up), this section lists those and lets you delete them. Deleting one here keeps the account's files on the node; deleting the whole account removes them (Chapter 3).

### Suspending, scheduled backups, deleting

- **Suspend / Unsuspend** the node — cascades to its active capabilities.
- **Scheduled backups**: a toggle that, when on, dispatches a new backup for this node every day. Requires the node to actually have the backup capability declared (above).
- **Delete**: blocked if the node still has any dependent resources (domains, zones, databases, cron jobs, or provisioning history).

---

## Chapter 6: Backups

`Backups` in the sidebar (`/backups`) — platform-admin only, never visible to a tenant. A backup is a real, encrypted, whole-node snapshot (every account hosted on that node, together), not per-account.

- **New backup**: pick a node with an active backup capability, optionally label it. If the dropdown says "No node has an active backup.encrypted-artifacts.v1 capability yet," go declare that capability on a node first (Chapter 5).
- **Prepare download / Download**: backups are stored encrypted on the node; "Prepare download" has the node decrypt its backup and send it to the panel in pieces, and the copy only becomes downloadable once every piece has arrived and the whole backup has been verified (a damaged or cut-short backup is never offered). The copy is single-use and expires 30 minutes after it is ready; "Download" fetches it once. The panel needs free disk space of about twice the backup, and refuses a backup over 32 GB.
- **Size and agent version**: from agent 1.0.91 a whole-node backup is written, downloaded and restored as a stream, so mailboxes and databases are limited by disk, not memory. Backups made by an older agent are still readable, but downloading or restoring one is still limited to about 1 GB; take a new backup after upgrading the node's agent.
- **Restore**: restores mail content and database tables to their state at backup time (overwriting anything since), then automatically re-syncs everything else on the node (web, DNS, cron, mail settings) from what's currently in the database. A website whose account has no identity on that node is skipped and logged instead of stopping the whole re-sync; the rest of the node still comes back. This is destructive for anything that changed after the backup — there's a confirmation dialog explaining that.
- **Delete**: removes the encrypted artifact from disk permanently.
- A node can also be set to create these automatically every day (Chapter 5, "Scheduled backups").
- **Long backups and restores**: the node runs backup operations beside its heartbeat, one at a time, so it stays reachable while a large backup or restore works. The panel gives them 200 minutes from dispatch (`PROVISIONING_BACKUP_DEADLINE_MINUTES`; other operations keep `PROVISIONING_DISPATCH_DEADLINE_MINUTES`, 5), plus the 30 minutes to confirm when a passkey is needed. Before agent 1.0.102 and this setting, a backup over five minutes showed as failed although it finished.

---

## Chapter 7: Usage & statistics

`Usage` in the sidebar (`/usage`). As a platform admin, appending `?account=<id>` lets you view any account's own usage (linked directly from that account's own admin page) — the same page a tenant sees for themselves, just for someone else's account. Shows raw daily snapshots (last 90 days) and monthly rollups (kept indefinitely) per resource: web domains, mail accounts, tenant databases.

---

## Chapter 8: Packages and quotas

A package defines what an account is allowed to have — one limit per resource type (web domains, DNS zones, DNS records, mail domains, mailboxes, databases, cron jobs). A `null`/empty limit means unlimited; **no quota set at all for a resource type means that resource is completely blocked** for any account on that package (not unlimited — the opposite).

- **Packages → Create package**: name, description, and an active/inactive toggle (inactive packages don't appear in the account-creation dropdown, but existing accounts on one are unaffected).
- On a package's own edit page: update its name/description/active status, and a **Quotas** table — one row per resource type, showing whether it's currently **Blocked (not configured)**, **Unlimited**, or a specific number, with a number field to set a new value per row (leave it empty and save to make that resource unlimited).
- **Delete**: only possible while no account is actually on that package.

The quota table only offers the seven resource types a real `Create*` action in the codebase actually enforces a limit against. `memberships` is **not** one of them — nothing that creates a membership checks a quota, so a `memberships` quota field would silently do nothing if offered.

The default "Starter" package on a fresh install has **no quota rows configured**, meaning every resource type starts out blocked for it — worth fixing right after a fresh install, before creating any real accounts on it.

---

## Chapter 9: Rotating the application key and database password

The panel's `.env` holds `APP_KEY` (which decrypts every stored secret: backup keys, storage keys, database and mail passwords) and the database password. If anyone who should not have could have read that file, rotate both. Everyone is signed out by a key rotation.

**APP_KEY**, in the panel's directory:

1. Back up `.env`.
2. If `PASSKEYS_USER_HANDLE_SECRET` is not set, set it to the current `APP_KEY` value: passkey sign-in is derived from it, and a new key would silently stop every passkey from working. (If nobody has registered a passkey yet, any new random value will do.)
3. Set `APP_PREVIOUS_KEYS` to the current key and put a new key in `APP_KEY` (`php artisan key:generate --show` prints one without writing it).
4. `php artisan config:clear`, restart the queue worker, reload the panel's php-fpm.
5. `php artisan lesta:reencrypt-secrets`. It re-encrypts every stored secret with the new key, reports what it did per table, and must end without errors. It refuses to run while step 2 is missing.
6. Remove `APP_PREVIOUS_KEYS`, then clear the config and restart the worker and php-fpm again.

**The database password** (the panel's own database user, `lesta_app`): set a new one with `ALTER USER 'lesta_app'@'127.0.0.1' IDENTIFIED BY '<new>'` as root on the control-plane database, put it in `DB_PASSWORD` in `.env` and in `/etc/lesta/mariadb-control-plane-app.env`, then clear the config and restart the worker and php-fpm.

**A panel and tenant sites on one host** (the panel's own node): before agent 1.0.102, a tenant could read the panel's `.env` through a symbolic link in their site. After upgrading (Chapter 5, "Upgrading to agent 1.0.102") and running `lesta:nodes:resync-web-domains`, rotate both the application key and the database password as above. Then export the escrow file again.

### The panel's own user

The panel runs as the system user `lesta-panel`, not as the web server's `www-data`: its PHP pool, its queue worker and its scheduler. Only that user reads `.env` and `storage/`. The pool (`/etc/php/<version>/fpm/pool.d/lesta-panel.conf`, socket `/run/lesta-panel/php.sock`) runs only files inside the checkout and keeps its temp files in `storage/framework/tmp`. The web server still reads `public/` as `www-data` and connects to the pool's socket. Apache runs without the socket's folder (`/etc/systemd/system/apache2.service.d/lesta-panel-socket.conf`): a tenant's `.htaccess` can make Apache proxy to any socket `www-data` opens, with FastCGI parameters that would override the panel's `.env`, so only nginx, which serves the panel, reaches it.

`.install/scripts/install-panel-user.sh --apply` sets this up and can be run again at any time. On an install that ran as `www-data`, run it once:

```
sudo .install/scripts/install-panel-user.sh --apply --nginx-vhost /etc/nginx/sites-available/<the panel's file>
```

It creates the user, writes the pool, changes owners, points the one `fastcgi_pass` line of that file at the new socket and reloads nginx (it puts the file back if nginx refuses it), sets `User=lesta-panel` in a `lesta-queue*.service` of this checkout, moves the `schedule:run` line from the crontab of `www-data` to that of `lesta-panel`, runs `install-signer.sh` again because the signer admits one user, and renames the PHP version's stock `www` pool to `www.conf.disabled-by-lesta` when no web server file passes to it any more. Without `--nginx-vhost` it prints the line to change, and the panel answers with an error until you have changed it.

Afterwards, run artisan as the panel's user (`sudo -u lesta-panel php artisan ...`). A command run as root leaves root's files in `storage/`, which the panel then cannot write; `install-cp.sh` puts the owners right at its end, and so does another run of `install-panel-user.sh`.

### Queue workers and certificate orders

The panel has one queue worker, `lesta-queue-worker.service`, which sends operations to nodes, delivers webhooks and sends mail. A Let's Encrypt order takes minutes, but it holds no worker while it waits: it goes back in the queue and asks the node or the certificate authority again every few seconds. A worker of its own still keeps many orders placed at once apart from everything else:

1. Copy `/etc/systemd/system/lesta-queue-worker.service` to `lesta-queue-slow.service` and change its command to `ExecStart=/usr/bin/php <checkout>/artisan queue:work --queue=slow --sleep=5 --timeout=600` (`install-cp.sh` prints the unit).
2. `systemctl daemon-reload && systemctl enable --now lesta-queue-slow`.
3. Set `ACME_QUEUE=slow` in `.env`, then `php artisan optimize:clear` and restart both workers.

Until step 3 orders stay on the default queue, as before. Do step 3 only after the second worker runs: with `ACME_QUEUE=slow` and no worker for it, no certificate is issued.

**Sandbox.** The worker units `install-cp.sh` prints run with systemd hardening: the file system is read-only for them except `storage` and `bootstrap/cache` in the checkout, they get no new privileges, a private `/tmp`, no home folders and no devices. For a panel installed earlier, add the block to both units (the lines from `NoNewPrivileges=yes` to `RestrictAddressFamilies=...`, with your checkout in `ReadWritePaths`), then `systemctl daemon-reload` and restart the workers. If `PANEL_DISK` points outside `storage`, add that folder to `ReadWritePaths`.

A domain has one order at a time, however often it is saved. Orders are limited to `ACME_RATE_LIMIT_PER_HOUR` (20) in all and `ACME_RATE_LIMIT_PER_ACCOUNT_PER_HOUR` (5) for one account; an order over a limit waits in the queue and runs when there is room. A domain whose last order failed is left alone for `ACME_RETRY_AFTER_HOURS` (6) and uses none of the budget meanwhile. The daily renewal starts with the certificates that expire soonest.

With real nodes, a new website, mail domain, DNS zone, database or cron job goes only to a node that has sent a heartbeat in the last two minutes and whose capability for it shows **Running** (Chapter 5, "Declaring capabilities"). A capability that is **Not installed** or **Stopped** takes nothing new; what is already on the node keeps getting its changes. When no node qualifies, the customer sees "No server can take this right now". So after you declare a capability and run its installer, wait for the node's next heartbeat (about a minute) before the first resource is created.

### The panel's host name and proxies

The panel answers only for the host name in `APP_URL`. A request with another `Host` header gets a 400, because the panel builds the links it mails (a password reset among them) from the host it was asked for. If nodes, a monitoring check or people reach the panel under a second name or an IP address, list it in `.env` as `TRUSTED_HOSTS=name1,name2` (exact names) and run `php artisan optimize:clear`. Check before you upgrade that each node's `--control-plane-url` uses the `APP_URL` host or a listed one, or the node's requests will be refused.

Give nginx a catch-all server as well, so other names never reach PHP (`install-cp.sh` prints the full example):

```
server {
    listen 8443 ssl default_server;
    server_name _;
    ssl_reject_handshake on;
    return 444;
}
```

`TRUSTED_PROXIES` is empty by default (it was `127.0.0.1,::1`). nginx with FastCGI on the same host needs none. On a host that also serves customer sites, their PHP and cron jobs run on the loopback address and could otherwise present any client address to the login throttle. Set `TRUSTED_PROXIES` to the proxy's own address only when a separate reverse proxy sits in front of the panel. `X-Forwarded-Host` is never believed.

### Retention

The scheduler removes old rows every day. The times are in `.env`; the privacy page shows them to customers, so it follows what you set.

| Setting                          | Default | What it removes                                                                                                                                  |
| -------------------------------- | ------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| `RETENTION_OPERATION_DATA_HOURS` | 24      | What a finished operation read back from a node: file contents opened in the file manager, log lines. The operation row stays.                   |
| `RETENTION_OPERATIONS_DAYS`      | 90      | Finished operations. The newest operation of a resource that still exists is kept, because the resource's status is read from it.                |
| `RETENTION_CRON_EXECUTIONS_DAYS` | 30      | Cron job runs and their output.                                                                                                                  |
| `RETENTION_AUDIT_EVENTS_DAYS`    | 730     | Audit events, from the old end. The hash of the last removed event is kept as the chain's anchor, so `audit:verify-chain` still proves the rest. |
| `RETENTION_ACCESS_TOKENS_DAYS`   | 1       | Expired Adminer and webmail hand-off tokens.                                                                                                     |
| `RETENTION_FAILED_JOBS_DAYS`     | 30      | Failed queue jobs.                                                                                                                               |

Expired password reset tokens are cleared daily as well. The commands are `provisioning:prune`, `audit:prune`, `model:prune`, `queue:prune-failed` and `auth:clear-resets`; all can be run by hand. The first run after the upgrade removes everything older than the times above at once: on a panel with years of cron output, run `sudo -u lesta-panel php artisan model:prune --model='App\Models\CronJobExecution'` by hand at a quiet time.

What a node reads back, and a passkey-confirmed signature (which carries the signed payload), are stored encrypted with `APP_KEY`. `lesta:reencrypt-secrets` covers both.

Deleting an account also deletes the login of every member who has no other account and no node grant. The person deleting the account keeps theirs.

### Escrowing the secrets

Losing the panel's disk without these secrets means every backup is unreadable (each backup's key is stored encrypted with `APP_KEY`), every node refuses operations (they pin the signer's keys) and passkey sign-in stops working. Seal them into one encrypted file and keep it offline, after installing and again after every key rotation or signer key change. As root on the control-plane host, from the panel's directory:

```
sudo .install/scripts/escrow-panel-secrets.sh export --out /root/lesta-escrow.enc
```

It holds the panel's `.env`, `/etc/lesta/mariadb-control-plane-app.env`, the signer's keys (`/etc/lesta-signer`) and its passkeys (`/var/lib/lesta-signer`), as a tar with checksums, encrypted with AES-256 under a key derived from your passphrase (PBKDF2, 600 000 rounds), with an HMAC-SHA256 of the encrypted bytes in its header: a file changed after it was sealed is refused before anything is decrypted. The secrets go from tar to OpenSSL through a pipe and are never written anywhere in the clear; `verify` hashes them as they come out of the pipe. The script refuses to export without the panel's `.env`. It asks for the passphrase twice (or reads `--passphrase-file`), opens the file again to check it, and needs nothing but OpenSSL. A file sealed before 2026-12-15 has no header; it still opens, with a warning, and you should export a new one. Move the file off the host and keep the passphrase somewhere else. `escrow-panel-secrets.sh verify FILE` checks a kept file.

### Recovering the control plane's secrets

On a rebuilt control-plane host, after `install-cp.sh` and before `install-signer.sh`:

1. `sudo .install/scripts/escrow-panel-secrets.sh unpack FILE --to /root/escrow` (a new directory; nothing live is changed).
2. Copy `APP_KEY`, `APP_PREVIOUS_KEYS`, `PASSKEYS_USER_HANDLE_SECRET` and the `DB_*` lines from `/root/escrow/<panel dir>/.env` into the new `.env`, and the file `/root/escrow/etc/lesta/mariadb-control-plane-app.env` to `/etc/lesta/`.
3. Copy `/root/escrow/etc/lesta-signer` and `/root/escrow/var/lib/lesta-signer` into place, owned by `lesta-signer`, mode 0700, then run `install-signer.sh --apply`. It keeps the keys it finds.
4. Restore the control-plane database, clear the config, restart the worker and php-fpm, and delete `/root/escrow`.

---

### Logs, alerts and health

The panel logs to `storage/logs/laravel-<date>.log`, one file a day, and removes files older than `LOG_DAILY_DAYS` (14). `LOG_LEVEL` decides what is kept (`warning` in production). To be told about errors when they happen, name a second channel: `LOG_STACK=daily,slack`, `LOG_SLACK_WEBHOOK_URL=<address>` (any service that accepts Slack's incoming-webhook format) and `LOG_ALERT_LEVEL` (default `error`).

The dashboard of a provider admin has a **Panel status** line: the scheduler, each queue worker and the number of failed jobs. A red dot means nothing was heard for five minutes: check the crontab line of `lesta-panel` (scheduler) or `systemctl status lesta-queue-worker` (and `lesta-queue-slow`). List failed jobs with `sudo -u lesta-panel php artisan queue:failed` and run one again with `queue:retry <id>`.

`https://<panel>/up` answers 200 when the database answers and lesta-signer accepts a connection, 500 otherwise. Use it for outside monitoring. It does not see a stopped worker or scheduler; the dashboard does.

How long short-lived things stay valid is in `config/lifetimes.php`: `LIFETIME_ENROLLMENT_TOKEN_MINUTES` (30), `LIFETIME_IMPERSONATION_MINUTES` (60), `LIFETIME_PASSKEY_CHALLENGE_MINUTES` (2) and `LIFETIME_HANDOFF_SECONDS` (60).

### Storage for backup copies on a private address

A customer's own storage for backup copies must be on a public address: the form refuses a private one and the node refuses to connect to one. To use a storage service inside your own network, create the file `/etc/lesta/backup-allow-private-storage` on the nodes and set `BACKUP_STORAGE_ALLOWS_PRIVATE_ADDRESSES=true` in the panel's `.env`. Every customer can then name an internal address, so do this only where customers are trusted.

### Limits on changes in the panel

A signed-in user can make 240 changes a minute in the panel (every request that is not a read). Reads are not counted. A route with a limit of its own (sign-in, invitations, passkeys, backup uploads, a mail domain's Check now) keeps only that one. Over the limit the panel answers 429 until the minute has passed; the count is kept per user in the cache.

The audit log lists its pages with Newer and Older and does not count the table, so it shows no total.

## Chapter 10: Legal pages and cookie consent

The panel serves public `/privacy`, `/terms` and `/cookies` pages, linked from every footer. They show your business details from the `.env` file, and print "not configured" for anything left empty:

`LEGAL_COMPANY_NAME`, `LEGAL_REGISTRATION_NUMBER`, `LEGAL_VAT_NUMBER`, `LEGAL_ADDRESS`, `LEGAL_CONTACT_EMAIL`, `LEGAL_PRIVACY_EMAIL`, `LEGAL_GOVERNING_LAW`, `LEGAL_UPDATED_AT`.

Set them, then run `php artisan config:cache`. The page texts are drafts: have them reviewed before you rely on them. A cookie banner asks visitors about the theme and sidebar preference cookies; declining stores nothing. Fonts are served from the panel itself and the panel loads no third-party scripts. Outgoing mail carries a footer with the privacy link.

---

## Chapter 11: Running list of gaps

1. There is no picker for which capabilities `install-selected.sh` has already detected versus what you still need to declare by hand, declaring a capability in the admin app is always a separate, manual step from actually installing it on the server (see the Installation Guide). Installing a service from the panel is not possible; uninstalling is (Chapter 5).
2. Resellers cannot create new accounts themselves (by design, deferred).
3. The API covers reading and changing every account resource and the platform administration in the API Guide's Chapter 5; adding and enrolling nodes, whole-node restores and members stay in the panel. The two permissions added with the audit log and webhooks (`audit_events.view_any`, `webhooks.manage`) are given to the full administrator role automatically; a custom role needs them ticked.
4. Agent upgrades run one node at a time; there is no "upgrade all nodes" button and no per-node history page beyond the recent operations list. Nodes on agent 1.0.100 or older need one installer run from an updated checkout before the panel can upgrade them, and a release has to be signed offline before the panel offers it.
5. If you ever need an admin with narrower platform permissions than "everything" but don't want to build a custom role by hand through the UI, there's no bulk/preset option — every custom role starts from an empty permission set.
