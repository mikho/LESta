package backup

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
)

// schedulerCronCapability mirrors mailCapability's own established pattern
// (restore.go) of locally duplicating a capability name string constant
// rather than importing it from cmd/lesta-agent/main.go.
const schedulerCronCapability = "scheduler.account-cron.v1"

// discoverIncludedCapabilities returns the sorted list of capability names
// whose StateRoots entry exists on disk as a real, non-empty directory. A
// missing or empty root means that capability simply isn't active on this
// node (or has never rendered anything yet), not an error.
func discoverIncludedCapabilities(stateRoots map[string]string) []string {
	included := make([]string, 0, len(stateRoots))

	for capability, root := range stateRoots {
		if dirHasContent(root) {
			included = append(included, capability)
		}
	}

	sort.Strings(included)

	return included
}

func dirHasContent(root string) bool {
	entries, err := os.ReadDir(root)
	if err != nil {
		return false
	}

	return len(entries) > 0
}

// archiveStateRoots walks every included capability's own state root, plus
// every dumped database capability's own real SQL dump, and returns one
// combined gzip-compressed tar stream in memory. Each entry's name is
// prefixed by its capability string (e.g. "web.nginx.v1/sites/example.com.conf",
// "database.tenant.v1/dump.sql") so a future restore can tell which
// capability a given path belongs to.
//
// Buffering the whole archive in memory (rather than streaming straight to
// the encryption step) is a deliberate v1 bound: this capability backs up a
// single hosting node's own rendered config-plane state (nginx/bind9/mail/
// cron directories) plus now-real mysqldump/mariadb-dump output for its
// database capabilities, not arbitrary media, so the real-world size here
// stays bounded. A future pass can revisit this if a real deployment's own
// state roots or database dumps ever grow large enough for it to matter.
func archiveStateRootsTo(ctx context.Context, tw *tar.Writer, sudoBinary, agentBinaryPath string, stateRoots map[string]string, included []string, dumps []dumpFile) error {
	for _, capability := range included {
		// scheduler.account-cron.v1's own StateRoots entry contains
		// StateRoot/accounts/<run_as>, deliberately root:<run_as> mode
		// 2750 (see cron package's own ensureAccountDir doc comment) --
		// never readable by the shared lesta group this process itself
		// runs as. Root-mediated via the same sudo mechanism
		// dumpSocket/restoreSocket already use, rather than a direct
		// walk, which would fail with a permission error, confirmed
		// directly deploying to a real node.
		if capability == schedulerCronCapability && sudoBinary != "" && agentBinaryPath != "" {
			nested, err := archiveCronStatePrivileged(ctx, sudoBinary, agentBinaryPath)
			if err != nil {
				return fmt.Errorf("archiving %s: %w", capability, err)
			}

			if err := mergeNestedArchive(tw, nested, capability); err != nil {
				return fmt.Errorf("archiving %s: %w", capability, err)
			}

			continue
		}

		// mail.smtp-imap.v1's StateRoot holds the virtual mailboxes (vmail),
		// owned by the mail user and unreadable by the unprivileged daemon:
		// root-mediated like cron's state, with the same naming, so every
		// entry still lands under "mail.smtp-imap.v1/vmail/...". The mailboxes
		// are the one part that can be large, so they are copied across as
		// they arrive instead of being collected first.
		if capability == mailCapability && sudoBinary != "" && agentBinaryPath != "" {
			if err := streamMailStatePrivileged(ctx, sudoBinary, agentBinaryPath, tw, capability); err != nil {
				return fmt.Errorf("archiving %s: %w", capability, err)
			}

			continue
		}

		if err := addDirToTar(tw, stateRoots[capability], capability); err != nil {
			return fmt.Errorf("archiving %s: %w", capability, err)
		}
	}

	for _, dump := range dumps {
		if err := addFileToTar(tw, dump.path, dump.capability+"/dump.sql"); err != nil {
			return fmt.Errorf("archiving %s's own dump: %w", dump.capability, err)
		}
	}

	return nil
}

// archiveCronStatePrivileged execs this same agent binary's own
// "cron-archive-state" CLI mode via sudo, root-mediated exactly like
// dumpSocket's/restoreSocket's own mariadb-dump/mariadb invocations, and
// returns its real gzip-compressed tar of scheduler.account-cron.v1's own
// entire StateRoot (see cron.ArchiveState's own doc comment for why this
// exception exists).
func archiveCronStatePrivileged(ctx context.Context, sudoBinary, agentBinaryPath string) ([]byte, error) {
	cmd := exec.CommandContext(ctx, sudoBinary, agentBinaryPath, "cron-archive-state")

	stdout := &limitedBuffer{max: maxNodeArchiveBytes}

	var stderr bytes.Buffer
	cmd.Stdout = stdout
	cmd.Stderr = &stderr

	if err := cmd.Run(); err != nil {
		return nil, fmt.Errorf("%s: %w: %s", cmd.Path, err, strings.TrimSpace(stderr.String()))
	}

	return stdout.Bytes(), nil
}

// mergeNestedArchive decompresses a gzip-compressed tar stream produced by
// a privileged helper invocation (archiveCronStatePrivileged) and copies
// every entry into tw, renaming each one from its own root-relative name
// (e.g. "accounts/lesta-cron/jobs/sidecar/<id>.json") to
// "<prefix>/<that name>" -- the same "<capability>/..." naming convention
// addDirToTar already establishes for every other capability's own entries.
func mergeNestedArchive(tw *tar.Writer, nested []byte, prefix string) error {
	return mergeNestedStream(tw, bytes.NewReader(nested), prefix)
}

// mergeNestedStream is mergeNestedArchive over a stream, so a large archive is copied entry by entry.
func mergeNestedStream(tw *tar.Writer, nested io.Reader, prefix string) error {
	gz, err := gzip.NewReader(nested)
	if err != nil {
		return fmt.Errorf("opening nested gzip stream: %w", err)
	}
	defer gz.Close()

	tr := tar.NewReader(gz)

	for {
		hdr, err := tr.Next()
		if err == io.EOF {
			return nil
		}
		if err != nil {
			return fmt.Errorf("reading nested tar entry: %w", err)
		}

		hdr.Name = prefix + "/" + hdr.Name

		if err := tw.WriteHeader(hdr); err != nil {
			return fmt.Errorf("writing merged entry %s: %w", hdr.Name, err)
		}

		if hdr.Typeflag == tar.TypeReg {
			if _, err := io.Copy(tw, tr); err != nil {
				return fmt.Errorf("copying merged entry %s: %w", hdr.Name, err)
			}
		}
	}
}

// addDirToTar adds everything under root, named prefix/<relative path>. A name below root the walk
// cannot read (a tree a tenant made deeper than PATH_MAX, a name gone by now) is left out, not an
// error: one such name failed every whole-node backup (scan F50). root itself must be readable.
func addDirToTar(tw *tar.Writer, root, prefix string) error {
	return filepath.Walk(root, func(path string, info os.FileInfo, err error) error {
		if err != nil {
			return skipUnreadable(root, path, err)
		}

		rel, err := filepath.Rel(root, path)
		if err != nil {
			return err
		}

		name := prefix
		if rel != "." {
			name = prefix + "/" + filepath.ToSlash(rel)
		}

		if info.IsDir() {
			if rel == "." {
				return nil
			}

			hdr, err := tar.FileInfoHeader(info, "")
			if err != nil {
				return err
			}

			hdr.Name = name + "/"

			return tw.WriteHeader(hdr)
		}

		if !info.Mode().IsRegular() {
			return nil
		}

		return addWalkedRegular(tw, name, path)
	})
}

// skipUnreadable is what a whole-node walk does with an error at path: below root the name is left
// out (with its subtree), at root the walk fails.
func skipUnreadable(root, path string, err error) error {
	if path == root {
		return err
	}

	return nil
}

// addWalkedRegular adds one file the walk found. A state root can hold folders a tenant owns (cron's
// executions/<account>), where the name may be a link or a FIFO by the time it is opened: it is
// opened without following a link and without blocking, checked on the descriptor, and copied for
// exactly the size in its header, zero-filled if it shrank. A file that is gone or no longer
// regular is left out, not an error (audit A-10, 2026-12-17).
func addWalkedRegular(tw *tar.Writer, name, path string) error {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil
	}
	defer func() { _ = f.Close() }()

	info, err := f.Stat()
	if err != nil || !info.Mode().IsRegular() {
		return nil
	}

	hdr, err := tar.FileInfoHeader(info, "")
	if err != nil {
		return err
	}

	hdr.Name = name

	if err := tw.WriteHeader(hdr); err != nil {
		return err
	}

	written, err := io.CopyN(tw, f, hdr.Size)
	if err != nil && !errors.Is(err, io.EOF) {
		return fmt.Errorf("reading %s: %w", name, err)
	}

	if written < hdr.Size {
		if _, err := io.CopyN(tw, zeroReader{}, hdr.Size-written); err != nil {
			return fmt.Errorf("writing %s: %w", name, err)
		}
	}

	return nil
}
