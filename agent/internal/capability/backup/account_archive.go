package backup

import (
	"archive/tar"
	"compress/gzip"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"time"
)

// This file builds and reads per-account backups: tar inside gzip inside the
// sealed stream of stream.go. Entry names are "manifest.json" first, then
// "databases/<name>.sql", "mail/<domain>/...", and "files/<resource id>/...",
// written in that order so a restore can finish the parts that need root
// before the tenant's own files. The tenant's files are read and written under the tenant's own filesystem identity.
//
// Nothing in an archive is trusted to name a destination or an owner: the
// destination of every entry is built from a validated part root plus the
// cleaned remainder of the entry name and resolved without passing through any
// link, links are only recreated in the files part and only when they stay
// inside it, the mail part is owned by the mail root's owner, and the tenant's
// files are read and written under the tenant's own filesystem identity.

const (
	partFiles     = "files"
	partDatabases = "databases"
	partMail      = "mail"

	manifestName = "manifest.json"

	// defaultMaxSourceBytes is how much source data one account backup may hold.
	defaultMaxSourceBytes int64 = 5 << 30
)

// ErrBackupTooLarge is returned when an account's data exceeds the size limit.
var ErrBackupTooLarge = errors.New("the account's data is larger than the backup size limit")

// accountManifest is the first entry of every archive.
type accountManifest struct {
	Version  int      `json:"version"`
	Username string   `json:"username"`
	Parts    []string `json:"parts"`
	Created  string   `json:"created"`
}

// dbDump is a database already dumped to a local file by the privileged caller.
type dbDump struct {
	Name string
	Path string
}

// archiveSource is everything one account archive is built from.
type archiveSource struct {
	Username  string
	Databases []dbDump
	// MailDirs maps a mail domain to its directory under the vmail root.
	MailDirs map[string]string
	// DocRoots maps a web resource id to that site's folder.
	DocRoots map[string]string
	// AsAccount runs fn with the tenant's own filesystem identity, so a link in
	// the live site cannot make a root process read another account's or the
	// system's files. Nil runs fn as is (tests).
	AsAccount func(fn func() error) error
	MaxBytes  int64
}

// archiveReport is what an archive contained.
type archiveReport struct {
	Parts   map[string]partReport `json:"parts"`
	Skipped []string              `json:"skipped,omitempty"`
}

type partReport struct {
	Entries int   `json:"entries"`
	Bytes   int64 `json:"bytes"`
}

// writeAccountArchive writes src as a sealed archive into w.
func writeAccountArchive(w io.Writer, hexKey string, src archiveSource) (archiveReport, error) {
	report := archiveReport{Parts: map[string]partReport{}}

	sw, err := newSealWriter(w, hexKey)
	if err != nil {
		return report, err
	}

	gz := gzip.NewWriter(sw)
	tw := tar.NewWriter(gz)

	maxBytes := src.MaxBytes
	if maxBytes <= 0 {
		maxBytes = defaultMaxSourceBytes
	}

	var total int64

	count := func(part string, n int64) error {
		p := report.Parts[part]
		p.Entries++
		p.Bytes += n
		report.Parts[part] = p

		total += n
		if total > maxBytes {
			return ErrBackupTooLarge
		}

		return nil
	}

	var parts []string
	if len(src.Databases) > 0 {
		parts = append(parts, partDatabases)
	}

	if len(src.MailDirs) > 0 {
		parts = append(parts, partMail)
	}

	if len(src.DocRoots) > 0 {
		parts = append(parts, partFiles)
	}

	manifest, _ := json.Marshal(accountManifest{Version: 1, Username: src.Username, Parts: parts, Created: time.Now().UTC().Format(time.RFC3339)})

	if err := addBytes(tw, manifestName, manifest); err != nil {
		return report, err
	}

	for _, db := range src.Databases {
		info, err := os.Stat(db.Path)
		if err != nil {
			return report, fmt.Errorf("reading the dump of %s: %w", db.Name, err)
		}

		f, err := os.Open(db.Path)
		if err != nil {
			return report, fmt.Errorf("reading the dump of %s: %w", db.Name, err)
		}

		err = addStream(tw, partDatabases+"/"+db.Name+".sql", 0o600, info.Size(), f)
		_ = f.Close()

		if err != nil {
			return report, err
		}

		if err := count(partDatabases, info.Size()); err != nil {
			return report, err
		}
	}

	for _, domain := range sortedKeys(src.MailDirs) {
		if err := addTree(tw, partMail+"/"+domain, src.MailDirs[domain], isMailCacheFile, func(n int64) error { return count(partMail, n) }, &report); err != nil {
			return report, err
		}
	}

	if len(src.DocRoots) > 0 {
		readFiles := func() error {
			for _, id := range sortedKeys(src.DocRoots) {
				if err := addTree(tw, partFiles+"/"+id, src.DocRoots[id], nil, func(n int64) error { return count(partFiles, n) }, &report); err != nil {
					return err
				}
			}

			return nil
		}

		asAccount := src.AsAccount
		if asAccount == nil {
			asAccount = func(fn func() error) error { return fn() }
		}

		if err := asAccount(readFiles); err != nil {
			return report, err
		}
	}

	if err := tw.Close(); err != nil {
		return report, fmt.Errorf("finishing the archive: %w", err)
	}

	if err := gz.Close(); err != nil {
		return report, fmt.Errorf("finishing the archive: %w", err)
	}

	return report, sw.Close()
}

func sortedKeys(m map[string]string) []string {
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}

	sort.Strings(keys)

	return keys
}

// isMailCacheFile reports Dovecot's rebuildable index caches, which are not
// worth keeping and are inconsistent with a restored mailbox.
func isMailCacheFile(name string) bool {
	return strings.HasPrefix(name, "dovecot.index") || strings.HasPrefix(name, "dovecot.list.index")
}

func addBytes(tw *tar.Writer, name string, content []byte) error {
	return addStream(tw, name, 0o600, int64(len(content)), strings.NewReader(string(content)))
}

func addStream(tw *tar.Writer, name string, mode int64, size int64, r io.Reader) error {
	if err := tw.WriteHeader(&tar.Header{Name: name, Mode: mode, Size: size, ModTime: time.Now(), Typeflag: tar.TypeReg}); err != nil {
		return fmt.Errorf("writing %s: %w", name, err)
	}

	if _, err := io.CopyN(tw, r, size); err != nil {
		return fmt.Errorf("writing %s: %w", name, err)
	}

	return nil
}

// addTree adds the directory root under prefix: directories, regular files, and
// links that stay inside root. Everything else (sockets, devices, links that
// leave the tree) is left out and listed in report.Skipped. Files are opened
// without following links.
func addTree(tw *tar.Writer, prefix, root string, skip func(name string) bool, count func(int64) error, report *archiveReport) error {
	root = filepath.Clean(root)

	if info, err := os.Lstat(root); err != nil || !info.IsDir() {
		report.Skipped = append(report.Skipped, prefix+": the folder does not exist")

		return nil
	}

	return filepath.WalkDir(root, func(p string, d fs.DirEntry, walkErr error) error {
		if walkErr != nil {
			report.Skipped = append(report.Skipped, prefix+": "+walkErr.Error())

			return nil
		}

		rel, err := filepath.Rel(root, p)
		if err != nil {
			return err
		}

		name := prefix
		if rel != "." {
			name = prefix + "/" + filepath.ToSlash(rel)
		}

		if skip != nil && !d.IsDir() && skip(d.Name()) {
			return nil
		}

		info, err := d.Info()
		if err != nil {
			report.Skipped = append(report.Skipped, name+": "+err.Error())

			return nil
		}

		switch {
		case info.IsDir():
			header, err := tar.FileInfoHeader(info, "")
			if err != nil {
				return err
			}

			header.Name = name + "/"
			header.Uname, header.Gname = "", ""

			return tw.WriteHeader(header)
		case info.Mode()&fs.ModeSymlink != 0:
			target, err := os.Readlink(p)
			if err != nil || !linkStaysInside(rel, target) {
				report.Skipped = append(report.Skipped, name+": a link that leaves the folder")

				return nil
			}

			header, err := tar.FileInfoHeader(info, target)
			if err != nil {
				return err
			}

			header.Name = name
			header.Uname, header.Gname = "", ""

			return tw.WriteHeader(header)
		case info.Mode().IsRegular():
			return addRegular(tw, name, p, count, report)
		default:
			report.Skipped = append(report.Skipped, name+": not a regular file")

			return nil
		}
	})
}

// addRegular copies one file. The size written is the size read from the open
// file, a file that shrinks while being read is zero-filled to keep the archive
// valid, and one that grows is cut at its recorded size.
func addRegular(tw *tar.Writer, name, path string, count func(int64) error, report *archiveReport) error {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		report.Skipped = append(report.Skipped, name+": "+err.Error())

		return nil
	}
	defer func() { _ = f.Close() }()

	info, err := f.Stat()
	if err != nil || !info.Mode().IsRegular() {
		report.Skipped = append(report.Skipped, name+": not a regular file")

		return nil
	}

	header, err := tar.FileInfoHeader(info, "")
	if err != nil {
		return err
	}

	header.Name = name
	header.Uname, header.Gname = "", ""

	if err := tw.WriteHeader(header); err != nil {
		return fmt.Errorf("writing %s: %w", name, err)
	}

	written, err := io.CopyN(tw, f, header.Size)
	if err != nil && !errors.Is(err, io.EOF) {
		return fmt.Errorf("reading %s: %w", name, err)
	}

	if written < header.Size {
		if _, err := io.CopyN(tw, zeroReader{}, header.Size-written); err != nil {
			return fmt.Errorf("writing %s: %w", name, err)
		}

		report.Skipped = append(report.Skipped, name+": the file changed while it was being backed up")
	}

	return count(header.Size)
}

type zeroReader struct{}

func (zeroReader) Read(p []byte) (int, error) {
	clear(p)

	return len(p), nil
}

// linkStaysInside reports whether a link found at rel (relative to the part
// root) resolves, lexically, to somewhere inside the part root. Absolute
// targets never do.
func linkStaysInside(rel, target string) bool {
	if filepath.IsAbs(target) || target == "" {
		return false
	}

	resolved := path.Clean(path.Join(path.Dir(filepath.ToSlash(rel)), filepath.ToSlash(target)))

	return resolved != ".." && !strings.HasPrefix(resolved, "../")
}

// restoreTarget says what a restore may write and how.
type restoreTarget struct {
	// Parts selects which parts to restore.
	Parts map[string]bool
	// DocRoots and MailDirs map a resource id or mail domain to the live
	// folder to restore into. An archive entry for any other id is ignored.
	DocRoots map[string]string
	MailDirs map[string]string
	// Databases are the database names that may be restored.
	Databases map[string]bool
	// RestoreDatabase receives the dump of one database.
	RestoreDatabase func(name string, sql io.Reader) error
	// AsAccount runs fn with the tenant's own filesystem identity, so what the
	// files part creates is owned by the tenant and a planted link cannot be
	// used to write anywhere the tenant could not. Nil runs fn as is (tests).
	AsAccount func(fn func() error) error
	// MailOwner owns everything the mail part creates, whatever owner the
	// archive names; nil leaves the owner (tests).
	MailOwner *owner
}

// restoreReport says what a restore did.
type restoreReport struct {
	Restored []string `json:"restored"`
	Skipped  []string `json:"skipped,omitempty"`
}

// restoreAccountArchive reads a sealed archive from r and applies it as t says.
// The whole stream must authenticate before the restore counts as done: a
// failure at the end (a truncated or modified archive) is returned even though
// earlier entries were already applied, so the caller reports it.
func restoreAccountArchive(r io.Reader, hexKey string, t restoreTarget) (restoreReport, error) {
	report := restoreReport{}

	sr, err := newSealReader(r, hexKey)
	if err != nil {
		return report, err
	}

	gz, err := gzip.NewReader(sr)
	if err != nil {
		return report, fmt.Errorf("the backup is not readable: %w", err)
	}

	tr := tar.NewReader(gz)
	touched := map[string]bool{}

	for {
		header, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}

		if err != nil {
			return report, fmt.Errorf("reading the backup: %w", err)
		}

		part, id, rel, ok := splitEntryName(header.Name)
		if !ok {
			report.Skipped = append(report.Skipped, "an entry with an unsafe name was ignored")

			continue
		}

		if part == "" || !t.Parts[part] {
			continue
		}

		switch part {
		case partDatabases:
			name := strings.TrimSuffix(id, ".sql")
			if !t.Databases[name] || t.RestoreDatabase == nil || header.Typeflag != tar.TypeReg {
				report.Skipped = append(report.Skipped, "database "+name+": not restored")

				continue
			}

			if err := t.RestoreDatabase(name, tr); err != nil {
				return report, fmt.Errorf("restoring database %s: %w", name, err)
			}

			touched[partDatabases] = true
		case partMail, partFiles:
			dest := t.MailDirs[id]
			if part == partFiles {
				dest = t.DocRoots[id]
			}

			if dest == "" {
				continue
			}

			own := t.MailOwner
			run := func(fn func() error) error { return fn() }

			if part == partFiles {
				own = nil

				if t.AsAccount != nil {
					run = t.AsAccount
				}
			}

			if err := run(func() error { return extractEntry(tr, header, dest, rel, own, part == partFiles) }); err != nil {
				report.Skipped = append(report.Skipped, header.Name+": "+err.Error())

				continue
			}

			touched[part] = true
		}
	}

	// Drain to the end so the final chunk is authenticated.
	if _, err := io.Copy(io.Discard, gz); err != nil {
		return report, fmt.Errorf("the backup is damaged: %w", err)
	}

	for _, part := range []string{partDatabases, partMail, partFiles} {
		if touched[part] {
			report.Restored = append(report.Restored, part)
		}
	}

	return report, nil
}

// splitEntryName splits "files/<id>/a/b" into its part, id and cleaned
// relative path. ok is false for a name that is absolute, climbs out, or is
// otherwise not a plain relative path.
func splitEntryName(name string) (part, id, rel string, ok bool) {
	if name == manifestName {
		return "", "", "", true
	}

	if strings.HasPrefix(name, "/") || strings.ContainsRune(name, 0) || strings.Contains(name, `\`) {
		return "", "", "", false
	}

	for _, segment := range strings.Split(strings.TrimSuffix(name, "/"), "/") {
		if segment == ".." || segment == "" {
			return "", "", "", false
		}
	}

	cleaned := path.Clean(name)

	segments := strings.SplitN(cleaned, "/", 3)
	if len(segments) < 2 {
		return "", "", "", false
	}

	part, id = segments[0], segments[1]

	if part == partDatabases {
		return part, id, "", true
	}

	if part != partFiles && part != partMail {
		return "", "", "", false
	}

	if len(segments) == 3 {
		rel = segments[2]
	}

	return part, id, rel, true
}

// extractEntry writes one directory, file or inside-pointing link below dest.
// Every path is resolved through an os.Root on dest, and no component of it may
// be a link, so an entry cannot leave dest through a link an earlier entry (or
// the live folder) holds. own, when set, becomes the owner of everything
// created: the owner an archive names is never used. links says whether link
// entries are recreated at all.
func extractEntry(tr io.Reader, header *tar.Header, dest, rel string, own *owner, links bool) error {
	if _, err := os.Lstat(dest); errors.Is(err, fs.ErrNotExist) {
		if err := mkdirNoFollow(dest, 0o750); err != nil {
			return err
		}

		if own != nil {
			if err := os.Lchown(dest, int(own.uid), int(own.gid)); err != nil {
				return err
			}
		}
	}

	if info, err := os.Lstat(dest); err != nil {
		return err
	} else if !info.IsDir() {
		return errors.New("a link or file is in the way of a folder")
	}

	root, err := os.OpenRoot(dest)
	if err != nil {
		return err
	}

	defer func() { _ = root.Close() }()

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
		return mkdirInRoot(root, rel, mode|0o700, own)
	case tar.TypeReg:
		if err := mkdirInRoot(root, filepath.Dir(rel), 0o750, own); err != nil {
			return err
		}

		// A link already at the destination is replaced, never written through.
		if info, err := root.Lstat(rel); err == nil && info.Mode()&fs.ModeSymlink != 0 {
			if err := root.Remove(rel); err != nil {
				return err
			}
		}

		f, err := root.OpenFile(rel, os.O_WRONLY|os.O_CREATE|os.O_TRUNC|syscall.O_NOFOLLOW, mode)
		if err != nil {
			return err
		}

		if _, err := io.Copy(f, tr); err != nil {
			_ = f.Close()

			return err
		}

		if err := f.Close(); err != nil {
			return err
		}

		_ = root.Chtimes(rel, time.Now(), header.ModTime)

		return setOwner(root, rel, own)
	case tar.TypeSymlink:
		if !links {
			return errors.New("links are not restored here")
		}

		if !linkStaysInside(rel, header.Linkname) {
			return errors.New("a link that leaves the folder")
		}

		if err := mkdirInRoot(root, filepath.Dir(rel), 0o750, own); err != nil {
			return err
		}

		_ = root.Remove(rel)

		return root.Symlink(header.Linkname, rel)
	}

	return errors.New("not a regular file, folder or link")
}

func setOwner(root *os.Root, rel string, own *owner) error {
	if own == nil {
		return nil
	}

	return root.Lchown(rel, int(own.uid), int(own.gid))
}

// mkdirInRoot creates rel and any missing parents inside root. Every component
// must be a real folder: a link is refused even when it points inside root.
func mkdirInRoot(root *os.Root, rel string, mode fs.FileMode, own *owner) error {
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

			return errors.New("a link or file is in the way of a folder")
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

		if err := setOwner(root, dir, own); err != nil {
			return err
		}
	}

	return nil
}

// mkdirNoFollow creates dir and any missing parents, refusing to pass through
// a link: a link planted in a live site must not redirect a restore.
func mkdirNoFollow(dir string, mode fs.FileMode) error {
	info, err := os.Lstat(dir)
	if err == nil {
		if info.IsDir() {
			return nil
		}

		return errors.New("a link or file is in the way of a folder")
	}

	if !errors.Is(err, fs.ErrNotExist) {
		return err
	}

	if err := mkdirNoFollow(filepath.Dir(dir), 0o750); err != nil {
		return err
	}

	if err := os.Mkdir(dir, mode); err != nil && !errors.Is(err, fs.ErrExist) {
		return err
	}

	return nil
}
