// Package replay records the operation IDs an applier instance accepted, so a signed operation
// runs at most once. An ID is written to disk (temporary file, fsync, rename, fsync of the
// directory) before its operation runs: a crash can lose an operation, never run it twice. An entry
// is dropped once its operation expired more than the allowed clock skew ago, since no node would
// accept that operation any more anyway.
package replay

import (
	"bufio"
	"bytes"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// MaxEntries bounds the store. Fifteen minutes of operations never come close; reaching it means
// something floods the node, and new operations are refused until entries expire.
const MaxEntries = 65536

var (
	// ErrReplayed is an operation ID already accepted.
	ErrReplayed = errors.New("replayed")
	// ErrFull is a store at MaxEntries.
	ErrFull = errors.New("replay_store_full")
)

// Store is one applier instance's record of accepted operation IDs, kept in one file.
type Store struct {
	Path string

	mu sync.Mutex
}

// Admit records id, valid until expires, unless it is already recorded. It returns ErrReplayed for
// an ID seen before, ErrFull when the store is full, and any other error when the record cannot
// be read or written; only a nil return lets the operation run.
func (s *Store) Admit(id string, expires, now time.Time) error {
	if !protocol.IsOperationID(id) {
		return fmt.Errorf("operation id %q is malformed", id)
	}

	s.mu.Lock()
	defer s.mu.Unlock()

	entries, err := s.read()
	if err != nil {
		return err
	}

	cutoff := now.Add(-protocol.OperationClockSkew).UnixMilli()
	kept := make(map[string]int64, len(entries)+1)

	for entryID, until := range entries {
		if until >= cutoff {
			kept[entryID] = until
		}
	}

	if _, seen := kept[id]; seen {
		return ErrReplayed
	}

	if len(kept) >= MaxEntries {
		return ErrFull
	}

	kept[id] = expires.UnixMilli()

	return s.write(kept)
}

// read parses the store: one "<operation id> <expires, unix milliseconds>" line per entry. A
// missing file is an empty store; anything else that does not parse is an error, never a reset.
func (s *Store) read() (map[string]int64, error) {
	f, err := os.OpenFile(s.Path, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if errors.Is(err, os.ErrNotExist) {
		return map[string]int64{}, nil
	}

	if err != nil {
		return nil, err
	}

	defer func() { _ = f.Close() }()

	entries := map[string]int64{}
	scanner := bufio.NewScanner(f)

	for scanner.Scan() {
		id, until, ok := strings.Cut(scanner.Text(), " ")
		millis, perr := strconv.ParseInt(until, 10, 64)

		if !ok || perr != nil || !protocol.IsOperationID(id) {
			return nil, fmt.Errorf("%s: unreadable line %q", s.Path, scanner.Text())
		}

		entries[id] = millis
	}

	if err := scanner.Err(); err != nil {
		return nil, err
	}

	if len(entries) > MaxEntries {
		return nil, fmt.Errorf("%s holds %d entries, more than %d", s.Path, len(entries), MaxEntries)
	}

	return entries, nil
}

func (s *Store) write(entries map[string]int64) error {
	ids := make([]string, 0, len(entries))
	for id := range entries {
		ids = append(ids, id)
	}

	slices.Sort(ids)

	var content bytes.Buffer
	for _, id := range ids {
		fmt.Fprintf(&content, "%s %d\n", id, entries[id])
	}

	tmp := s.Path + ".tmp"
	_ = os.Remove(tmp)

	f, err := os.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL|syscall.O_NOFOLLOW, 0o600)
	if err != nil {
		return err
	}

	if _, err := f.Write(content.Bytes()); err != nil {
		_ = f.Close()

		return err
	}

	if err := f.Sync(); err != nil {
		_ = f.Close()

		return err
	}

	if err := f.Close(); err != nil {
		return err
	}

	if err := os.Rename(tmp, s.Path); err != nil {
		return err
	}

	dir, err := os.Open(filepath.Dir(s.Path))
	if err != nil {
		return err
	}

	defer func() { _ = dir.Close() }()

	return dir.Sync()
}
