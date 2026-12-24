package backup

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// importArchive is a plain tar.gz with a manifest for username, the given entries, and trailer
// bytes of zeros compressed after the tar end.
func importArchive(t *testing.T, username string, names []string, trailer int) []byte {
	t.Helper()

	var buf bytes.Buffer

	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)

	manifest := `{"version":1,"username":"` + username + `","parts":["files"],"created":"2026-12-24T00:00:00Z"}`
	if err := tw.WriteHeader(&tar.Header{Name: manifestName, Mode: 0o644, Size: int64(len(manifest)), Typeflag: tar.TypeReg}); err != nil {
		t.Fatal(err)
	}

	_, _ = tw.Write([]byte(manifest))

	for _, name := range names {
		header := &tar.Header{Name: name, Mode: 0o755, Typeflag: tar.TypeDir}
		if !strings.HasSuffix(name, "/") {
			header = &tar.Header{Name: name, Mode: 0o644, Size: 1, Typeflag: tar.TypeReg}
		}

		if err := tw.WriteHeader(header); err != nil {
			t.Fatal(err)
		}

		if header.Size == 1 {
			_, _ = tw.Write([]byte("x"))
		}
	}

	_ = tw.Close()

	if _, err := io.CopyN(gz, zeroReader{}, int64(trailer)); err != nil {
		t.Fatal(err)
	}

	_ = gz.Close()

	return buf.Bytes()
}

// Scan F47: what follows the tar end was decompressed with no limit, so a 4 GB import of
// compressed zeros held the backup lane for hours.
func TestImportRefusesDataAfterTheTarEnd(t *testing.T) {
	ok := importArchive(t, "u", []string{"files/x/a"}, 10<<10)
	if _, err := validateImport(context.Background(), bytes.NewReader(ok), "u"); err != nil {
		t.Fatalf("tar record padding must be accepted: %v", err)
	}

	padded := importArchive(t, "u", []string{"files/x/a"}, maxTrailingBytes+1)
	if _, err := validateImport(context.Background(), bytes.NewReader(padded), "u"); !errors.Is(err, errTrailingData) {
		t.Fatalf("got %v, want errTrailingData", err)
	}
}

// Scan F117: the restore drained the same tail outside its byte budget.
func TestRestoreRefusesDataAfterTheTarEnd(t *testing.T) {
	key := testKey(t)

	var sealed bytes.Buffer

	sw, err := newSealWriter(&sealed, key)
	if err != nil {
		t.Fatal(err)
	}

	if _, err := sw.Write(importArchive(t, "u", []string{"files/x/a"}, maxTrailingBytes+1)); err != nil {
		t.Fatal(err)
	}

	_ = sw.Close()

	dest := filepath.Join(t.TempDir(), "x")
	target := restoreTarget{Parts: map[string]bool{partFiles: true}, DocRoots: map[string]string{"x": dest}}

	if _, err := restoreAccountArchive(context.Background(), bytes.NewReader(sealed.Bytes()), key, target); !errors.Is(err, errTrailingData) {
		t.Fatalf("got %v, want errTrailingData", err)
	}
}

// Scan F49, F50: an entry name of any length was accepted, so one entry hundreds of thousands of
// folders deep ran the restore for days, and a tree past PATH_MAX broke every whole-node walk.
func TestAnEntryNameTooLongOrTooDeepIsRefused(t *testing.T) {
	deep := "files/x/" + strings.Repeat("a/", maxEntryDepth) + "f"
	long := "files/x/" + strings.Repeat("a", maxEntryNameBytes)

	for _, name := range []string{deep, long} {
		if _, _, _, ok := splitEntryName(name); ok {
			t.Errorf("a name of %d bytes and %d levels was accepted", len(name), strings.Count(name, "/"))
		}

		archive := importArchive(t, "u", []string{name}, 0)
		if _, err := validateImport(context.Background(), bytes.NewReader(archive), "u"); err == nil || !strings.Contains(err.Error(), "unsafe name") {
			t.Errorf("got %v, want the unsafe name refusal", err)
		}
	}

	if _, _, _, ok := splitEntryName("files/x/" + strings.Repeat("a/", maxEntryDepth-3) + "f"); !ok {
		t.Error("a name just under the depth limit must still be accepted")
	}
}

// A backup leaves out what a restore would refuse, so the archive it writes can still be imported.
func TestABackupLeavesOutAPathTooDeepToRestore(t *testing.T) {
	key := testKey(t)
	docroot := t.TempDir()

	root, err := os.OpenRoot(docroot)
	if err != nil {
		t.Fatal(err)
	}
	defer root.Close()

	if err := root.MkdirAll(strings.Repeat("d/", maxEntryDepth+5), 0o755); err != nil {
		t.Fatal(err)
	}

	if err := os.WriteFile(filepath.Join(docroot, "index.html"), []byte("hi"), 0o644); err != nil {
		t.Fatal(err)
	}

	var sealed bytes.Buffer

	report, err := writeAccountArchive(&sealed, key, archiveSource{Username: "u", DocRoots: map[string]string{"x": docroot}})
	if err != nil {
		t.Fatal(err)
	}

	if len(report.Skipped) != 1 || !strings.Contains(report.Skipped[0], "too long or too deep") {
		t.Errorf("want the deep folder reported as skipped, got %v", report.Skipped)
	}

	sr, err := newSealReader(bytes.NewReader(sealed.Bytes()), key)
	if err != nil {
		t.Fatal(err)
	}

	gz, err := gzip.NewReader(sr)
	if err != nil {
		t.Fatal(err)
	}

	tr := tar.NewReader(gz)

	for {
		header, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}

		if err != nil {
			t.Fatal(err)
		}

		if _, _, _, ok := splitEntryName(header.Name); !ok {
			t.Fatalf("the archive holds %q, which a restore refuses", header.Name)
		}
	}
}

// Scan F50: the whole-node walk returned the first error it met, so a tenant's tree deeper than
// PATH_MAX in a state root failed every whole-node backup.
func TestTheWholeNodeWalksSkipATreePastPathMax(t *testing.T) {
	state := t.TempDir()

	root, err := os.OpenRoot(state)
	if err != nil {
		t.Fatal(err)
	}
	defer root.Close()

	if err := root.MkdirAll(strings.Repeat(strings.Repeat("n", 200)+"/", 25), 0o755); err != nil {
		t.Fatal(err)
	}

	if err := os.WriteFile(filepath.Join(state, "z.json"), []byte("{}"), 0o644); err != nil {
		t.Fatal(err)
	}

	var buf bytes.Buffer

	tw := tar.NewWriter(&buf)
	if err := addDirToTar(tw, state, "cap"); err != nil {
		t.Fatalf("addDirToTar: %v", err)
	}

	_ = tw.Close()

	if !tarHolds(t, buf.Bytes(), "cap/z.json") {
		t.Error("the walk did not carry on past the deep tree")
	}

	var gzipped bytes.Buffer
	if err := archiveDirectoryRelative(state, &gzipped); err != nil {
		t.Fatalf("archiveDirectoryRelative: %v", err)
	}

	gz, err := gzip.NewReader(&gzipped)
	if err != nil {
		t.Fatal(err)
	}

	plain, err := io.ReadAll(gz)
	if err != nil {
		t.Fatal(err)
	}

	if !tarHolds(t, plain, "z.json") {
		t.Error("the mail state walk did not carry on past the deep tree")
	}
}

func tarHolds(t *testing.T, archive []byte, name string) bool {
	t.Helper()

	tr := tar.NewReader(bytes.NewReader(archive))

	for {
		header, err := tr.Next()
		if err != nil {
			return false
		}

		if header.Name == name {
			return true
		}
	}
}
