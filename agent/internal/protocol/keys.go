package protocol

import (
	"bytes"
	"crypto/ed25519"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"strconv"
	"syscall"
)

// OperationKeysPath is where a node pins the operation keys it trusts, written at enrollment.
const OperationKeysPath = "/etc/lesta/agent/operation-keys"

// MaxPinnedOperationKeys is how many operation keys a node pins at most.
const MaxPinnedOperationKeys = 4

var keyLinePattern = regexp.MustCompile(`^([1-9][0-9]{0,4}):([0-9a-f]{64})$`)

// ParseOperationKeys parses a pinned keys file: one ID:HEX line per key (ID 1 to 65535, the
// 32-byte public key as 64 lower-case hex digits), 1 to 4 lines, each ID once. Anything else is
// an error.
func ParseOperationKeys(content []byte) (OperationKeys, error) {
	lines := bytes.Split(bytes.TrimSuffix(content, []byte("\n")), []byte("\n"))
	if len(content) == 0 || len(lines) > MaxPinnedOperationKeys {
		return nil, fmt.Errorf("the operation keys file must hold 1 to %d keys", MaxPinnedOperationKeys)
	}

	keys := OperationKeys{}

	for _, line := range lines {
		match := keyLinePattern.FindSubmatch(line)
		if match == nil {
			return nil, fmt.Errorf("unreadable operation key line %q", line)
		}

		id, _ := strconv.Atoi(string(match[1]))
		if id > MaxOperationKeyID {
			return nil, fmt.Errorf("operation key id %d is above %d", id, MaxOperationKeyID)
		}

		if _, dup := keys[id]; dup {
			return nil, fmt.Errorf("operation key id %d is listed twice", id)
		}

		public, _ := hex.DecodeString(string(match[2]))
		keys[id] = ed25519.PublicKey(public)
	}

	return keys, nil
}

// ErrNoOperationKeys is a node that has not pinned operation keys yet (not enrolled since signed
// operations exist).
var ErrNoOperationKeys = errors.New("this node has no operation keys; enroll it again")

// LoadOperationKeys reads the pinned keys at path. The file must be a regular file owned by root
// that no one else may write.
func LoadOperationKeys(path string) (OperationKeys, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if errors.Is(err, os.ErrNotExist) {
		return nil, ErrNoOperationKeys
	}

	if err != nil {
		return nil, err
	}

	defer func() { _ = f.Close() }()

	info, err := f.Stat()
	if err != nil {
		return nil, err
	}

	stat, ok := info.Sys().(*syscall.Stat_t)
	if !info.Mode().IsRegular() || !ok || stat.Uid != 0 || info.Mode().Perm()&0o022 != 0 {
		return nil, fmt.Errorf("%s must be a regular file owned by root that no one else may write", path)
	}

	content, err := io.ReadAll(io.LimitReader(f, 1024))
	if err != nil {
		return nil, err
	}

	return ParseOperationKeys(content)
}
