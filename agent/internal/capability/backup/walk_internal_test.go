package backup

import (
	"archive/tar"
	"bytes"
	"os"
	"path/filepath"
	"syscall"
	"testing"
	"time"
)

// Audit A-10 (2026-12-17): the whole-node walk opened a name in a tenant-owned folder by path, so a
// name swapped for a FIFO hung the backup and one swapped for a link read what it pointed to.
func TestAWalkedNameSwappedForAFIFOOrALinkIsLeftOut(t *testing.T) {
	dir := t.TempDir()

	secret := filepath.Join(t.TempDir(), "secret")
	if err := os.WriteFile(secret, []byte("root only"), 0o600); err != nil {
		t.Fatal(err)
	}

	fifo := filepath.Join(dir, "x.log")
	if err := syscall.Mkfifo(fifo, 0o644); err != nil {
		t.Fatalf("mkfifo: %v", err)
	}

	link := filepath.Join(dir, "y.log")
	if err := os.Symlink(secret, link); err != nil {
		t.Fatal(err)
	}

	var archive bytes.Buffer
	tw := tar.NewWriter(&archive)

	done := make(chan error, 1)
	go func() {
		if err := addWalkedRegular(tw, "x.log", fifo); err != nil {
			done <- err

			return
		}
		done <- addWalkedRegular(tw, "y.log", link)
	}()

	select {
	case err := <-done:
		if err != nil {
			t.Fatalf("addWalkedRegular: %v", err)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("the walk blocked on a FIFO")
	}

	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	if bytes.Contains(archive.Bytes(), []byte("root only")) {
		t.Fatal("the archive holds what the link pointed to")
	}
}
