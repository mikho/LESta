package backup

import (
	"archive/tar"
	"compress/gzip"
	"context"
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

	"github.com/mikho/LESta/agent/internal/safepath"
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

// maxArchiveEntries is the most entries (folders, files and links, the manifest included) an
// account archive may hold when it is imported or restored, 1,000,000. A real account with that
// many files is far past what a 5 GB backup holds in practice; the cap keeps a crafted archive of
// empty entries from running a restore for hours or filling the mail root with inodes. A var so
// the tests can lower it.
var maxArchiveEntries = 1_000_000

// maxEntryNameBytes and maxEntryDepth bound one entry's name: a restore creates every folder on
// the way through an os.Root, which resolves each prefix from the top, so one entry costs the
// square of its depth with no context check inside it, and a tree deeper than PATH_MAX breaks every
// later whole-node walk (scan F49, F50). A name past either bound is never written, imported or
// restored.
const (
	maxEntryNameBytes = 3072
	maxEntryDepth     = 128
)

// maxTrailingBytes is the most decompressed data an archive may hold after the end of its tar:
// tar's own record padding (GNU tar pads to 10 KiB). More is refused instead of decompressed with
// no limit (scan F47, F117).
const maxTrailingBytes = 1 << 20

// errTrailingData is returned for an archive with more than maxTrailingBytes after its tar end.
var errTrailingData = errors.New("the archive holds data after its end")

// drainTrailer reads what follows the tar end, so a gzip checksum or the sealed stream's final
// chunk is verified, and refuses more than maxTrailingBytes of it.
func drainTrailer(r io.Reader) error {
	n, err := io.Copy(io.Discard, io.LimitReader(r, maxTrailingBytes+1))
	if err != nil {
		return err
	}

	if n > maxTrailingBytes {
		return errTrailingData
	}

	return nil
}

// errRestoreTooLarge is returned when an archive expands to more than a restore's byte budget.
var errRestoreTooLarge = errors.New("the backup expands to more than the restore limit")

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

		if err := count(partDatabases, info.Size()); err != nil {
			return report, err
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
// worth keeping and are inconsistent with a restored mailbox. A backup leaves
// them out, so an archive that holds one was not made by a backup: an import
// refuses it and a restore skips it, because Dovecot reads these binary files
// as its own and they would come from whoever built the archive (audit A-13).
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

		if _, _, _, ok := splitEntryName(name); !ok {
			report.Skipped = append(report.Skipped, name[:min(len(name), 200)]+"...: the path is too long or too deep to restore")

			if d.IsDir() {
				return filepath.SkipDir
			}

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
			if err != nil || !safepath.LinkStaysInside(rel, target) {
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
// valid, and one that grows is cut at its recorded size. The size is counted
// against the limit before a byte is read: a sparse file costs the tenant no
// quota, and copying terabytes of holes first held the backup for hours (scan
// F33).
func addRegular(tw *tar.Writer, name, path string, count func(int64) error, report *archiveReport) error {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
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

	if err := count(header.Size); err != nil {
		return err
	}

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

	return nil
}

type zeroReader struct{}

func (zeroReader) Read(p []byte) (int, error) {
	clear(p)

	return len(p), nil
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
	// MaxBytes is how much the archive may expand to: every byte read out of
	// it counts, whatever its headers claim. Zero means maxImportExpandedBytes,
	// the most an import accepts.
	MaxBytes int64
}

// budgetReader returns errRestoreTooLarge once more than remaining bytes have
// been read through it.
type budgetReader struct {
	r         io.Reader
	remaining int64
	exceeded  bool
}

func (b *budgetReader) Read(p []byte) (int, error) {
	if b.remaining <= 0 {
		b.exceeded = true

		return 0, errRestoreTooLarge
	}

	if int64(len(p)) > b.remaining {
		p = p[:b.remaining]
	}

	n, err := b.r.Read(p)
	b.remaining -= int64(n)

	return n, err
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
//
// The restore stops with an error when ctx ends, when the archive holds more
// than maxArchiveEntries entries, or when it expands to more than t.MaxBytes.
func restoreAccountArchive(ctx context.Context, r io.Reader, hexKey string, t restoreTarget) (restoreReport, error) {
	report := restoreReport{}

	sr, err := newSealReader(r, hexKey)
	if err != nil {
		return report, err
	}

	gz, err := gzip.NewReader(sr)
	if err != nil {
		return report, fmt.Errorf("the backup is not readable: %w", err)
	}

	maxBytes := t.MaxBytes
	if maxBytes <= 0 {
		maxBytes = maxImportExpandedBytes
	}

	budget := &budgetReader{r: gz, remaining: maxBytes}
	tr := tar.NewReader(budget)
	touched := map[string]bool{}
	entries := 0

	for {
		if err := ctx.Err(); err != nil {
			return report, err
		}

		header, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}

		if budget.exceeded {
			return report, errRestoreTooLarge
		}

		if err != nil {
			return report, fmt.Errorf("reading the backup: %w", err)
		}

		if entries++; entries > maxArchiveEntries {
			return report, fmt.Errorf("the backup holds more than %d entries", maxArchiveEntries)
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
				if budget.exceeded {
					return report, errRestoreTooLarge
				}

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

			if part == partMail && isMailCacheFile(path.Base(rel)) {
				report.Skipped = append(report.Skipped, header.Name+": a Dovecot index file is never restored")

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
				if budget.exceeded {
					return report, errRestoreTooLarge
				}

				report.Skipped = append(report.Skipped, header.Name+": "+err.Error())

				continue
			}

			touched[part] = true
		}
	}

	// Drain to the end so the final chunk is authenticated.
	if err := drainTrailer(gz); err != nil {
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

	if len(name) > maxEntryNameBytes || strings.Count(strings.TrimSuffix(name, "/"), "/") >= maxEntryDepth {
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

// extractEntry writes one directory, file or inside-pointing link below dest
// (safepath.Extract: every path is resolved through an os.Root on dest, and no
// component of it may be a link, so an entry cannot leave dest through a link
// an earlier entry or the live folder holds). own, when set, becomes the owner of everything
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

	var creator *safepath.Owner
	if own != nil {
		creator = &safepath.Owner{UID: own.uid, GID: own.gid}
	}

	return safepath.Extract(root, rel, header, tr, creator, links)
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
