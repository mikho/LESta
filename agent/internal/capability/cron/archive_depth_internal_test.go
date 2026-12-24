package cron

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// Scan F50: a tenant can make its executions folder deeper than PATH_MAX; the walk returned that
// error and every whole-node backup failed.
func TestArchiveDirectorySkipsATreePastPathMax(t *testing.T) {
	state := t.TempDir()

	root, err := os.OpenRoot(state)
	if err != nil {
		t.Fatal(err)
	}
	defer root.Close()

	if err := root.MkdirAll(filepath.Join("executions", "tenant", strings.Repeat(strings.Repeat("n", 200)+"/", 25)), 0o755); err != nil {
		t.Fatal(err)
	}

	if err := os.WriteFile(filepath.Join(state, "z.json"), []byte("{}"), 0o644); err != nil {
		t.Fatal(err)
	}

	var out bytes.Buffer
	if err := archiveDirectory(state, &out); err != nil {
		t.Fatalf("archiveDirectory: %v", err)
	}

	gz, err := gzip.NewReader(&out)
	if err != nil {
		t.Fatal(err)
	}

	tr := tar.NewReader(gz)

	for {
		header, err := tr.Next()
		if err != nil {
			t.Fatal("z.json, after the deep tree, is missing from the archive")
		}

		if header.Name == "z.json" {
			return
		}
	}
}
