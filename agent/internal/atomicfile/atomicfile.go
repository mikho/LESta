// Package atomicfile writes a file so that a reader never sees it half written.
package atomicfile

import (
	"fmt"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
)

// Write puts content at path with exactly mode. It is written to a new temporary file beside it
// (a random name, created exclusively, so nothing that can write the directory can have put a link
// or another file there first; audit A-09, 2026-12-17), flushed to disk, and renamed into place,
// which is atomic on one filesystem; the temporary file is removed when anything fails. The
// directory is created when it is missing.
func Write(path string, content []byte, mode os.FileMode) error {
	return WriteOwned(path, content, mode, "")
}

// WriteOwned is Write for a file owned by root and the named group (no change of owner when group is
// empty). The owner is set before the rename: the appliers run without CAP_FSETID, so a setgid
// directory would not pass the group down.
func WriteOwned(path string, content []byte, mode os.FileMode, group string) error {
	gid := -1

	if group != "" {
		g, err := user.LookupGroup(group)
		if err != nil {
			return fmt.Errorf("looking up group %s: %w", group, err)
		}

		gid, err = strconv.Atoi(g.Gid)
		if err != nil {
			return fmt.Errorf("group %s has a non-numeric id %q", group, g.Gid)
		}
	}

	dir := filepath.Dir(path)

	if err := os.MkdirAll(dir, 0o755); err != nil {
		return fmt.Errorf("creating directory for %s: %w", path, err)
	}

	f, err := os.CreateTemp(dir, "."+filepath.Base(path)+".*.tmp")
	if err != nil {
		return fmt.Errorf("creating a staged file for %s: %w", path, err)
	}

	tmp := f.Name()

	if err := writeSynced(f, content, mode, gid); err != nil {
		_ = os.Remove(tmp)

		return fmt.Errorf("writing staged file for %s: %w", path, err)
	}

	if err := os.Rename(tmp, path); err != nil {
		_ = os.Remove(tmp)

		return fmt.Errorf("activating %s: %w", path, err)
	}

	return nil
}

// writeSynced writes content to the open file, gives it exactly mode (the creation mode is cut by
// the umask) and, when gid is not -1, root:gid, all through the descriptor, then flushes and
// closes it.
func writeSynced(f *os.File, content []byte, mode os.FileMode, gid int) error {
	if _, err := f.Write(content); err != nil {
		_ = f.Close()

		return err
	}

	if err := f.Chmod(mode); err != nil {
		_ = f.Close()

		return fmt.Errorf("setting the mode: %w", err)
	}

	if gid >= 0 {
		if err := f.Chown(0, gid); err != nil {
			_ = f.Close()

			return fmt.Errorf("setting the owner: %w", err)
		}
	}

	if err := f.Sync(); err != nil {
		_ = f.Close()

		return fmt.Errorf("flushing: %w", err)
	}

	return f.Close()
}
