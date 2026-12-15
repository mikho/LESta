---
paths:
  - 'agent/internal/capability/**'
---

# Capability

## No setgid inside the appliers: set groups explicitly
The root appliers run without CAP_FSETID, so the kernel silently drops a setgid bit they set (no error). Never rely on setgid directories to pass a group down: chown the file (before renaming it into place) and any folder you create to the group that must read it. Found 2026-10-31: cron logs and sidecars came out root-owned and unreadable. Also: a directory a tenant owns may hold symlinks or FIFOs; open files there with O_NOFOLLOW (and O_NONBLOCK) and check it is a regular file.

## File-fragment capabilities build on internal/capability/fragment
nginx, apache, bind9, phpfpm and identity keep one *.conf fragment per resource in a glob-included directory and share internal/capability/fragment for it: Dir (staging dotfile, ActivateLive, RemoveLive), SyntheticConfig (the scratch copy a candidate is validated against), PollUntil/WaitDial, Reload and Results (envelopes, ValidationError). A new fragment capability uses it instead of copying those; the apply orchestration (applyGeneration, recoverFromFailure) stays per capability on purpose, the rollback strategies differ. Expose dir() and results() as methods derived from cfg, never stored fields: the internal tests build the capability structs as literals without New().

## A payload change needs a rebuilt lesta-signer
lesta-signer runs each capability's ValidatePayload (through internal/catalog) before it signs. When a capability's payload fields change, rebuild agent/dist/lesta-signer-linux-amd64 together with the agent, update its .sha256, and rerun install-signer.sh on the panel host. Otherwise the old signer refuses the new payload. Found 2026-12-04 with the node.agent-upgrade.v1 payload.

## Web templates keep the tenant symlink rule
Every nginx template that serves a tenant docroot sets `disable_symlinks if_not_owner from=$document_root;` next to `root`, and apache's php.conf.tmpl keeps `AllowOverride ... Options=Indexes,MultiViews,SymLinksIfOwnerMatch` (never All, never FollowSymLinks). nginx and Apache read as www-data, which can read the panel's .env on a shared host; without this a tenant link served it (audit 2026-12, Critical). After changing a template, existing sites only get it through `php artisan lesta:nodes:resync-web-domains`.

## A PHP pool's open_basedir is the tenant boundary on Apache: no shared /tmp, no PHP_VALUE
Apache connects to every pool socket as www-data, and a tenant's .htaccess can pick another pool with RewriteRule [H=], [P] or AddType (proven on VM 102, 2026-12-15); those directives cannot be taken away. What holds is the pool: open_basedir is the docroot plus the site's own domains/<id>/tmp (nginx.ensureDocroot creates it), never /tmp or any folder another tenant can write, and php.conf.tmpl keeps `ProxyFCGISetEnvIf "true" !PHP_VALUE` and `!PHP_ADMIN_VALUE`, without which a request lifts open_basedir. AllowOverride stays without FileInfo; add a directive to AllowOverrideList only if it cannot name a handler. The installer-written pools (adminer, webmail) follow the same rule. TestHtaccessCannotReachAnotherPoolOrChangeAPoolsSettings guards it.

## Archive entries are written through os.Root, never by joined paths
A restore that runs as root writes each entry through an os.Root opened on the destination, and checks with Lstat that every path component is a real folder (backup.extractEntry, mkdirInRoot). A lexical check of the name or link target is not enough: an archive can create a link and then write through it (audit 2026-12, C-01, wrote two levels above the mail folder). Never use the uid or gid an archive names; the mail part is owned by the mail root's owner and restores no links.

## A sandboxed capability cannot call systemctl: go through the service helper
The default, identity, tenant and backup applier units cannot reach D-Bus or /run/systemd, so systemctl, systemd-run and busctl fail there. To reload or restart a service, take the command from config and set it in cmd/lesta-agent/applier.go with serviceCommand(action, unit) (it runs `lesta-agent service ...`, which asks lesta-service-helper). A new unit or action must be added to the list in agent/internal/servicehelper, with a test. Only the maintenance instance may call systemd directly. A new capability goes in agent/internal/registry first; docs/protocol/capabilities.json is generated from it (`go run ./cmd/lesta-agent capabilities`).

## Root code that writes names it was given uses safepath
Anything that runs as root and creates files from an archive entry or a tenant-chosen path writes through agent/internal/safepath (os.Root, no link followed), never filepath.Join plus os.OpenFile. Code that acts on a tenant's own tree runs under fsid.RunAs instead. Run the Go suite on VM 102 as the user lestatest, not root: as root about 30 tests fail on the host (MariaDB, mail owner, nginx harness).

## Apache behind nginx binds and probes loopback, not the payload's address
In the "both" web profile apache2 listens on 127.0.0.1:8080 only (apache/install.sh) and nginx proxies there. apache.Config.ListenIP (set by apacheListenIPForProfile in cmd/lesta-agent/main.go) replaces the payload's ip_address for the vhost and every health check; use c.listenIP(payload.IPAddress), never payload.IPAddress directly. Until 2026-12-15 the vhost was bound to the public address: the health check hung until the daemon's 60 s timeout and no request matched the site. The installer self-test and CI did not see it because they send 127.0.0.1 as the address; a real panel sends the node's public one.
