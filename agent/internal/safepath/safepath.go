// Package safepath writes below a folder for a root process that does not trust the names it is
// given: an archive entry, or a path a tenant chose. Everything goes through an os.Root, so the
// kernel refuses a path that leaves the folder, and no component may be a link, so a link that is
// already there (planted in a live site, or written by an earlier entry) is never passed through.
package safepath

import (
	"archive/tar"
	"errors"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"strings"
	"syscall"
	"time"
)

// Owner is who owns what is created. An owner an archive names is never used.
type Owner struct{ UID, GID uint32 }

// ErrInTheWay is returned when a link or a file is where a folder has to be.
var ErrInTheWay = errors.New("a link or file is in the way of a folder")

// LinkStaysInside reports whether a link at rel (relative to the folder) with this target resolves,
// lexically, to somewhere inside the folder. Absolute targets never do.
func LinkStaysInside(rel, target string) bool {
	if filepath.IsAbs(target) || target == "" {
		return false
	}

	resolved := path.Clean(path.Join(path.Dir(filepath.ToSlash(rel)), filepath.ToSlash(target)))

	return resolved != ".." && !strings.HasPrefix(resolved, "../")
}

// MkdirAll creates rel and any missing parents inside root; the last one gets mode, the parents
// 0750. Every component must be a real folder: a link is refused even when it points inside root.
func MkdirAll(root *os.Root, rel string, mode fs.FileMode, own *Owner) error {
	if rel == "." {
		return nil
	}

	segments := strings.Split(rel, string(filepath.Separator))

	for i := range segments {
		dir := filepath.Join(segments[:i+1]...)

		info, err := root.Lstat(dir)
		if err == nil {
			if info.IsDir() {
				continue
			}

			return ErrInTheWay
		}

		if !errors.Is(err, fs.ErrNotExist) {
			return err
		}

		dirMode := fs.FileMode(0o750)
		if i == len(segments)-1 {
			dirMode = mode
		}

		if err := root.Mkdir(dir, dirMode); err != nil {
			return err
		}

		if err := chown(root, dir, own); err != nil {
			return err
		}
	}

	return nil
}

// WriteFile writes content to rel inside root, creating missing parents. Anything at rel that is not
// a regular file (a link, a FIFO, a device) is removed first, never written through or blocked on
// (audit A-11, 2026-12-17: an existing FIFO hung the write).
func WriteFile(root *os.Root, rel string, content io.Reader, mode fs.FileMode, own *Owner) error {
	if err := MkdirAll(root, filepath.Dir(rel), 0o750, own); err != nil {
		return err
	}

	if info, err := root.Lstat(rel); err == nil && !info.Mode().IsRegular() && !info.IsDir() {
		if err := root.Remove(rel); err != nil {
			return err
		}
	}

	f, err := root.OpenFile(rel, os.O_WRONLY|os.O_CREATE|os.O_TRUNC|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, mode)
	if err != nil {
		return err
	}

	if _, err := io.Copy(f, content); err != nil {
		_ = f.Close()

		return err
	}

	if err := f.Close(); err != nil {
		return err
	}

	return chown(root, rel, own)
}

// Extract writes one archive entry (a folder, a regular file or, when links is set, a link that
// stays inside) at rel below root. rel is a slash path; "" is root itself and must be a folder.
// Anything else in an archive (a device, a hard link, a fifo) is an error.
func Extract(root *os.Root, rel string, header *tar.Header, content io.Reader, own *Owner, links bool) error {
	if rel == "" {
		if header.Typeflag == tar.TypeDir {
			return nil
		}

		return errors.New("not a folder")
	}

	rel = filepath.FromSlash(rel)
	mode := fs.FileMode(header.Mode).Perm()

	switch header.Typeflag {
	case tar.TypeDir:
		return MkdirAll(root, rel, mode|0o700, own)
	case tar.TypeReg:
		if err := WriteFile(root, rel, content, mode, own); err != nil {
			return err
		}

		_ = root.Chtimes(rel, time.Now(), header.ModTime)

		return nil
	case tar.TypeSymlink:
		if !links {
			return errors.New("links are not restored here")
		}

		if !LinkStaysInside(rel, header.Linkname) {
			return errors.New("a link that leaves the folder")
		}

		if err := MkdirAll(root, filepath.Dir(rel), 0o750, own); err != nil {
			return err
		}

		_ = root.Remove(rel)

		return root.Symlink(header.Linkname, rel)
	}

	return errors.New("not a regular file, folder or link")
}

func chown(root *os.Root, rel string, own *Owner) error {
	if own == nil {
		return nil
	}

	return root.Lchown(rel, int(own.UID), int(own.GID))
}
