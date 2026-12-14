package applier

import "testing"

func TestApplierUnitsAreFoundByTheirControlGroup(t *testing.T) {
	for raw, want := range map[string]bool{
		"0::/system.slice/lesta-applier-tenant.service\n":            true,
		"0::/system.slice/lesta-applier.service\n":                   true,
		"12:pids:/system.slice/lesta-applier-backup.service\n0::/\n": true,
		"0::/user.slice/user-0.slice/session-4.scope\n":              false,
		"0::/system.slice/lesta-agent-daemon.service\n":              false,
		"0::/system.slice/lesta-agent-rollback.service\n":            false,
		"0::/system.slice/not-lesta-applier.service.d/x\n":           false,
		"0::/system.slice/run-u12.service\n":                         false,
	} {
		if got := inApplierCgroup(raw); got != want {
			t.Errorf("%q: got %v, want %v", raw, got, want)
		}
	}
}
