package protocol

import (
	"bytes"
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// resultVector is docs/protocol/result-signature-vector.json: a result signed with a fixed seed.
// The panel verifies the same vector, so both sides agree on the bytes that are signed.
type resultVector struct {
	Seed      string         `json:"seed"`
	PublicKey string         `json:"public_key"`
	Result    ResultEnvelope `json:"result"`
	Signed    string         `json:"signed"`
	Signature string         `json:"signature"`
}

func vectorResult() ResultEnvelope {
	return ResultEnvelope{
		ProtocolVersion:      SignedProtocolVersion,
		Capability:           "node.service-control.v1",
		ResourceID:           "0b1c2d3e-4f50-4a61-8b72-c3d4e5f60718",
		IdempotencyKey:       "1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d",
		CorrelationID:        "2b3c4d5e-6f70-4b8c-9dae-1f2a3b4c5d6e",
		NodeID:               "4f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6",
		OperationID:          "00112233445566778899aabbccddeeff",
		Status:               StatusApplied,
		ObservedStateVersion: 1,
		ObservedStateDigest:  "sha256:" + strings.Repeat("ab", 32),
		GenerationID:         "none",
		Errors:               []ResultError{},
		CompletedAt:          time.Date(2026, 12, 3, 10, 0, 0, 0, time.UTC),
		Data:                 json.RawMessage(`{"unit":"nginx","state":"active","note":"<b>ä/ö</b>","empty":{}}`),
	}
}

func TestTheResultVectorIsWhatSignResultProduces(t *testing.T) {
	seed := bytes.Repeat([]byte{7}, ed25519.SeedSize)
	key := ed25519.NewKeyFromSeed(seed)

	signed, err := SignResult(vectorResult(), key)
	if err != nil {
		t.Fatal(err)
	}

	path := filepath.Join(repoRootFromThisFile(t), "docs", "protocol", "result-signature-vector.json")

	if os.Getenv("LESTA_WRITE_VECTORS") == "1" {
		out, _ := json.MarshalIndent(resultVector{
			Seed:      base64.StdEncoding.EncodeToString(seed),
			PublicKey: base64.StdEncoding.EncodeToString(key.Public().(ed25519.PublicKey)),
			Result:    vectorResult(),
			Signed:    signed.Signed,
			Signature: signed.Signature,
		}, "", "  ")

		if err := os.WriteFile(path, append(out, '\n'), 0o644); err != nil {
			t.Fatal(err)
		}
	}

	raw, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}

	var vector resultVector
	if err := json.Unmarshal(raw, &vector); err != nil {
		t.Fatal(err)
	}

	if vector.Signed != signed.Signed || vector.Signature != signed.Signature {
		t.Fatalf("SignResult no longer produces the vector:\n%s\n%s", signed.Signed, signed.Signature)
	}

	envelope, _ := base64.StdEncoding.DecodeString(vector.Signed)
	signature, _ := base64.StdEncoding.DecodeString(vector.Signature)
	message := append([]byte(ResultSignatureTag+"\x00"), envelope...)

	if !ed25519.Verify(key.Public().(ed25519.PublicKey), message, signature) {
		t.Fatal("the vector's signature does not verify")
	}

	if !bytes.Contains(envelope, []byte("\"note\":\"<b>\\u00e4/\\u00f6</b>\"")) || !bytes.Contains(envelope, []byte(`"empty":{}`)) {
		t.Fatalf("the envelope is not in canonical form: %s", envelope)
	}
}

func TestSignResultCapsErrors(t *testing.T) {
	result := vectorResult()
	result.Errors = nil

	for range 6 {
		result.Errors = append(result.Errors, ResultError{Code: "x", Message: strings.Repeat("é", 300)})
	}

	signed, err := SignResult(result, ed25519.NewKeyFromSeed(make([]byte, ed25519.SeedSize)))
	if err != nil {
		t.Fatal(err)
	}

	envelope, _ := base64.StdEncoding.DecodeString(signed.Signed)

	var got ResultEnvelope
	if err := json.Unmarshal(envelope, &got); err != nil {
		t.Fatal(err)
	}

	if len(got.Errors) != MaxResultErrors {
		t.Fatalf("%d errors, want %d", len(got.Errors), MaxResultErrors)
	}

	for _, e := range got.Errors {
		if len(e.Message) > MaxResultErrorMessageBytes || !strings.HasPrefix(strings.Repeat("é", 300), e.Message) {
			t.Fatalf("message of %d bytes, or cut inside a character", len(e.Message))
		}
	}
}

func TestLoadResultKeyRefusesWhatIsNotRootsOwn(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "applier", "result.key")

	if _, err := LoadResultKey(path); !errors.Is(err, ErrNoResultKey) {
		t.Fatalf("no directory: %v, want ErrNoResultKey", err)
	}

	if err := os.Mkdir(filepath.Dir(path), 0o700); err != nil {
		t.Fatal(err)
	}

	if os.Geteuid() == 0 {
		t.Skip("running as root: ownership is not the refusal here")
	}

	// The test's own user owns the directory, not root.
	if _, err := LoadResultKey(path); err == nil || errors.Is(err, ErrNoResultKey) {
		t.Fatalf("a directory the daemon's user could own was accepted: %v", err)
	}
}

// EnsureResultKey creates a key once and returns the same public key every time after.
func TestEnsureResultKeyCreatesTheKeyOnceAndKeepsIt(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("the result key must be root's own, so this runs as root only")
	}

	path := filepath.Join(t.TempDir(), "applier", "result.key")

	first, err := EnsureResultKey(path)
	if err != nil {
		t.Fatal(err)
	}

	second, err := EnsureResultKey(path)
	if err != nil || !first.Equal(second) {
		t.Fatalf("second call = %x, %v; want the same key %x", second, err, first)
	}

	dir, _ := os.Stat(filepath.Dir(path))
	file, _ := os.Stat(path)

	if dir.Mode().Perm() != 0o700 || file.Mode().Perm() != 0o400 {
		t.Fatalf("modes %v and %v, want 0700 and 0400", dir.Mode().Perm(), file.Mode().Perm())
	}
}
