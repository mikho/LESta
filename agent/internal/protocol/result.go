package protocol

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"syscall"
	"unicode/utf8"
)

const (
	// ResultSignatureTag starts every signed result message, so a result signature can never be
	// taken for any other signature made with the same key.
	ResultSignatureTag = "lesta/result/v1"
	// ResultKeyPath is the node's result key: the 32-byte Ed25519 seed every applier signs its
	// results with. Its directory belongs to root alone, unlike /etc/lesta/agent, which the daemon's
	// user owns.
	ResultKeyPath = "/etc/lesta/applier/result.key"
	// MaxResultErrors and MaxResultErrorMessageBytes keep a result's errors to 1 KiB of messages.
	MaxResultErrors            = 4
	MaxResultErrorMessageBytes = 256
)

// SignedResult is a result as the node reports it: the canonical result envelope R, base64
// encoded, and the Ed25519 signature over ResultSignatureTag, 0x00 and R made with the node's
// result key.
type SignedResult struct {
	Signed    string `json:"signed"`
	Signature string `json:"signature"`
}

// ErrNoResultKey is a node that has no result key yet (not enrolled since results are signed).
var ErrNoResultKey = errors.New("this node has no result key; enroll it again")

// CanonicalResult encodes a result envelope canonically (the encoding request_digest uses).
func CanonicalResult(result ResultEnvelope) ([]byte, error) {
	return canonical(result)
}

// SignResult caps result's errors, encodes it canonically and signs it with key.
func SignResult(result ResultEnvelope, key ed25519.PrivateKey) (SignedResult, error) {
	result.Errors = capErrors(result.Errors)

	envelope, err := CanonicalResult(result)
	if err != nil {
		return SignedResult{}, err
	}

	message := make([]byte, 0, len(ResultSignatureTag)+1+len(envelope))
	message = append(message, ResultSignatureTag...)
	message = append(message, 0)
	message = append(message, envelope...)

	return SignedResult{
		Signed:    base64.StdEncoding.EncodeToString(envelope),
		Signature: base64.StdEncoding.EncodeToString(ed25519.Sign(key, message)),
	}, nil
}

// capErrors keeps the first MaxResultErrors errors, each message cut to
// MaxResultErrorMessageBytes on a character boundary, so no result carries long output (and what
// may be in it) to the panel.
func capErrors(errs []ResultError) []ResultError {
	if errs == nil {
		return []ResultError{}
	}

	if len(errs) > MaxResultErrors {
		errs = errs[:MaxResultErrors]
	}

	capped := make([]ResultError, len(errs))

	for i, e := range errs {
		if len(e.Message) > MaxResultErrorMessageBytes {
			cut := MaxResultErrorMessageBytes
			for cut > 0 && !utf8.RuneStart(e.Message[cut]) {
				cut--
			}

			e.Message = e.Message[:cut]
		}

		capped[i] = e
	}

	return capped
}

// LoadResultKey reads the result key at path. The file must be a regular file of exactly 32
// bytes, owned by root and readable by no one else (mode 0400), in a directory owned by root that
// no one else may write. A missing file is ErrNoResultKey; anything else wrong is an error.
func LoadResultKey(path string) (ed25519.PrivateKey, error) {
	dir, err := os.Lstat(filepath.Dir(path))
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return nil, ErrNoResultKey
		}

		return nil, err
	}

	if !dir.IsDir() || !ownedByRoot(dir) || dir.Mode().Perm()&0o022 != 0 {
		return nil, fmt.Errorf("%s must be a directory owned by root that no one else may write", filepath.Dir(path))
	}

	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if errors.Is(err, os.ErrNotExist) {
		return nil, ErrNoResultKey
	}

	if err != nil {
		return nil, err
	}

	defer func() { _ = f.Close() }()

	info, err := f.Stat()
	if err != nil {
		return nil, err
	}

	if !info.Mode().IsRegular() || !ownedByRoot(info) || info.Mode().Perm() != 0o400 {
		return nil, fmt.Errorf("%s must be a regular file owned by root with mode 0400", path)
	}

	seed, err := io.ReadAll(io.LimitReader(f, ed25519.SeedSize+1))
	if err != nil {
		return nil, err
	}

	if len(seed) != ed25519.SeedSize {
		return nil, fmt.Errorf("%s must hold exactly %d bytes", path, ed25519.SeedSize)
	}

	return ed25519.NewKeyFromSeed(seed), nil
}

// EnsureResultKey returns the public half of the result key at path, creating the key first when
// there is none: its directory with mode 0700 when that is missing too, then the seed with mode
// 0400, written to a temporary file and renamed into place. Run as root. A key that is there is
// loaded with LoadResultKey's checks and never replaced.
func EnsureResultKey(path string) (ed25519.PublicKey, error) {
	key, err := LoadResultKey(path)
	if err == nil {
		return key.Public().(ed25519.PublicKey), nil
	}

	if !errors.Is(err, ErrNoResultKey) {
		return nil, err
	}

	if err := os.Mkdir(filepath.Dir(path), 0o700); err != nil && !errors.Is(err, os.ErrExist) {
		return nil, err
	}

	seed := make([]byte, ed25519.SeedSize)
	if _, err := rand.Read(seed); err != nil {
		return nil, err
	}

	tmp := path + ".new"
	_ = os.Remove(tmp)

	f, err := os.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL|syscall.O_NOFOLLOW, 0o400)
	if err != nil {
		return nil, err
	}

	if _, err := f.Write(seed); err != nil {
		_ = f.Close()
		_ = os.Remove(tmp)

		return nil, err
	}

	if err := f.Sync(); err != nil {
		_ = f.Close()
		_ = os.Remove(tmp)

		return nil, err
	}

	if err := f.Close(); err != nil {
		_ = os.Remove(tmp)

		return nil, err
	}

	if err := os.Link(tmp, path); err != nil {
		_ = os.Remove(tmp)

		return nil, err
	}

	_ = os.Remove(tmp)

	key, err = LoadResultKey(path)
	if err != nil {
		return nil, err
	}

	return key.Public().(ed25519.PublicKey), nil
}

func ownedByRoot(info os.FileInfo) bool {
	stat, ok := info.Sys().(*syscall.Stat_t)

	return ok && stat.Uid == 0
}
