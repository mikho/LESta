package signer

import (
	"bytes"
	"crypto"
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/rsa"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"math/big"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sync"
	"time"
)

// COSE algorithm identifiers the signer accepts.
const (
	AlgorithmES256 = -7
	AlgorithmEdDSA = -8
	AlgorithmRS256 = -257
)

// MaxPasskeys is how many passkeys the signer's list holds.
const MaxPasskeys = 16

var lowerHex = regexp.MustCompile(`^(?:[0-9a-f]{2})+$`)

// Passkey is one passkey on the signer's list: a WebAuthn credential whose assertion confirms a
// destructive operation. PublicKey is the raw key in hex: for ES256 the uncompressed P-256 point
// (65 bytes, 0x04 first), for EdDSA the 32-byte Ed25519 key, for RS256 the modulus (2048 to 8192
// bits) with Exponent beside it, neither with a leading zero byte.
type Passkey struct {
	CredentialID string    `json:"credential_id"`
	Algorithm    int       `json:"algorithm"`
	PublicKey    string    `json:"public_key"`
	Exponent     string    `json:"exponent,omitempty"`
	SignCount    uint32    `json:"sign_count"`
	AddedAt      time.Time `json:"added_at"`
}

// PasskeyName is how a passkey is named in logs and commands: the first 16 bytes of SHA-256 of its
// credential ID, in hex.
func PasskeyName(credentialID []byte) string {
	sum := sha256.Sum256(credentialID)

	return hex.EncodeToString(sum[:16])
}

// Name is the passkey's PasskeyName.
func (p Passkey) Name() string {
	id, _ := hex.DecodeString(p.CredentialID)

	return PasskeyName(id)
}

// Validate checks the passkey's form: a credential ID of 1 to 1023 bytes and a public key of the
// form its algorithm takes. It parses no CBOR: the panel sends the raw key.
func (p Passkey) Validate() error {
	if !lowerHex.MatchString(p.CredentialID) || len(p.CredentialID)/2 > 1023 {
		return errors.New("credential_id must be 1 to 1023 bytes in lower-case hex")
	}

	_, err := p.verifier()

	return err
}

// verifier returns a function that checks a signature over message with the passkey's key.
func (p Passkey) verifier() (func(message, signature []byte) bool, error) {
	if !lowerHex.MatchString(p.PublicKey) {
		return nil, errors.New("public_key must be lower-case hex")
	}

	raw, _ := hex.DecodeString(p.PublicKey)

	if p.Algorithm != AlgorithmRS256 && p.Exponent != "" {
		return nil, errors.New("only an RS256 key has an exponent")
	}

	switch p.Algorithm {
	case AlgorithmES256:
		if len(raw) != 65 || raw[0] != 0x04 {
			return nil, errors.New("an ES256 key is an uncompressed P-256 point of 65 bytes")
		}

		key, err := ecdsa.ParseUncompressedPublicKey(elliptic.P256(), raw)
		if err != nil {
			return nil, fmt.Errorf("an ES256 key must be a point on P-256: %w", err)
		}

		return func(message, signature []byte) bool {
			digest := sha256.Sum256(message)

			return ecdsa.VerifyASN1(key, digest[:], signature)
		}, nil
	case AlgorithmEdDSA:
		if len(raw) != ed25519.PublicKeySize {
			return nil, errors.New("an EdDSA key is 32 bytes")
		}

		key := ed25519.PublicKey(raw)

		return func(message, signature []byte) bool {
			return ed25519.Verify(key, message, signature)
		}, nil
	case AlgorithmRS256:
		if !lowerHex.MatchString(p.Exponent) {
			return nil, errors.New("an RS256 key needs its exponent in lower-case hex")
		}

		exponent, _ := hex.DecodeString(p.Exponent)

		if raw[0] == 0 || exponent[0] == 0 {
			return nil, errors.New("an RS256 modulus and exponent have no leading zero byte")
		}

		n := new(big.Int).SetBytes(raw)
		e := new(big.Int).SetBytes(exponent)

		if n.BitLen() < 2048 || n.BitLen() > 8192 {
			return nil, errors.New("an RS256 modulus is 2048 to 8192 bits")
		}

		if !e.IsInt64() || e.Int64() < 3 || e.Int64() > 1<<31-1 || e.Bit(0) == 0 {
			return nil, errors.New("an RS256 exponent is odd, at least 3 and fits 31 bits")
		}

		key := &rsa.PublicKey{N: n, E: int(e.Int64())}

		return func(message, signature []byte) bool {
			digest := sha256.Sum256(message)

			return rsa.VerifyPKCS1v15(key, crypto.SHA256, digest[:], signature) == nil
		}, nil
	default:
		return nil, fmt.Errorf("algorithm %d is not ES256 (-7), EdDSA (-8) or RS256 (-257)", p.Algorithm)
	}
}

type passkeyFile struct {
	Passkeys []Passkey `json:"passkeys"`
}

// encodePasskeys is exactly what the signer writes for list.
func encodePasskeys(list []Passkey) ([]byte, error) {
	if list == nil {
		list = []Passkey{}
	}

	raw, err := json.MarshalIndent(passkeyFile{Passkeys: list}, "", "  ")
	if err != nil {
		return nil, err
	}

	return append(raw, '\n'), nil
}

// PasskeyStore is the signer's passkey list, kept in one file in its state directory.
type PasskeyStore struct {
	Path string

	mu   sync.Mutex
	list []Passkey
}

// LoadPasskeys reads the list at path. A missing file is an empty list. A file that is not exactly
// what the signer would write for its content, or that holds a passkey of the wrong form, a
// credential twice or more than MaxPasskeys, is an error, and the signer does not start.
func LoadPasskeys(path string) (*PasskeyStore, error) {
	raw, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		return &PasskeyStore{Path: path}, nil
	}

	if err != nil {
		return nil, err
	}

	var file passkeyFile

	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()

	if err := dec.Decode(&file); err != nil {
		return nil, fmt.Errorf("%s: %w", path, err)
	}

	again, err := encodePasskeys(file.Passkeys)
	if err != nil || !bytes.Equal(again, raw) {
		return nil, fmt.Errorf("%s is not exactly what lesta-signer writes; it was changed by hand", path)
	}

	if err := checkList(file.Passkeys); err != nil {
		return nil, fmt.Errorf("%s: %w", path, err)
	}

	return &PasskeyStore{Path: path, list: file.Passkeys}, nil
}

func checkList(list []Passkey) error {
	if len(list) > MaxPasskeys {
		return fmt.Errorf("more than %d passkeys", MaxPasskeys)
	}

	seen := map[string]bool{}

	for _, p := range list {
		if err := p.Validate(); err != nil {
			return fmt.Errorf("passkey %s: %w", p.Name(), err)
		}

		if seen[p.CredentialID] {
			return fmt.Errorf("passkey %s is listed twice", p.Name())
		}

		seen[p.CredentialID] = true
	}

	return nil
}

// List returns a copy of the list.
func (s *PasskeyStore) List() []Passkey {
	s.mu.Lock()
	defer s.mu.Unlock()

	return slices.Clone(s.list)
}

// Lookup returns the passkey with credentialID (raw bytes).
func (s *PasskeyStore) Lookup(credentialID []byte) (Passkey, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()

	want := hex.EncodeToString(credentialID)

	for _, p := range s.list {
		if p.CredentialID == want {
			return p, true
		}
	}

	return Passkey{}, false
}

// Add puts p on the list and saves it.
func (s *PasskeyStore) Add(p Passkey) error {
	s.mu.Lock()
	defer s.mu.Unlock()

	if err := p.Validate(); err != nil {
		return err
	}

	for _, existing := range s.list {
		if existing.CredentialID == p.CredentialID {
			return errors.New("the passkey is already on the list")
		}
	}

	if len(s.list) >= MaxPasskeys {
		return fmt.Errorf("the list already holds %d passkeys", MaxPasskeys)
	}

	return s.save(append(slices.Clone(s.list), p))
}

// Remove takes the passkey named name off the list and saves it.
func (s *PasskeyStore) Remove(name string) (Passkey, error) {
	s.mu.Lock()
	defer s.mu.Unlock()

	for i, p := range s.list {
		if p.Name() == name {
			return p, s.save(slices.Delete(slices.Clone(s.list), i, i+1))
		}
	}

	return Passkey{}, errors.New("no passkey on the list has that name")
}

// SetSignCount stores the passkey's new sign count before an assertion with it is accepted.
func (s *PasskeyStore) SetSignCount(credentialID string, count uint32) error {
	s.mu.Lock()
	defer s.mu.Unlock()

	list := slices.Clone(s.list)

	for i := range list {
		if list[i].CredentialID == credentialID {
			list[i].SignCount = count

			return s.save(list)
		}
	}

	return errors.New("the passkey is no longer on the list")
}

// save writes list to a temporary file, syncs it and renames it into place; the list in memory
// changes only when that worked.
func (s *PasskeyStore) save(list []Passkey) error {
	raw, err := encodePasskeys(list)
	if err != nil {
		return err
	}

	tmp, err := os.CreateTemp(filepath.Dir(s.Path), ".passkeys-*")
	if err != nil {
		return err
	}

	defer func() { _ = os.Remove(tmp.Name()) }()

	if _, err := tmp.Write(raw); err != nil {
		_ = tmp.Close()

		return err
	}

	if err := tmp.Sync(); err != nil {
		_ = tmp.Close()

		return err
	}

	if err := tmp.Close(); err != nil {
		return err
	}

	if err := os.Rename(tmp.Name(), s.Path); err != nil {
		return err
	}

	if dir, err := os.Open(filepath.Dir(s.Path)); err == nil {
		_ = dir.Sync()
		_ = dir.Close()
	}

	s.list = list

	return nil
}
