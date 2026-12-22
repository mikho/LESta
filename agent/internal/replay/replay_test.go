package replay

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

var now = time.Date(2026, 11, 28, 10, 0, 0, 0, time.UTC)

func id(n int) string {
	return fmt.Sprintf("%032x", n+1)
}

func TestAdmitRefusesTheSameIDTwice(t *testing.T) {
	store := &Store{Path: filepath.Join(t.TempDir(), "operation-ids")}
	expires := now.Add(protocol.DefaultOperationLifetime)

	if err := store.Admit(id(1), expires, now); err != nil {
		t.Fatal(err)
	}

	if err := store.Admit(id(1), expires, now); !errors.Is(err, ErrReplayed) {
		t.Fatalf("got %v, want replayed", err)
	}

	// After a restart the record is read back from disk.
	restarted := &Store{Path: store.Path}
	if err := restarted.Admit(id(1), expires, now.Add(time.Minute)); !errors.Is(err, ErrReplayed) {
		t.Fatalf("after a restart: got %v, want replayed", err)
	}
}

func TestAdmitLetsExactlyOneOfTwoConcurrentRun(t *testing.T) {
	store := &Store{Path: filepath.Join(t.TempDir(), "operation-ids")}

	var (
		admitted atomic.Int32
		wg       sync.WaitGroup
	)

	for range 8 {
		wg.Add(1)

		go func() {
			defer wg.Done()

			if store.Admit(id(7), now.Add(time.Minute), now) == nil {
				admitted.Add(1)
			}
		}()
	}

	wg.Wait()

	if admitted.Load() != 1 {
		t.Fatalf("%d admitted, want exactly 1", admitted.Load())
	}
}

func TestAdmitDropsExpiredEntries(t *testing.T) {
	store := &Store{Path: filepath.Join(t.TempDir(), "operation-ids")}
	expires := now.Add(protocol.DefaultOperationLifetime)

	_ = store.Admit(id(1), expires, now)

	later := expires.Add(protocol.OperationClockSkew + time.Millisecond)
	if err := store.Admit(id(2), later.Add(time.Minute), later); err != nil {
		t.Fatal(err)
	}

	raw, _ := os.ReadFile(store.Path)
	if string(raw) != fmt.Sprintf("%s %d\n", id(2), later.Add(time.Minute).UnixMilli()) {
		t.Fatalf("store holds %q", raw)
	}
}

func TestAdmitRefusesWhenFull(t *testing.T) {
	store := &Store{Path: filepath.Join(t.TempDir(), "operation-ids")}
	entries := make(map[string]int64, MaxEntries)

	for n := range MaxEntries {
		entries[id(n)] = now.Add(time.Hour).UnixMilli()
	}

	if err := store.write(entries); err != nil {
		t.Fatal(err)
	}

	if err := store.Admit(id(MaxEntries+1), now.Add(time.Minute), now); !errors.Is(err, ErrFull) {
		t.Fatalf("got %v, want full", err)
	}
}

func TestAdmitRefusesAnUnreadableStore(t *testing.T) {
	for name, content := range map[string]string{
		"garbage":       "not a store\n",
		"bad id":        "../../etc/passwd 1\n",
		"zero id":       "00000000000000000000000000000000 1\n",
		"bad timestamp": id(1) + " soon\n",
	} {
		t.Run(name, func(t *testing.T) {
			store := &Store{Path: filepath.Join(t.TempDir(), "operation-ids")}
			_ = os.WriteFile(store.Path, []byte(content), 0o600)

			if err := store.Admit(id(2), now.Add(time.Minute), now); err == nil {
				t.Fatal("admitted with an unreadable store")
			}
		})
	}

	store := &Store{Path: filepath.Join(t.TempDir(), "operation-ids")}
	target := filepath.Join(t.TempDir(), "elsewhere")
	_ = os.WriteFile(target, nil, 0o600)
	_ = os.Symlink(target, store.Path)

	if err := store.Admit(id(2), now.Add(time.Minute), now); err == nil {
		t.Fatal("followed a symlink")
	}
}

func TestAdmitRefusesAMalformedID(t *testing.T) {
	store := &Store{Path: filepath.Join(t.TempDir(), "operation-ids")}

	if err := store.Admit("../x", now.Add(time.Minute), now); err == nil {
		t.Fatal("admitted a malformed id")
	}
}

// RF-4: with the clock set back, an operation that expired and whose entry was
// dropped would be admitted again; the latest time seen still refuses it.
func TestAdmitRefusesAnExpiredOperationAfterTheClockIsSetBack(t *testing.T) {
	store := &Store{Path: filepath.Join(t.TempDir(), "operation-ids")}
	expires := now.Add(protocol.DefaultOperationLifetime)

	if err := store.Admit(id(1), expires, now); err != nil {
		t.Fatal(err)
	}

	later := expires.Add(protocol.OperationClockSkew + time.Hour)
	if err := store.Admit(id(2), later.Add(time.Minute), later); err != nil {
		t.Fatal(err)
	}

	// id(1)'s entry is gone; the clock goes back to when it was still valid.
	err := (&Store{Path: store.Path}).Admit(id(1), expires, now)
	if !errors.Is(err, ErrClockBehind) {
		t.Fatalf("got %v, want the operation refused as expired", err)
	}

	if err := store.Admit(id(3), later.Add(time.Minute), now); err != nil {
		t.Fatalf("an operation valid at the latest time is still admitted: %v", err)
	}
}
