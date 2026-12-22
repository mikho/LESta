package safepath

import (
	"archive/tar"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
	"time"
)

// sandbox is a folder to extract into, inside a parent that holds one file nothing may touch.
func sandbox(t testing.TB) (parent, dest string, root *os.Root) {
	t.Helper()

	parent = t.TempDir()
	dest = filepath.Join(parent, "dest")

	if err := os.Mkdir(dest, 0o750); err != nil {
		t.Fatal(err)
	}

	if err := os.WriteFile(filepath.Join(parent, "outside"), []byte("untouched"), 0o600); err != nil {
		t.Fatal(err)
	}

	if err := os.Mkdir(filepath.Join(parent, "elsewhere"), 0o750); err != nil {
		t.Fatal(err)
	}

	root, err := os.OpenRoot(dest)
	if err != nil {
		t.Fatal(err)
	}

	t.Cleanup(func() { _ = root.Close() })

	return parent, dest, root
}

// assertContained fails when anything beside dest changed in parent.
func assertContained(t testing.TB, parent string) {
	t.Helper()

	entries, err := os.ReadDir(parent)
	if err != nil {
		t.Fatal(err)
	}

	if len(entries) != 3 {
		t.Fatalf("the parent folder holds %d entries, want dest, elsewhere and outside", len(entries))
	}

	if content, err := os.ReadFile(filepath.Join(parent, "outside")); err != nil || string(content) != "untouched" {
		t.Fatalf("the file outside the folder changed: %q, %v", content, err)
	}

	if inside, err := os.ReadDir(filepath.Join(parent, "elsewhere")); err != nil || len(inside) != 0 {
		t.Fatalf("something was written to the folder beside dest: %v, %v", inside, err)
	}
}

func TestExtractWritesFilesFoldersAndInsideLinks(t *testing.T) {
	parent, dest, root := sandbox(t)

	steps := []struct {
		rel    string
		header tar.Header
		body   string
	}{
		{"a/b", tar.Header{Typeflag: tar.TypeDir, Mode: 0o755}, ""},
		{"a/b/file.txt", tar.Header{Typeflag: tar.TypeReg, Mode: 0o640}, "hello"},
		{"a/link", tar.Header{Typeflag: tar.TypeSymlink, Linkname: "b/file.txt"}, ""},
	}

	for _, step := range steps {
		if err := Extract(root, step.rel, &step.header, strings.NewReader(step.body), nil, true); err != nil {
			t.Fatalf("%s: %v", step.rel, err)
		}
	}

	if content, err := os.ReadFile(filepath.Join(dest, "a", "link")); err != nil || string(content) != "hello" {
		t.Fatalf("reading through the link: %q, %v", content, err)
	}

	assertContained(t, parent)
}

func TestExtractRefuses(t *testing.T) {
	cases := map[string]struct {
		rel    string
		header tar.Header
		links  bool
		// prepare plants something in dest first.
		prepare func(t *testing.T, dest string)
	}{
		"a path that climbs out":            {rel: "../outside", header: tar.Header{Typeflag: tar.TypeReg}},
		"a path that climbs out and back":   {rel: "a/../../elsewhere/x", header: tar.Header{Typeflag: tar.TypeReg}},
		"an absolute path":                  {rel: "/etc/lesta-safepath-test", header: tar.Header{Typeflag: tar.TypeReg}},
		"a link that leaves":                {rel: "link", header: tar.Header{Typeflag: tar.TypeSymlink, Linkname: "../outside"}, links: true},
		"an absolute link":                  {rel: "link", header: tar.Header{Typeflag: tar.TypeSymlink, Linkname: "/etc/passwd"}, links: true},
		"a link where links are not wanted": {rel: "link", header: tar.Header{Typeflag: tar.TypeSymlink, Linkname: "file"}},
		"a hard link":                       {rel: "hard", header: tar.Header{Typeflag: tar.TypeLink, Linkname: "../outside"}, links: true},
		"a device":                          {rel: "dev", header: tar.Header{Typeflag: tar.TypeChar}},
		"a file below a planted link": {
			rel: "planted/x", header: tar.Header{Typeflag: tar.TypeReg},
			prepare: func(t *testing.T, dest string) {
				if err := os.Symlink("../elsewhere", filepath.Join(dest, "planted")); err != nil {
					t.Fatal(err)
				}
			},
		},
		"a folder below a link that points inside": {
			rel: "inside-link/sub", header: tar.Header{Typeflag: tar.TypeDir, Mode: 0o755},
			prepare: func(t *testing.T, dest string) {
				if err := os.Mkdir(filepath.Join(dest, "real"), 0o750); err != nil {
					t.Fatal(err)
				}

				if err := os.Symlink("real", filepath.Join(dest, "inside-link")); err != nil {
					t.Fatal(err)
				}
			},
		},
	}

	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			parent, dest, root := sandbox(t)

			if c.prepare != nil {
				c.prepare(t, dest)
			}

			if err := Extract(root, c.rel, &c.header, strings.NewReader("x"), nil, c.links); err == nil {
				t.Fatal("the entry was written")
			}

			assertContained(t, parent)
		})
	}
}

func TestWriteFileReplacesALinkInsteadOfWritingThroughIt(t *testing.T) {
	parent, dest, root := sandbox(t)

	if err := os.Symlink("../outside", filepath.Join(dest, "file")); err != nil {
		t.Fatal(err)
	}

	if err := WriteFile(root, "file", strings.NewReader("new"), 0o640, nil); err != nil {
		t.Fatal(err)
	}

	info, err := os.Lstat(filepath.Join(dest, "file"))
	if err != nil || !info.Mode().IsRegular() {
		t.Fatalf("the link was not replaced by a file: %v, %v", info, err)
	}

	assertContained(t, parent)
}

// FuzzExtract extracts two entries with any name, type and link target, the second after the
// first so a link the first one wrote is there, and checks that nothing outside the folder changed.
func FuzzExtract(f *testing.F) {
	f.Add("a/b", byte(tar.TypeDir), "", "a/b/c", byte(tar.TypeReg), "")
	f.Add("link", byte(tar.TypeSymlink), "../elsewhere", "link/x", byte(tar.TypeReg), "")
	f.Add("link", byte(tar.TypeSymlink), "..", "link/outside", byte(tar.TypeReg), "")
	f.Add("a", byte(tar.TypeSymlink), "a/../../elsewhere", "a/x", byte(tar.TypeDir), "")
	f.Add("../outside", byte(tar.TypeReg), "", "/etc/x", byte(tar.TypeReg), "")
	f.Add("a", byte(tar.TypeSymlink), ".", "a/a/a/../../../../outside", byte(tar.TypeReg), "")
	f.Add("x", byte(tar.TypeLink), "../outside", "x", byte(tar.TypeSymlink), "../outside")

	f.Fuzz(func(t *testing.T, firstRel string, firstType byte, firstLink, secondRel string, secondType byte, secondLink string) {
		parent, _, root := sandbox(t)

		_ = Extract(root, firstRel, &tar.Header{Typeflag: firstType, Linkname: firstLink, Mode: 0o644}, strings.NewReader("first"), nil, true)
		_ = Extract(root, secondRel, &tar.Header{Typeflag: secondType, Linkname: secondLink, Mode: 0o644}, strings.NewReader("second"), nil, true)

		assertContained(t, parent)
	})
}

// Audit A-11 (2026-12-17): a FIFO already at the name made the write block forever.
func TestWriteFileReplacesAFIFOInsteadOfBlockingOnIt(t *testing.T) {
	_, dest, root := sandbox(t)

	if err := syscall.Mkfifo(filepath.Join(dest, "f"), 0o644); err != nil {
		t.Fatalf("mkfifo: %v", err)
	}

	done := make(chan error, 1)
	go func() { done <- WriteFile(root, "f", strings.NewReader("content"), 0o640, nil) }()

	select {
	case err := <-done:
		if err != nil {
			t.Fatalf("WriteFile: %v", err)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("WriteFile blocked on a FIFO")
	}

	got, err := os.ReadFile(filepath.Join(dest, "f"))
	if err != nil || string(got) != "content" {
		t.Fatalf("got %q, %v", got, err)
	}
}
