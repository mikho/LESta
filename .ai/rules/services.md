---
paths:
  - '.install/services/**'
---

# Services

## The shared first phase lives in lib/bootstrap.sh
Every leaf installer sources lib/bootstrap.sh right after lib/checkpoint.sh. The service installers and agent-daemon call bootstrap_base from there (the lesta group, the lesta-agent user, /etc/lesta, /var/lib/lesta and /var/log/lesta, a CA refresh, the bootstrap_base checkpoint); adminer and webmail call only ensure_lesta_group. Do not paste a local copy of either back into an installer (they were byte-identical in eight and eleven installers until 2026-11-12). Service-specific additions go in their own function called right after bootstrap_base in main, as php-fpm's bootstrap_php_fpm_selftest_group does.

## PHP comes from packages.sury.org, never the ondrej/php PPA
The ondrej/php Launchpad PPA was frozen in November 2026 and its renamed Release Label makes apt-get update fail on any node still listing it. PHP versions beside Ubuntu's own come from packages.sury.org/php, pinned by lib/bootstrap.sh's ensure_sury_php_repo (key 15058500A0235D97F5D10063B188E2B695BD4743, expires 2028-02-04). Every installer that runs apt-get update calls retire_ondrej_php_ppa <capability> right before it (adminer, webmail, mariadb, php-fpm today); a new one must too.

## A node carries only what its services need
Every apt-get install passes --no-install-recommends (validate-contract.mjs fails CI otherwise); a recommended package a service really needs is named on the install line, as mail's ANTISPAM_PACKAGES names libmail-spf-perl and gnupg. A heavy optional part is an installer flag plus a node capability with a presence marker, off on a new node, like mail's --antivirus/--antispam (ClamAV alone is about 1 GB). Every memory default a service gets (MariaDB caches, PHP-FPM pm, spamd children) carries a comment with its reason. OS services are only ever disabled in lib/bootstrap.sh, never purged, with one exception the user decided on 2026-11-26: snapd is purged and pinned away (/etc/apt/preferences.d/lesta-no-snapd) when no snap is installed, since its socket starts it again. Measurements are in the vault's Minimal memory footprint item (2026-11-19).

## Sandboxed appliers write only their own StateDirectory
lib/applier.sh keeps /var/lib/lesta/agent and /var/lib/lesta/applier read-only in every sandboxed instance; each writes only /var/lib/lesta/applier/<instance> (StateDirectory, the more specific path wins). Put new per-instance state there (replay record, receipts), never in a shared folder, and never add /var/lib/lesta/agent to an applier_allow_paths drop-in: a sandboxed instance could then forge the upgrade marker or confirmation. The unsandboxed maintenance instance alone writes the upgrade marker. Appliers also refuse unsigned operations from any process in a lesta-applier*.service cgroup.

## The agent-daemon installer rewrites every applier unit
A change to the sandbox in lib/applier.sh reaches a unit only when that unit is written again. agent-daemon/install.sh ends with applier_refresh_units, which rewrites every lesta-applier*.service on the node (default, backup, any later one) and keeps the drop-ins; 1.0.102 missed the backup unit because it listed instances by hand. The agent refuses a panel upgrade (applier_units_outdated) while a sandboxed unit lacks /var/lib/lesta/agent in ReadOnlyPaths, so do not rename that line without changing agentupgrade.outdatedApplierUnits.

## Applier sandboxes come from lib/applier-sandbox.conf
An installer never lists writable paths, Linux capabilities or system call groups of its own: it calls applier_apply_sandbox <drop-in> (or applier_setup_tenant_instance / applier_setup_backup_instance), which reads .install/lib/applier-sandbox.conf. Add or change a line there. .install/scripts/check-applier-units.sh compares a node's units and drop-ins with that file and lib/applier.sh; CI runs it in installer-scenarios (Scenario 32) and it must stay green. applier_render_unit prints the base unit and must change nothing, the check calls it.

## A protected path in applier-sandbox.conf must not cover a folder the capability writes
Before adding a `protect` line to .install/lib/applier-sandbox.conf, list every folder the instance's capabilities write in production (the *ProductionConfig functions in agent/cmd/lesta-agent/main.go). 1.0.102 protected all of /etc/ssh in the identity instance and every SFTP Match block write (/etc/ssh/sshd_config.d/lesta.d) failed on real nodes until 2026-12-15; unit tests and CI did not see it because they do not run the capability inside the unit. A folder below a protected one is opened by listing it under `paths` (the longest path wins). TestIdentityInstanceMayWriteWhereTheCapabilityWrites (agent/cmd/lesta-agent/main_test.go) checks the identity instance; after a sandbox change, run one real operation per touched capability on a lab node.
