package agentupgrade

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

func (f *fixture) observe(version string) protocol.ResultEnvelope {
	raw, _ := json.Marshal(map[string]string{"version": version})

	return f.apply(protocol.OperationEnvelope{
		ProtocolVersion: "1", Capability: "node.agent-upgrade.v1", Operation: protocol.OperationObserve,
		ResourceID: "00000000-0000-4000-8000-000000000001", DesiredStateVersion: 1, IdempotencyKey: "observe" + version + time.Now().String(),
		CorrelationID: "00000000-0000-4000-8000-000000000002", Payload: raw,
	})
}

func writeMarker(t *testing.T, dir string, marker Marker) {
	t.Helper()
	must(t, os.WriteFile(filepath.Join(dir, "upgrade-pending"), marker.Encode(), 0o644))
}

func TestTheNewVersionConfirmsItsUpgradeWhenThePanelObservesIt(t *testing.T) {
	f := newFixture(t)
	writeMarker(t, f.dir, Marker{From: "1.0.88", To: "1.0.89", ToSHA256: strings.Repeat("a", 64), At: time.Now()})

	res := f.observe("1.0.89")
	if res.Status != protocol.StatusApplied || !strings.Contains(string(res.Data), `"confirmed":true`) {
		t.Fatalf("got %s %+v %s", res.Status, res.Errors, res.Data)
	}

	confirmed, _ := os.ReadFile(filepath.Join(f.dir, "upgrade-confirmed"))
	if string(confirmed) != "version=1.0.89\n" {
		t.Fatalf("confirmation %q", confirmed)
	}
}

func TestAnObserveConfirmsNothingWhileAnAgentUnitIsDown(t *testing.T) {
	f := newFixture(t)
	f.inactive = "lesta-applier-tenant"
	writeMarker(t, f.dir, Marker{From: "1.0.88", To: "1.0.89", ToSHA256: strings.Repeat("a", 64), At: time.Now()})

	res := f.observe("1.0.89")
	if res.Status != protocol.StatusFailed || res.Errors[0].Code != "units_not_running" || !strings.Contains(res.Errors[0].Message, "lesta-applier-tenant") {
		t.Fatalf("got %s %+v", res.Status, res.Errors)
	}

	if _, err := os.Stat(filepath.Join(f.dir, "upgrade-confirmed")); err == nil {
		t.Fatal("a confirmation was written")
	}
}

func TestAnObserveWithoutAWaitingUpgradeConfirmsNothing(t *testing.T) {
	f := newFixture(t)

	res := f.observe("1.0.89")
	if res.Status != protocol.StatusApplied || !strings.Contains(string(res.Data), `"confirmed":false`) {
		t.Fatalf("got %s %+v %s", res.Status, res.Errors, res.Data)
	}

	// A marker for another version is not this version's to confirm.
	writeMarker(t, f.dir, Marker{From: "1.0.89", To: "1.0.90", ToSHA256: strings.Repeat("a", 64), At: time.Now()})

	if res := f.observe("1.0.89"); !strings.Contains(string(res.Data), `"confirmed":false`) {
		t.Fatalf("data %s", res.Data)
	}

	if _, err := os.Stat(filepath.Join(f.dir, "upgrade-confirmed")); err == nil {
		t.Fatal("a confirmation was written")
	}
}

func TestAnObserveForAnotherVersionOrWithMoreFieldsIsRefused(t *testing.T) {
	f := newFixture(t)
	writeMarker(t, f.dir, Marker{From: "1.0.88", To: "1.0.89", ToSHA256: strings.Repeat("a", 64), At: time.Now()})

	if res := f.observe("1.0.90"); res.Status != protocol.StatusRejected || res.Errors[0].Code != "version_mismatch" {
		t.Fatalf("got %s %+v", res.Status, res.Errors)
	}

	for raw, code := range map[string]string{
		`{"version":"1.0.89","release_url":"https://x/agent/v1/agent-release"}`: "invalid_payload",
		`{"version":"1.0.089"}`: "invalid_version",
	} {
		assertCode(t, raw, ValidatePayload(protocol.OperationObserve, validateResourceID, json.RawMessage(raw)), code)
	}

	if _, err := os.Stat(filepath.Join(f.dir, "upgrade-confirmed")); err == nil {
		t.Fatal("a confirmation was written")
	}
}

type checkFixture struct {
	t         *testing.T
	dir       string
	now       time.Time
	systemctl []string
	logs      []string
	enabled   map[string]bool
}

func newCheckFixture(t *testing.T) *checkFixture {
	t.Helper()

	c := &checkFixture{t: t, dir: t.TempDir(), now: time.UnixMilli(1_800_000_000_000), enabled: map[string]bool{"lesta-applier": true, "lesta-agent-daemon": true, "lesta-applier-maintenance": true}}
	must(t, os.WriteFile(filepath.Join(c.dir, "lesta-agent"), []byte("new"), 0o755))
	must(t, os.WriteFile(filepath.Join(c.dir, "lesta-agent.previous"), []byte("old"), 0o755))

	return c
}

func (c *checkFixture) mark(age time.Duration) {
	sum := sha256.Sum256([]byte("new"))
	writeMarker(c.t, c.dir, Marker{From: "1.0.89", To: "1.0.90", ToSHA256: hex.EncodeToString(sum[:]), At: c.now.Add(-age)})
}

// confirm writes the confirmation of 1.0.90 as if it had been written at the given time.
func (c *checkFixture) confirm(at time.Time) {
	path := filepath.Join(c.dir, "upgrade-confirmed")
	must(c.t, os.WriteFile(path, confirmationText("1.0.90"), 0o644))
	must(c.t, os.Chtimes(path, at, at))
}

func (c *checkFixture) run() string {
	c.t.Helper()

	outcome, err := c.check()
	if err != nil {
		c.t.Fatal(err)
	}

	return outcome
}

func (c *checkFixture) check() (string, error) {
	return Checker{
		BinaryPath: filepath.Join(c.dir, "lesta-agent"), MarkerPath: filepath.Join(c.dir, "upgrade-pending"), ConfirmPath: filepath.Join(c.dir, "upgrade-confirmed"),
		Now: func() time.Time { return c.now },
		Systemctl: func(args ...string) error {
			c.systemctl = append(c.systemctl, strings.Join(args, " "))
			if args[0] == "is-enabled" && !c.enabled[args[2]] {
				return os.ErrNotExist
			}

			return nil
		},
		Log: func(line string) { c.logs = append(c.logs, line) },
	}.Run()
}

const stopTimer = "--no-block stop lesta-agent-rollback.timer"

// changes is what systemctl was asked to do, without the is-enabled questions.
func (c *checkFixture) changes() string {
	var changes []string

	for _, call := range c.systemctl {
		if !strings.HasPrefix(call, "is-enabled") {
			changes = append(changes, call)
		}
	}

	return strings.Join(changes, ";")
}

func (c *checkFixture) file(name string) string {
	raw, err := os.ReadFile(filepath.Join(c.dir, name))
	if err != nil {
		return "<none>"
	}

	return string(raw)
}

func TestUpdateCheckWithoutAMarkerDoesNothing(t *testing.T) {
	c := newCheckFixture(t)

	if outcome := c.run(); outcome != OutcomeNone || c.changes() != stopTimer || c.file("lesta-agent") != "new" {
		t.Fatalf("outcome %s systemctl %v", outcome, c.systemctl)
	}
}

func TestUpdateCheckWaitsUntilTheNewVersionHasHadItsTime(t *testing.T) {
	c := newCheckFixture(t)
	c.mark(time.Minute)

	if outcome := c.run(); outcome != OutcomeTooEarly || len(c.systemctl) != 0 || c.file("upgrade-pending") == "<none>" {
		t.Fatalf("outcome %s systemctl %v", outcome, c.systemctl)
	}
}

func TestUpdateCheckKeepsAConfirmedUpgrade(t *testing.T) {
	c := newCheckFixture(t)
	c.mark(RollbackDelay)
	c.confirm(c.now.Add(-time.Minute))

	if outcome := c.run(); outcome != OutcomeConfirmed || c.changes() != stopTimer || c.file("lesta-agent") != "new" {
		t.Fatalf("outcome %s systemctl %v", outcome, c.systemctl)
	}

	if c.file("upgrade-pending") != "<none>" || c.file("upgrade-confirmed") != "<none>" {
		t.Fatal("the marker or confirmation was left")
	}

	if len(c.logs) != 1 || c.logs[0] != "event=upgrade_confirmed from=1.0.89 to=1.0.90" {
		t.Fatalf("logs %v", c.logs)
	}
}

func TestUpdateCheckRollsBackAnUnconfirmedUpgrade(t *testing.T) {
	for name, confirmation := range map[string]string{"none": "", "another version": "version=1.0.89\n"} {
		c := newCheckFixture(t)
		c.mark(RollbackDelay)

		if confirmation != "" {
			must(t, os.WriteFile(filepath.Join(c.dir, "upgrade-confirmed"), []byte(confirmation), 0o644))
		}

		if outcome := c.run(); outcome != OutcomeRolledBack || c.file("lesta-agent") != "old" {
			t.Fatalf("%s: outcome %s binary %q", name, outcome, c.file("lesta-agent"))
		}

		want := "stop lesta-applier-maintenance;stop lesta-agent-daemon;stop lesta-applier;start lesta-applier;start lesta-agent-daemon;start lesta-applier-maintenance;" + stopTimer
		if c.changes() != want {
			t.Fatalf("%s: systemctl %v", name, c.changes())
		}

		if c.file("upgrade-pending") != "<none>" || c.file("upgrade-confirmed") != "<none>" {
			t.Fatalf("%s: the marker or confirmation was left", name)
		}

		if len(c.logs) != 1 || c.logs[0] != "event=upgrade_rolled_back from=1.0.89 to=1.0.90" {
			t.Fatalf("%s: logs %v", name, c.logs)
		}
	}
}

func TestUpdateCheckLeavesABinaryAnInstallerReplaced(t *testing.T) {
	c := newCheckFixture(t)
	c.mark(RollbackDelay)
	must(t, os.WriteFile(filepath.Join(c.dir, "lesta-agent"), []byte("installed"), 0o755))

	if outcome := c.run(); outcome != OutcomeReplaced || c.changes() != stopTimer || c.file("lesta-agent") != "installed" || c.file("upgrade-pending") != "<none>" {
		t.Fatalf("outcome %s systemctl %v", outcome, c.systemctl)
	}
}

func TestUpdateCheckRollsBackWhenTheNewBinaryIsGone(t *testing.T) {
	c := newCheckFixture(t)
	c.mark(RollbackDelay)
	must(t, os.Remove(filepath.Join(c.dir, "lesta-agent")))

	if outcome := c.run(); outcome != OutcomeRolledBack || c.file("lesta-agent") != "old" || c.file("upgrade-pending") != "<none>" {
		t.Fatalf("outcome %s binary %q", outcome, c.file("lesta-agent"))
	}
}

func TestAFailedRollbackStartsTheUnitsAgainAndKeepsTheMarker(t *testing.T) {
	c := newCheckFixture(t)
	c.mark(RollbackDelay)
	// A directory where the binary goes: it cannot be hashed, and the previous binary cannot be
	// renamed over it.
	must(t, os.Remove(filepath.Join(c.dir, "lesta-agent")))
	must(t, os.MkdirAll(filepath.Join(c.dir, "lesta-agent", "x"), 0o755))

	if _, err := c.check(); err == nil {
		t.Fatal("the rollback did not fail")
	}

	want := "stop lesta-applier-maintenance;stop lesta-agent-daemon;stop lesta-applier;start lesta-applier;start lesta-agent-daemon;start lesta-applier-maintenance"
	if c.changes() != want || c.file("upgrade-pending") == "<none>" {
		t.Fatalf("systemctl %v marker %q", c.changes(), c.file("upgrade-pending"))
	}
}

func TestAConfirmationFromBeforeTheMarkerDoesNotKeepTheUpgrade(t *testing.T) {
	c := newCheckFixture(t)
	c.mark(RollbackDelay)
	// Left by an earlier upgrade to the same version.
	c.confirm(c.now.Add(-time.Hour))

	if outcome := c.run(); outcome != OutcomeRolledBack || c.file("lesta-agent") != "old" {
		t.Fatalf("outcome %s binary %q", outcome, c.file("lesta-agent"))
	}
}

func TestAFailingRollbackIsTriedAgainLessAndLessOften(t *testing.T) {
	c := newCheckFixture(t)
	c.mark(RollbackDelay)
	must(t, os.Remove(filepath.Join(c.dir, "lesta-agent")))
	must(t, os.MkdirAll(filepath.Join(c.dir, "lesta-agent", "x"), 0o755))

	// attempts reports whether a check at this moment tried the rollback (it stops units when it does).
	attempts := func(after time.Duration) bool {
		c.now = c.now.Add(after)
		c.systemctl = nil
		_, _ = c.check()

		return strings.Contains(c.changes(), "stop lesta-agent-daemon")
	}

	steps := []struct {
		after time.Duration
		tried bool
	}{
		{0, true},                 // first failure
		{30 * time.Second, false}, // within the first minute
		{31 * time.Second, true},  // second failure, a minute after the first
		{4 * time.Minute, false},  // five minutes must pass now
		{61 * time.Second, true},  // third failure
		{14 * time.Minute, false}, // fifteen minutes must pass now
		{61 * time.Second, true},  // fourth failure
		{59 * time.Minute, false}, // from here on, an hour
		{61 * time.Second, true},
		{59 * time.Minute, false},
	}

	for i, step := range steps {
		if tried := attempts(step.after); tried != step.tried {
			t.Fatalf("step %d: tried %v, want %v", i, tried, step.tried)
		}
	}

	if c.file("upgrade-pending") == "<none>" {
		t.Fatal("the marker was dropped")
	}
}

func TestArmingRemovesWhatAnEarlierUpgradeLeft(t *testing.T) {
	dir := t.TempDir()
	marker, confirm := filepath.Join(dir, "upgrade-pending"), filepath.Join(dir, "upgrade-confirmed")
	must(t, os.WriteFile(confirm, confirmationText("1.0.90"), 0o644))
	must(t, os.WriteFile(marker+attemptsSuffix, []byte("3 1\n"), 0o644))

	sum := sha256.Sum256([]byte("new"))
	m := Marker{From: "1.0.89", To: "1.0.90", ToSHA256: hex.EncodeToString(sum[:]), At: time.UnixMilli(1_800_000_000_000)}

	if err := armRollback(dir, marker, confirm, m, func(...string) error { return nil }); err != nil {
		t.Fatal(err)
	}

	for _, gone := range []string{confirm, marker + attemptsSuffix} {
		if _, err := os.Stat(gone); !os.IsNotExist(err) {
			t.Fatalf("%s was left", gone)
		}
	}

	if _, err := os.Stat(marker); err != nil {
		t.Fatal("no marker was written")
	}
}

func TestUpdateCheckDropsAnUnreadableMarker(t *testing.T) {
	c := newCheckFixture(t)
	must(t, os.WriteFile(filepath.Join(c.dir, "upgrade-pending"), []byte("from=1.0.89\nto=$(reboot)\n"), 0o644))

	if outcome := c.run(); outcome != OutcomeNone || c.changes() != stopTimer || c.file("lesta-agent") != "new" || c.file("upgrade-pending") != "<none>" {
		t.Fatalf("outcome %s systemctl %v", outcome, c.systemctl)
	}
}

func TestMarkersRoundTripAndRefuseExtraLines(t *testing.T) {
	m := Marker{From: "1.0.89", To: "1.0.90", ToSHA256: strings.Repeat("0", 64), At: time.UnixMilli(1_800_000_000_123)}

	parsed, err := ParseMarker(m.Encode())
	if err != nil || parsed != m {
		t.Fatalf("got %+v, %v", parsed, err)
	}

	for _, raw := range []string{
		string(m.Encode()) + "extra=1\n",
		strings.Replace(string(m.Encode()), strings.Repeat("0", 64), strings.Repeat("A", 64), 1),
		strings.Replace(string(m.Encode()), "to=1.0.90", "to=1.0", 1),
	} {
		if _, err := ParseMarker([]byte(raw)); err == nil {
			t.Errorf("accepted %q", raw)
		}
	}
}

func TestRollbackUnitsAreWrittenOnceAndTheTimerEnabled(t *testing.T) {
	dir := t.TempDir()

	var calls []string

	systemctl := func(args ...string) error { calls = append(calls, strings.Join(args, " ")); return nil }

	must(t, EnsureRollbackUnits(dir, systemctl))
	must(t, EnsureRollbackUnits(dir, systemctl))

	if strings.Join(calls, ";") != "daemon-reload;enable lesta-agent-rollback.timer;enable lesta-agent-rollback.timer" {
		t.Fatalf("calls %v", calls)
	}

	service, _ := os.ReadFile(filepath.Join(dir, "lesta-agent-rollback.service"))
	if !strings.Contains(string(service), "lesta-agent.previous update-check") {
		t.Fatalf("service %q", service)
	}
}
