// Package release reads and checks signed agent releases: a manifest of fixed lines, its Ed25519
// signature by an offline release key, and the release keys a node pins.
//
// A manifest is accepted only when it is byte for byte the text Encode writes for its own fields,
// so there is exactly one way to write each release: an extra line, a carriage return, another
// order, an uppercase hex digit or a leading zero is a refusal, not something to be lenient about.
package release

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
	"strings"
	"syscall"
)

const (
	// Magic is the manifest's first line.
	Magic = "lesta-release-v1"

	// KeysPath is where a node pins the release keys it trusts: root-owned, in the applier's
	// directory, which the daemon's user cannot write.
	KeysPath = "/etc/lesta/applier/release-keys"

	// MaxKeys is how many release keys a node pins at most.
	MaxKeys = 4

	// MaxManifestBytes bounds a manifest download.
	MaxManifestBytes = 4096

	// MaxBinaryBytes bounds a release's binary.
	MaxBinaryBytes = 64 << 20

	// SignatureSize is the size of manifest.sig: the raw Ed25519 signature.
	SignatureSize = ed25519.SignatureSize
)

var (
	numberPart = `(0|[1-9][0-9]{0,4})`
	// VersionPattern is three decimal numbers 0 to 99999 without leading zeros.
	VersionPattern = regexp.MustCompile(`^` + numberPart + `\.` + numberPart + `\.` + numberPart + `$`)
	wordPattern    = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,63}$`)
	commitPattern  = regexp.MustCompile(`^[0-9a-f]{40}$`)
	sizePattern    = regexp.MustCompile(`^[1-9][0-9]{0,8}$`)
	hexKeyPattern  = regexp.MustCompile(`^[0-9a-f]{64}$`)
)

// Manifest is one release's fields, in manifest order.
type Manifest struct {
	Component   string
	Version     string
	Target      string
	Commit      string
	File        string
	Size        int64
	SHA256      string
	ReleaseKeys []string
}

// Encode writes the manifest's canonical text: each line ended by one line feed, in fixed order.
func (m Manifest) Encode() []byte {
	var b strings.Builder

	b.WriteString(Magic + "\n")
	b.WriteString("component=" + m.Component + "\n")
	b.WriteString("version=" + m.Version + "\n")
	b.WriteString("target=" + m.Target + "\n")
	b.WriteString("commit=" + m.Commit + "\n")
	b.WriteString("file=" + m.File + "\n")
	b.WriteString("size=" + strconv.FormatInt(m.Size, 10) + "\n")
	b.WriteString("sha256=" + m.SHA256 + "\n")
	b.WriteString("release_keys=" + strings.Join(m.ReleaseKeys, ",") + "\n")

	return []byte(b.String())
}

var fieldOrder = []string{"component", "version", "target", "commit", "file", "size", "sha256", "release_keys"}

// Parse reads a manifest and refuses anything that is not exactly its own canonical text.
func Parse(raw []byte) (Manifest, error) {
	if len(raw) > MaxManifestBytes {
		return Manifest{}, errors.New("the manifest is larger than 4096 bytes")
	}

	if !bytes.HasSuffix(raw, []byte("\n")) {
		return Manifest{}, errors.New("the manifest does not end with a line feed")
	}

	lines := strings.Split(strings.TrimSuffix(string(raw), "\n"), "\n")
	if len(lines) != len(fieldOrder)+1 || lines[0] != Magic {
		return Manifest{}, fmt.Errorf("the manifest must be %q followed by exactly %d lines", Magic, len(fieldOrder))
	}

	values := make(map[string]string, len(fieldOrder))

	for i, name := range fieldOrder {
		value, ok := strings.CutPrefix(lines[i+1], name+"=")
		if !ok {
			return Manifest{}, fmt.Errorf("line %d of the manifest must be %s=", i+2, name)
		}

		values[name] = value
	}

	m := Manifest{
		Component: values["component"],
		Version:   values["version"],
		Target:    values["target"],
		Commit:    values["commit"],
		File:      values["file"],
		SHA256:    values["sha256"],
	}

	switch {
	case !wordPattern.MatchString(m.Component):
		return Manifest{}, errors.New("the manifest's component is not valid")
	case !VersionPattern.MatchString(m.Version):
		return Manifest{}, errors.New("the manifest's version must be three numbers 0 to 99999 without leading zeros")
	case !wordPattern.MatchString(m.Target):
		return Manifest{}, errors.New("the manifest's target is not valid")
	case !commitPattern.MatchString(m.Commit):
		return Manifest{}, errors.New("the manifest's commit must be 40 lowercase hex digits")
	case !wordPattern.MatchString(m.File):
		return Manifest{}, errors.New("the manifest's file is not valid")
	case !sizePattern.MatchString(values["size"]):
		return Manifest{}, errors.New("the manifest's size must be a decimal number without leading zeros")
	case !hexKeyPattern.MatchString(m.SHA256):
		return Manifest{}, errors.New("the manifest's sha256 must be 64 lowercase hex digits")
	}

	m.Size, _ = strconv.ParseInt(values["size"], 10, 64)
	if m.Size > MaxBinaryBytes {
		return Manifest{}, errors.New("the manifest's size is above 64 MiB")
	}

	keys, err := parseKeyList(strings.Split(values["release_keys"], ","))
	if err != nil {
		return Manifest{}, fmt.Errorf("the manifest's release_keys: %w", err)
	}

	m.ReleaseKeys = keys

	if !bytes.Equal(m.Encode(), raw) {
		return Manifest{}, errors.New("the manifest is not in its canonical form")
	}

	return m, nil
}

// Expect is what the verifier asked for.
type Expect struct {
	Component string
	Version   string
	Target    string
	File      string
}

// Verify checks that signature is a pinned key's Ed25519 signature over the exact manifest bytes,
// and that the manifest is canonical and is the release that was asked for.
func Verify(raw, signature []byte, pinned []ed25519.PublicKey, want Expect) (Manifest, error) {
	if len(signature) != SignatureSize {
		return Manifest{}, errors.New("the manifest signature must be 64 bytes")
	}

	m, err := Parse(raw)
	if err != nil {
		return Manifest{}, err
	}

	verified := false

	for _, key := range pinned {
		if ed25519.Verify(key, raw, signature) {
			verified = true

			break
		}
	}

	if !verified {
		return Manifest{}, errors.New("the manifest is not signed by a release key this node pins")
	}

	if m.Component != want.Component || m.Version != want.Version || m.Target != want.Target || m.File != want.File {
		return Manifest{}, fmt.Errorf("the manifest is for %s %s %s (%s), not the %s %s %s (%s) asked for", m.Component, m.Version, m.Target, m.File, want.Component, want.Version, want.Target, want.File)
	}

	return m, nil
}

// parseKeyList checks 1 to 4 distinct 64-hex public keys.
func parseKeyList(keys []string) ([]string, error) {
	if len(keys) == 0 || len(keys) > MaxKeys {
		return nil, fmt.Errorf("must list 1 to %d keys", MaxKeys)
	}

	seen := make(map[string]bool, len(keys))

	for _, key := range keys {
		if !hexKeyPattern.MatchString(key) {
			return nil, errors.New("each key must be 64 lowercase hex digits")
		}

		if seen[key] {
			return nil, errors.New("a key is listed twice")
		}

		seen[key] = true
	}

	return keys, nil
}

// EncodeKeys writes a pins file: one 64-hex line per key.
func EncodeKeys(keys []string) []byte {
	return []byte(strings.Join(keys, "\n") + "\n")
}

// ParseKeys reads a pins file: 1 to 4 distinct 64-hex lines, each ended by a line feed.
func ParseKeys(content []byte) ([]ed25519.PublicKey, error) {
	if !bytes.HasSuffix(content, []byte("\n")) {
		return nil, errors.New("the release keys file must end with a line feed")
	}

	keys, err := parseKeyList(strings.Split(strings.TrimSuffix(string(content), "\n"), "\n"))
	if err != nil {
		return nil, fmt.Errorf("the release keys file %w", err)
	}

	out := make([]ed25519.PublicKey, 0, len(keys))

	for _, key := range keys {
		raw, _ := hex.DecodeString(key)
		out = append(out, ed25519.PublicKey(raw))
	}

	return out, nil
}

// ErrNoKeys is a node that pins no release key, so it accepts no upgrade from the panel.
var ErrNoKeys = errors.New("this node pins no release key; run the node installer from a checkout whose .install/pins/release-keys lists one")

// LoadKeys reads the pins at path. The file must be a regular file owned by root that no one else
// may write.
func LoadKeys(path string) ([]ed25519.PublicKey, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if errors.Is(err, os.ErrNotExist) {
		return nil, ErrNoKeys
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

	return ParseKeys(content)
}
