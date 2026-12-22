package cron_test

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/mikho/LESta/agent/internal/capability/cron"
)

const testValidResourceID = "9d3f2b1a-4c5e-4a6b-8c7d-1e2f3a4b5c6d"

const testAgentBinary = "/var/lib/lesta/agent/bin/lesta-agent"

var testFragment = "0 3 * * * lesta-t1 " + testAgentBinary + " cron-run " + testValidResourceID + " lesta-t1\n"

func TestInstallFragmentWritesContentForAValidResourceID(t *testing.T) {
	dir := t.TempDir()
	cfg := cron.Config{FragmentDir: dir, AgentBinaryPath: testAgentBinary}

	if code := cron.InstallFragment(cfg, testValidResourceID, strings.NewReader(testFragment)); code != 0 {
		t.Fatalf("InstallFragment returned %d, want 0", code)
	}

	got, err := os.ReadFile(filepath.Join(dir, "lesta-"+testValidResourceID))
	if err != nil {
		t.Fatalf("reading installed fragment: %v", err)
	}

	if string(got) != testFragment {
		t.Fatalf("installed fragment content = %q, want the exact content passed in", got)
	}
}

func TestInstallFragmentRejectsAnInvalidResourceID(t *testing.T) {
	dir := t.TempDir()
	cfg := cron.Config{FragmentDir: dir}

	if code := cron.InstallFragment(cfg, "../etc/passwd", strings.NewReader("malicious\n")); code == 0 {
		t.Fatalf("InstallFragment accepted a non-UUID resource id; must reject before ever touching the filesystem")
	}

	entries, err := os.ReadDir(dir)
	if err != nil {
		t.Fatalf("reading fragment dir: %v", err)
	}

	if len(entries) != 0 {
		t.Fatalf("InstallFragment wrote something despite rejecting the resource id: %v", entries)
	}
}

func TestRemoveFragmentRemovesAnExistingFragmentAndToleratesRepeat(t *testing.T) {
	dir := t.TempDir()
	cfg := cron.Config{FragmentDir: dir, AgentBinaryPath: testAgentBinary}

	if code := cron.InstallFragment(cfg, testValidResourceID, strings.NewReader(testFragment)); code != 0 {
		t.Fatalf("InstallFragment returned %d, want 0", code)
	}

	if code := cron.RemoveFragment(cfg, testValidResourceID); code != 0 {
		t.Fatalf("RemoveFragment returned %d, want 0", code)
	}

	if _, err := os.Stat(filepath.Join(dir, "lesta-"+testValidResourceID)); !os.IsNotExist(err) {
		t.Fatalf("fragment still exists after RemoveFragment: err=%v", err)
	}

	// Repeat: a resource whose create never landed, or a retried delete,
	// must stay idempotent -- matching applyDelete's own pre-existing
	// contract, now enforced inside RemoveFragment itself.
	if code := cron.RemoveFragment(cfg, testValidResourceID); code != 0 {
		t.Fatalf("second RemoveFragment (already absent) returned %d, want 0", code)
	}
}

func TestRemoveFragmentRejectsAnInvalidResourceID(t *testing.T) {
	cfg := cron.Config{FragmentDir: t.TempDir()}

	if code := cron.RemoveFragment(cfg, "not-a-uuid"); code == 0 {
		t.Fatalf("RemoveFragment accepted a non-UUID resource id; must reject rather than attempt any removal")
	}
}

func TestEnsureAccountDirCreatesTheRealDirectory(t *testing.T) {
	requireChownableGroup(t)

	stateRoot := t.TempDir()
	cfg := cron.Config{StateRoot: stateRoot, ExecutionsGroup: testRunAs}

	if code := cron.EnsureAccountDir(cfg, testRunAs); code != 0 {
		t.Fatalf("EnsureAccountDir returned %d, want 0", code)
	}

	info, err := os.Stat(filepath.Join(stateRoot, "accounts", testRunAs))
	if err != nil {
		t.Fatalf("account directory was not created: %v", err)
	}

	if !info.IsDir() {
		t.Fatalf("expected a directory at accounts/%s", testRunAs)
	}
}

func TestEnsureAccountDirRejectsAnInvalidRunAs(t *testing.T) {
	cfg := cron.Config{StateRoot: t.TempDir()}

	if code := cron.EnsureAccountDir(cfg, "../etc"); code == 0 {
		t.Fatalf("EnsureAccountDir accepted a run_as containing a path separator; must reject before ever touching the filesystem")
	}
}

func TestInstallSidecarWritesContentForAValidRunAsAndResourceID(t *testing.T) {
	stateRoot := t.TempDir()
	cfg := cron.Config{StateRoot: stateRoot, ExecutionsGroup: testRunAs}

	if code := cron.InstallSidecar(cfg, testRunAs, testValidResourceID, strings.NewReader(`{"command":"true"}`)); code != 0 {
		t.Fatalf("InstallSidecar returned %d, want 0", code)
	}

	got, err := os.ReadFile(filepath.Join(stateRoot, "accounts", testRunAs, "jobs", "sidecar", testValidResourceID+".json"))
	if err != nil {
		t.Fatalf("reading installed sidecar: %v", err)
	}

	if string(got) != `{"command":"true"}` {
		t.Fatalf("installed sidecar content = %q, want the exact content passed in", got)
	}
}

func TestInstallSidecarRejectsAnInvalidRunAsOrResourceID(t *testing.T) {
	stateRoot := t.TempDir()
	cfg := cron.Config{StateRoot: stateRoot, ExecutionsGroup: testRunAs}

	if code := cron.InstallSidecar(cfg, "../etc", testValidResourceID, strings.NewReader("malicious")); code == 0 {
		t.Fatalf("InstallSidecar accepted a run_as containing a path separator; must reject before ever touching the filesystem")
	}

	if code := cron.InstallSidecar(cfg, testRunAs, "not-a-uuid", strings.NewReader("malicious")); code == 0 {
		t.Fatalf("InstallSidecar accepted a non-UUID resource id; must reject before ever touching the filesystem")
	}
}

func TestRemoveSidecarRemovesAnExistingSidecarAndToleratesRepeat(t *testing.T) {
	stateRoot := t.TempDir()
	cfg := cron.Config{StateRoot: stateRoot, ExecutionsGroup: testRunAs}

	if code := cron.InstallSidecar(cfg, testRunAs, testValidResourceID, strings.NewReader(`{"command":"true"}`)); code != 0 {
		t.Fatalf("InstallSidecar returned %d, want 0", code)
	}

	if code := cron.RemoveSidecar(cfg, testRunAs, testValidResourceID); code != 0 {
		t.Fatalf("RemoveSidecar returned %d, want 0", code)
	}

	if _, err := os.Stat(filepath.Join(stateRoot, "accounts", testRunAs, "jobs", "sidecar", testValidResourceID+".json")); !os.IsNotExist(err) {
		t.Fatalf("sidecar still exists after RemoveSidecar: err=%v", err)
	}

	// Repeat: a resource whose create never landed, or a retried delete,
	// must stay idempotent -- matching applyDelete's own pre-existing
	// contract, now enforced inside RemoveSidecar itself.
	if code := cron.RemoveSidecar(cfg, testRunAs, testValidResourceID); code != 0 {
		t.Fatalf("second RemoveSidecar (already absent) returned %d, want 0", code)
	}
}

func TestRemoveSidecarRejectsAnInvalidRunAsOrResourceID(t *testing.T) {
	cfg := cron.Config{StateRoot: t.TempDir()}

	if code := cron.RemoveSidecar(cfg, "../etc", testValidResourceID); code == 0 {
		t.Fatalf("RemoveSidecar accepted a run_as containing a path separator; must reject rather than attempt any removal")
	}

	if code := cron.RemoveSidecar(cfg, testRunAs, "not-a-uuid"); code == 0 {
		t.Fatalf("RemoveSidecar accepted a non-UUID resource id; must reject rather than attempt any removal")
	}
}

// RF-5: root writes this into /etc/cron.d, so anything but a fragment the
// capability renders is refused, whoever calls the helper.
func TestInstallFragmentRefusesAnythingButARenderedFragment(t *testing.T) {
	dir := t.TempDir()
	cfg := cron.Config{FragmentDir: dir, AgentBinaryPath: testAgentBinary}
	other := "0 3 * * * lesta-t1 " + testAgentBinary + " cron-run 00000000-0000-4000-8000-000000000000 lesta-t1\n"

	for _, content := range []string{
		"* * * * * root true\n",
		"0 3 * * * root " + testAgentBinary + " cron-run " + testValidResourceID + " root\n",
		"0 3 * * * lesta-t1 /bin/sh cron-run " + testValidResourceID + " lesta-t1\n",
		other,
		testFragment + "* * * * * root true\n",
		"+5 3 * * * lesta-t1 " + testAgentBinary + " cron-run " + testValidResourceID + " lesta-t1\n",
	} {
		if code := cron.InstallFragment(cfg, testValidResourceID, strings.NewReader(content)); code == 0 {
			t.Errorf("InstallFragment accepted %q", content)
		}
	}

	if entries, _ := os.ReadDir(dir); len(entries) != 0 {
		t.Fatalf("a refused fragment was written: %v", entries)
	}

	suspended := "# lesta-cron: job " + testValidResourceID + " suspended\n"
	if code := cron.InstallFragment(cfg, testValidResourceID, strings.NewReader(suspended)); code != 0 {
		t.Fatalf("the suspended comment was refused")
	}
}
