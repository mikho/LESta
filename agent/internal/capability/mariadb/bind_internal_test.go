package mariadb

import (
	"context"
	"os"
	"path/filepath"
	"testing"
	"time"
)

// Scan F25: removing the last remote host restarted the shared tenant instance at once, so a
// tenant toggling one host restarted it for every database on the node, again and again.
func TestRemovingTheLastRemoteHostClosesTheInstanceOnlyAfterTheDelay(t *testing.T) {
	dir := t.TempDir()
	bindPath := filepath.Join(dir, "bind.cnf")
	restartLog := filepath.Join(dir, "restarts")

	if err := os.WriteFile(bindPath, []byte(bindConf(true)), 0o644); err != nil {
		t.Fatal(err)
	}

	c := &MariaDBCapability{cfg: Config{
		BindConfPath:   bindPath,
		RestartCommand: []string{"sh", "-c", "echo restart >> " + restartLog},
		MariaDBBinary:  "false",
	}}

	if err := c.syncBind(context.Background(), false); err != nil {
		t.Fatalf("a removal within the delay must leave the instance as it is: %v", err)
	}

	if content, _ := os.ReadFile(bindPath); string(content) != bindConf(true) {
		t.Fatalf("the bind file changed within the delay:\n%s", content)
	}

	if _, err := os.Stat(restartLog); err == nil {
		t.Fatal("the instance was restarted within the delay")
	}

	past := time.Now().Add(-2 * defaultBindCloseAfter)
	if err := os.Chtimes(bindPath, past, past); err != nil {
		t.Fatal(err)
	}

	ctx, cancel := context.WithTimeout(context.Background(), 200*time.Millisecond)
	defer cancel()

	_ = c.syncBind(ctx, false) // no instance answers here; only the file and the restart matter

	if content, _ := os.ReadFile(bindPath); string(content) != bindConf(false) {
		t.Fatalf("after the delay the instance must go back to loopback:\n%s", content)
	}

	if restarts, _ := os.ReadFile(restartLog); string(restarts) != "restart\n" {
		t.Fatalf("want one restart after the delay, got %q", restarts)
	}
}
