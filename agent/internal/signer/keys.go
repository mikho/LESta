package signer

import (
	"crypto/ed25519"
	"crypto/rand"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"syscall"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// MaxKeys is how many operation keys may exist at once; a node pins at most this many.
const MaxKeys = 4

var keyFilePattern = regexp.MustCompile(`^operation-signing-v([1-9][0-9]{0,4})\.key$`)

// KeyFileName is the file key id is kept in.
func KeyFileName(id int) string {
	return fmt.Sprintf("operation-signing-v%d.key", id)
}

// LoadKeys reads every key in dir. dir must belong to the running user and be writable by no one
// else; each key file must be a regular file of exactly 32 bytes (the Ed25519 seed), belong to
// the running user and be readable by no one else. Anything else in that shape is an error, so a
// misplaced or loosened key stops the signer instead of being used.
func LoadKeys(dir string) ([]Key, error) {
	if err := checkOwned(dir, true); err != nil {
		return nil, err
	}

	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, err
	}

	var keys []Key

	for _, entry := range entries {
		match := keyFilePattern.FindStringSubmatch(entry.Name())
		if match == nil {
			continue
		}

		id, _ := strconv.Atoi(match[1])
		if id > protocol.MaxOperationKeyID {
			return nil, fmt.Errorf("%s: key id above %d", entry.Name(), protocol.MaxOperationKeyID)
		}

		seed, err := readKeyFile(filepath.Join(dir, entry.Name()))
		if err != nil {
			return nil, err
		}

		keys = append(keys, Key{ID: id, Private: ed25519.NewKeyFromSeed(seed)})
	}

	if len(keys) == 0 {
		return nil, fmt.Errorf("no operation key in %s; create one with lesta-signer keygen", dir)
	}

	if len(keys) > MaxKeys {
		return nil, fmt.Errorf("%d operation keys in %s, at most %d", len(keys), dir, MaxKeys)
	}

	return keys, nil
}

func readKeyFile(path string) ([]byte, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return nil, err
	}

	defer func() { _ = f.Close() }()

	info, err := f.Stat()
	if err != nil {
		return nil, err
	}

	if !info.Mode().IsRegular() || info.Mode().Perm()&0o077 != 0 || !ownedByMe(info) {
		return nil, fmt.Errorf("%s must be a regular file of the signer's own user, readable by no one else", path)
	}

	seed, err := io.ReadAll(io.LimitReader(f, ed25519.SeedSize+1))
	if err != nil {
		return nil, err
	}

	if len(seed) != ed25519.SeedSize {
		return nil, fmt.Errorf("%s must hold exactly %d bytes", path, ed25519.SeedSize)
	}

	return seed, nil
}

func checkOwned(dir string, private bool) error {
	info, err := os.Lstat(dir)
	if err != nil {
		return err
	}

	if !info.IsDir() || !ownedByMe(info) {
		return fmt.Errorf("%s must be a directory of the signer's own user", dir)
	}

	if private && info.Mode().Perm()&0o022 != 0 {
		return fmt.Errorf("%s must be writable by its owner only", dir)
	}

	return nil
}

func ownedByMe(info os.FileInfo) bool {
	stat, ok := info.Sys().(*syscall.Stat_t)

	return ok && int(stat.Uid) == os.Geteuid()
}

// GenerateKey creates the next key in dir (one above the highest there) and returns its id and
// public key. The file is written under a temporary name, synced and renamed, mode 0400.
func GenerateKey(dir string) (int, ed25519.PublicKey, error) {
	if err := checkOwned(dir, true); err != nil {
		return 0, nil, err
	}

	entries, err := os.ReadDir(dir)
	if err != nil {
		return 0, nil, err
	}

	next, count := 1, 0

	for _, entry := range entries {
		if match := keyFilePattern.FindStringSubmatch(entry.Name()); match != nil {
			id, _ := strconv.Atoi(match[1])
			next = max(next, id+1)
			count++
		}
	}

	if count >= MaxKeys {
		return 0, nil, fmt.Errorf("%s already holds %d keys, the most a node pins; remove a retired one first", dir, count)
	}

	if next > protocol.MaxOperationKeyID {
		return 0, nil, fmt.Errorf("no key id left below %d", protocol.MaxOperationKeyID)
	}

	seed := make([]byte, ed25519.SeedSize)
	if _, err := io.ReadFull(rand.Reader, seed); err != nil {
		return 0, nil, err
	}

	final := filepath.Join(dir, KeyFileName(next))
	tmp := final + ".tmp"

	f, err := os.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL|syscall.O_NOFOLLOW, 0o400)
	if err != nil {
		return 0, nil, err
	}

	if _, err := f.Write(seed); err != nil {
		_ = f.Close()
		_ = os.Remove(tmp)

		return 0, nil, err
	}

	if err := f.Sync(); err != nil {
		_ = f.Close()
		_ = os.Remove(tmp)

		return 0, nil, err
	}

	if err := f.Close(); err != nil {
		_ = os.Remove(tmp)

		return 0, nil, err
	}

	if err := os.Rename(tmp, final); err != nil {
		_ = os.Remove(tmp)

		return 0, nil, err
	}

	if d, err := os.Open(dir); err == nil {
		_ = d.Sync()
		_ = d.Close()
	}

	return next, ed25519.NewKeyFromSeed(seed).Public().(ed25519.PublicKey), nil
}
