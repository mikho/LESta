package agentupgrade

import (
	"os"
	"path/filepath"
	"testing"
)

// Audit 2026-12, H-03: a unit written before 1.0.102 may write the upgrade marker.
func TestOutdatedApplierUnitsNamesSandboxedUnitsThatMayWriteTheAgentFolder(t *testing.T) {
	dir := t.TempDir()

	for name, content := range map[string]string{
		"lesta-applier.service":             "[Service]\nReadOnlyPaths=-/var/lib/lesta/agent -/var/lib/lesta/applier -/etc/systemd\n",
		"lesta-applier-backup.service":      "[Service]\nReadOnlyPaths=-/var/lib/lesta/agent/bin -/etc/systemd\n",
		"lesta-applier-tenant.service":      "[Service]\nProtectSystem=strict\n",
		"lesta-applier-maintenance.service": "[Service]\nProtectHome=yes\n",
		"lesta-agent-daemon.service":        "[Service]\n",
	} {
		if err := os.WriteFile(filepath.Join(dir, name), []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}

	got := outdatedApplierUnits(dir)

	if len(got) != 2 || got[0] != "lesta-applier-backup.service" || got[1] != "lesta-applier-tenant.service" {
		t.Fatalf("expected the backup and tenant units, got %v", got)
	}

	if got := outdatedApplierUnits(t.TempDir()); len(got) != 0 {
		t.Fatalf("a node without applier units has none outdated, got %v", got)
	}
}
