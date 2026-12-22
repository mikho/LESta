package nginx

import (
	"os"
	"path/filepath"
	"testing"
)

// RF-5: a link left where a log file goes is not followed; its target keeps
// its mode.
func TestEnsureLogFileRefusesALink(t *testing.T) {
	dir := t.TempDir()
	target := filepath.Join(dir, "secret")
	if err := os.WriteFile(target, []byte("x"), 0o600); err != nil {
		t.Fatal(err)
	}

	link := filepath.Join(dir, "access.log")
	if err := os.Symlink(target, link); err != nil {
		t.Fatal(err)
	}

	if err := ensureLogFile(link, -1, -1); err == nil {
		t.Fatal("a link at the log path was accepted")
	}

	if info, _ := os.Stat(target); info.Mode().Perm() != 0o600 {
		t.Fatalf("the link's target became %v", info.Mode().Perm())
	}

	if err := ensureLogFile(filepath.Join(dir, "error.log"), -1, -1); err != nil {
		t.Fatalf("a new log file: %v", err)
	}
}
