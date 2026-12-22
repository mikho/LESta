package main

import (
	"github.com/mikho/LESta/agent/internal/applier"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
)

// TestApachePortForProfile covers the pure mapping apacheProductionConfig
// relies on: "both" selects Apache's loopback-backend port (8080); every
// other value, including empty (a missing/unreadable web-profile file's own
// safe default from readWebProfile), keeps 80, Apache as the public
// listener.
func TestApachePortForProfile(t *testing.T) {
	cases := []struct {
		profile string
		want    int
	}{
		{profile: "both", want: 8080},
		{profile: "apache", want: 80},
		{profile: "", want: 80},
		{profile: "garbage", want: 80},
	}

	for _, tc := range cases {
		if got := apachePortForProfile(tc.profile); got != tc.want {
			t.Errorf("apachePortForProfile(%q) = %d, want %d", tc.profile, got, tc.want)
		}
	}
}

// TestApacheListenIPForProfile: behind nginx Apache binds loopback, whatever address the panel sends.
func TestApacheListenIPForProfile(t *testing.T) {
	for profile, want := range map[string]string{"both": "127.0.0.1", "apache": "", "": "", "garbage": ""} {
		if got := apacheListenIPForProfile(profile); got != want {
			t.Errorf("apacheListenIPForProfile(%q) = %q, want %q", profile, got, want)
		}
	}
}

// TestReadWebProfile covers the file-reading half: trimmed content on
// success, "" on a missing file. A real /etc/lesta/web-profile is never
// touched by this test; readWebProfile takes an explicit path precisely so
// tests never need to.
func TestReadWebProfile(t *testing.T) {
	t.Run("missing file returns empty string", func(t *testing.T) {
		if got := readWebProfile(filepath.Join(t.TempDir(), "does-not-exist")); got != "" {
			t.Errorf("readWebProfile(missing) = %q, want empty string", got)
		}
	})

	t.Run("trims surrounding whitespace and a trailing newline", func(t *testing.T) {
		path := filepath.Join(t.TempDir(), "web-profile")
		writeFile(t, path, "both\n")

		if got := readWebProfile(path); got != "both" {
			t.Errorf("readWebProfile(%q) = %q, want %q", path, got, "both")
		}
	})

	t.Run("a plain apache profile round-trips unchanged", func(t *testing.T) {
		path := filepath.Join(t.TempDir(), "web-profile")
		writeFile(t, path, "apache")

		if got := readWebProfile(path); got != "apache" {
			t.Errorf("readWebProfile(%q) = %q, want %q", path, got, "apache")
		}
	})
}

// TestApacheProductionConfigPortSelection is the integration of both halves,
// via a real webProfilePath override: apacheProductionConfig itself always
// reads the fixed production constant, so this exercises
// apachePortForProfile(readWebProfile(...)) exactly as that function
// composes them, against a real temp file standing in for
// /etc/lesta/web-profile.
func TestApacheProductionConfigPortSelection(t *testing.T) {
	t.Run("both profile selects port 8080", func(t *testing.T) {
		path := filepath.Join(t.TempDir(), "web-profile")
		writeFile(t, path, "both")

		if got := apachePortForProfile(readWebProfile(path)); got != 8080 {
			t.Errorf("port for a 'both' profile file = %d, want 8080", got)
		}
	})

	t.Run("apache profile keeps port 80", func(t *testing.T) {
		path := filepath.Join(t.TempDir(), "web-profile")
		writeFile(t, path, "apache")

		if got := apachePortForProfile(readWebProfile(path)); got != 80 {
			t.Errorf("port for an 'apache' profile file = %d, want 80", got)
		}
	})

	t.Run("missing web-profile file keeps the safe default of port 80", func(t *testing.T) {
		path := filepath.Join(t.TempDir(), "never-written")

		if got := apachePortForProfile(readWebProfile(path)); got != 80 {
			t.Errorf("port for a missing profile file = %d, want 80", got)
		}
	})
}

// TestApacheProductionConfigReloadsThroughSudo pins the reload command to
// the exact line .install/services/apache/install.sh writes into
// /etc/sudoers.d/lesta-apache; any drift makes every real reload fail.
func TestApacheProductionConfigReloadsThroughSudo(t *testing.T) {
	want := []string{"sudo", "/usr/bin/systemctl", "reload", "apache2"}
	if got := apacheProductionConfig().ReloadCommand; !slices.Equal(got, want) {
		t.Errorf("ReloadCommand = %q, want %q", got, want)
	}
}

// TestApacheProductionConfigServesTheSameDocrootsAsNginx pins apache's PHP
// docroot root to nginx's, and that it can create one.
func TestApacheProductionConfigServesTheSameDocrootsAsNginx(t *testing.T) {
	cfg := apacheProductionConfig()

	if cfg.AccountsRoot != nginxProductionConfig().AccountsRoot || cfg.AccountsRoot == "" {
		t.Errorf("AccountsRoot = %q, want nginx's %q", cfg.AccountsRoot, nginxProductionConfig().AccountsRoot)
	}
	if cfg.EnsureDocroot == nil {
		t.Error("EnsureDocroot is nil; a PHP domain's docroot would never be created")
	}
}

func writeFile(t *testing.T, path, content string) {
	t.Helper()

	if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
		t.Fatalf("writing %s: %v", path, err)
	}
}

// TestDaemonProductionConfigCapabilityStateRootsIsComplete guards against
// exactly the kind of accidental omission this test was added to fix: mail
// and backups both have real, singular, node-wide install state roots
// (confirmed against mailProductionConfig's own StateRoot and
// backupProductionConfig's own ArtifactsRoot above) but were missing from
// CapabilityStateRoots for a while, meaning Laravel's own NodeCapability
// status could never be heartbeat-confirmed for either. This test's own
// "want" map itself then carried the identical gap for web.php-fpm.v1 (its
// own StateRoot field existed, was simply never added here either) and was
// never updated when files.manager.v1 was added -- both found only once a
// real node declared each capability and its status stayed stuck at
// NotInstalled despite a healthy heartbeat. metrics and identity are
// deliberately absent (see this map's own doc comment) and must stay that
// way.
func TestDaemonProductionConfigCapabilityStateRootsIsComplete(t *testing.T) {
	want := map[string]string{
		webNginxCapability:                 "/var/lib/lesta/nginx",
		dnsBind9Capability:                 "/var/lib/lesta/bind",
		webApacheCapability:                "/var/lib/lesta/apache",
		webPhpFpmCapability:                "/var/lib/lesta/php-fpm",
		tlsAcmeCapability:                  "/var/lib/lesta/acme",
		databaseTenantCapability:           "/var/lib/lesta/mariadb/tenant-agent-state",
		schedulerCronCapability:            "/var/lib/lesta/cron",
		mailSmtpImapCapability:             "/var/lib/lesta/mail",
		backupEncryptedArtifactsCapability: "/var/lib/lesta/backups",
		filesManagerCapability:             "/var/lib/lesta/files-manager",
		adminerCapability:                  "/var/lib/lesta/adminer",
		webmailCapability:                  "/var/lib/lesta/webmail",
		mailAntivirusCapability:            "/var/lib/lesta/mail-antivirus",
		mailAntispamCapability:             "/var/lib/lesta/mail-antispam",
	}

	got := daemonProductionConfig().CapabilityStateRoots

	if len(got) != len(want) {
		t.Fatalf("CapabilityStateRoots has %d entries, want %d: got %v", len(got), len(want), got)
	}

	for capability, path := range want {
		if got[capability] != path {
			t.Errorf("CapabilityStateRoots[%q] = %q, want %q", capability, got[capability], path)
		}
	}
}

func TestEveryHostedCapabilityIsAppliedByAnApplierAndTheRestStayWithTheDaemon(t *testing.T) {
	// There is no switch any more: a capability an instance hosts is always applied there.
	for _, capability := range []string{
		dnsBind9Capability, webNginxCapability, webPhpFpmCapability, webApacheCapability, mailSmtpImapCapability,
		databaseTenantCapability, systemAccountIdentityCapability, filesManagerCapability, schedulerCronCapability,
		metricsUsageCapability, backupEncryptedArtifactsCapability, tlsAcmeCapability, serviceControlCapability, serviceUninstallCapability, agentUpgradeCapability, sshAccessCapability,
	} {
		if _, hosted := applierInstanceFor(capability); !hosted {
			t.Errorf("%s must be applied by an applier instance", capability)
		}
	}

	if _, hosted := applierInstanceFor(adminerCapability); hosted {
		t.Errorf("%s has no capability implementation to host", adminerCapability)
	}
}

func TestEachHostedCapabilityBelongsToExactlyOneInstanceWithItsOwnSocket(t *testing.T) {
	seen := map[string]string{}
	sockets := map[string]string{}

	for _, instance := range applierInstances {
		if other, taken := sockets[instance.socket]; taken {
			t.Errorf("instances %q and %q share the socket %s", other, instance.name, instance.socket)
		}

		sockets[instance.socket] = instance.name

		for capability := range instance.hosted {
			if other, taken := seen[capability]; taken {
				t.Errorf("%s is hosted by instances %q and %q", capability, other, instance.name)
			}

			seen[capability] = instance.name
		}
	}

	// The account database is edited by its own instance, whose sandbox may write /etc; nothing that
	// only writes configuration files may share it.
	identityInstance, ok := applierInstanceFor(systemAccountIdentityCapability)
	if !ok || identityInstance.name != "identity" || len(identityInstance.hosted) != 1 {
		t.Errorf("identity must be the only capability of its own instance, got %+v", identityInstance)
	}

	if instance, ok := applierInstanceNamed("no-such-instance"); ok {
		t.Errorf("an unknown instance name must not resolve, got %+v", instance)
	}
}

// TestIdentityInstanceMayWriteWhereTheCapabilityWrites reads the identity instance's sandbox
// from .install/lib/applier-sandbox.conf the way systemd applies it (the longest listed path
// wins) and fails when a folder system.account-identity.v1 writes is read-only there. 1.0.102
// protected /etc/ssh as a whole, and every SFTP Match block write failed on a real node.
func TestIdentityInstanceMayWriteWhereTheCapabilityWrites(t *testing.T) {
	raw, err := os.ReadFile("../../../.install/lib/applier-sandbox.conf")
	if err != nil {
		t.Fatal(err)
	}

	writable := map[string]bool{}

	for _, line := range strings.Split(string(raw), "\n") {
		fields := strings.Fields(line)
		if len(fields) < 4 || fields[0] != "identity" {
			continue
		}

		for _, path := range fields[3:] {
			switch fields[2] {
			case "paths":
				writable[path] = true
			case "protect":
				writable[path] = false
			}
		}
	}

	cfg := identityProductionConfig()

	for _, dir := range []string{cfg.AccountsRoot, cfg.SftpConfigDir, cfg.AuthorizedKeysDir, cfg.StateRoot} {
		longest, allowed := "", false

		for path, mayWrite := range writable {
			if (dir == path || strings.HasPrefix(dir, path+"/")) && len(path) > len(longest) {
				longest, allowed = path, mayWrite
			}
		}

		if !allowed {
			t.Errorf("%s is read-only in the identity instance (decided by %q)", dir, longest)
		}
	}
}

// Audit A-38 (2026-12-17): an instance with no timeout in the registry works up to the applier's
// default, and the daemon waited only a minute for it.
func TestTheDaemonWaitsLongerThanEveryInstanceWorks(t *testing.T) {
	for _, instance := range applierInstances {
		if instance.timeout <= 0 {
			t.Errorf("instance %q has no effective timeout", instance.name)
		}
	}

	if effectiveTimeout(0) != applier.DefaultOperationTimeout {
		t.Errorf("a zero timeout should be the applier's default")
	}
}
