package protocol

import (
	"bytes"
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"regexp"
	"time"
)

const (
	// SignedProtocolVersion is the protocol_version of an envelope the operation signer signed.
	SignedProtocolVersion = "2"
	// OperationSignatureTag is signed before the envelope bytes, with one zero byte between them,
	// so an operation signature can never be taken for a signature over anything else.
	OperationSignatureTag = "lesta/operation/v1"
	// MaxSignedOperationBytes bounds a signed envelope.
	MaxSignedOperationBytes = 64 << 10
	// MaxSignedFileOperationBytes bounds a signed files.manager.v1 envelope, which carries the
	// content of an uploaded file (4 MB, base64 encoded).
	MaxSignedFileOperationBytes = 8 << 20
	// DefaultOperationLifetime and MaxOperationLifetime bound expires_at - issued_at.
	DefaultOperationLifetime = 5 * time.Minute
	MaxOperationLifetime     = 15 * time.Minute
	// OperationClockSkew is how far the node's clock may differ from the signer's.
	OperationClockSkew = 2 * time.Minute
	// MaxOperationKeyID is the highest key ID.
	MaxOperationKeyID = 65535

	filesManagerCapability = "files.manager.v1"
)

var (
	nodeIDPattern      = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)
	operationIDPattern = regexp.MustCompile(`^[0-9a-f]{32}$`)
	zeroOperationID    = "00000000000000000000000000000000"
)

// SignedOperation is how a signed envelope travels: the exact envelope bytes that were signed,
// the key that signed them and the signature, both byte fields base64 encoded.
type SignedOperation struct {
	Signed    string `json:"signed"`
	KeyID     int    `json:"key_id"`
	Signature string `json:"signature"`
}

// OperationKeys are the operation signing public keys a node trusts, by key ID.
type OperationKeys map[int]ed25519.PublicKey

// VerifyError is a refused signed operation. Reason is one of malformed, unknown_key,
// bad_signature, unsupported_version, wrong_node, not_yet_valid, expired and lifetime_too_long.
type VerifyError struct {
	Reason  string
	Message string
}

func (e *VerifyError) Error() string {
	return e.Reason + ": " + e.Message
}

func refuse(reason, format string, args ...any) *VerifyError {
	return &VerifyError{Reason: reason, Message: fmt.Sprintf(format, args...)}
}

// IsNodeID reports whether s is a node ID: a UUID in lower case.
func IsNodeID(s string) bool {
	return nodeIDPattern.MatchString(s)
}

// IsOperationID reports whether s is an operation ID: 32 lower-case hex digits, not all zero.
func IsOperationID(s string) bool {
	return operationIDPattern.MatchString(s) && s != zeroOperationID
}

// CanonicalOperation is the byte form an envelope is signed in: its JSON with every object's keys
// in byte order and no whitespace, strings written the way RequestDigest writes them.
func CanonicalOperation(op OperationEnvelope) ([]byte, error) {
	return canonical(op)
}

// canonical encodes v as JSON, then canonically.
// Canonical encodes v with the canonical JSON encoding request_digest uses: object keys sorted,
// no insignificant whitespace.
func Canonical(v any) ([]byte, error) {
	return canonical(v)
}

func canonical(v any) ([]byte, error) {
	raw, err := json.Marshal(v)
	if err != nil {
		return nil, err
	}

	var canonical bytes.Buffer
	if err := writeCanonicalJSON(&canonical, raw); err != nil {
		return nil, err
	}

	return canonical.Bytes(), nil
}

func signedMessage(envelope []byte) []byte {
	message := make([]byte, 0, len(OperationSignatureTag)+1+len(envelope))
	message = append(message, OperationSignatureTag...)
	message = append(message, 0)

	return append(message, envelope...)
}

func maxEnvelopeBytes(capability string) int {
	if capability == filesManagerCapability {
		return MaxSignedFileOperationBytes
	}

	return MaxSignedOperationBytes
}

// SignOperation signs op, which must already carry every signed field, with key keyID.
func SignOperation(op OperationEnvelope, keyID int, key ed25519.PrivateKey) (SignedOperation, error) {
	if op.KeyID != keyID {
		return SignedOperation{}, fmt.Errorf("the envelope names key %d, not %d", op.KeyID, keyID)
	}

	envelope, err := CanonicalOperation(op)
	if err != nil {
		return SignedOperation{}, err
	}

	if len(envelope) > maxEnvelopeBytes(op.Capability) {
		return SignedOperation{}, fmt.Errorf("the envelope is %d bytes, more than %d", len(envelope), maxEnvelopeBytes(op.Capability))
	}

	return SignedOperation{
		Signed:    base64.StdEncoding.EncodeToString(envelope),
		KeyID:     keyID,
		Signature: base64.StdEncoding.EncodeToString(ed25519.Sign(key, signedMessage(envelope))),
	}, nil
}

// VerifyOperation checks a signed operation for node nodeID at time now and returns its envelope.
// The signature is checked over the exact bytes received, before they are decoded; the decoded
// envelope must encode back to those same bytes. Whether the operation was seen before is left to
// the caller, which keeps the record of operation IDs. A refusal made after the signature verified
// and the envelope decoded in canonical form also returns the envelope, so the applier can address
// a signed rejection to it; before that point the envelope is empty.
func VerifyOperation(signed SignedOperation, keys OperationKeys, nodeID string, now time.Time) (OperationEnvelope, error) {
	if base64.StdEncoding.DecodedLen(len(signed.Signed)) > MaxSignedFileOperationBytes+3 {
		return OperationEnvelope{}, refuse("malformed", "the signed envelope is larger than %d bytes", MaxSignedFileOperationBytes)
	}

	envelope, err := base64.StdEncoding.Strict().DecodeString(signed.Signed)
	if err != nil || len(envelope) == 0 || len(envelope) > MaxSignedFileOperationBytes {
		return OperationEnvelope{}, refuse("malformed", "the signed envelope is not base64 of 1 to %d bytes", MaxSignedFileOperationBytes)
	}

	signature, err := base64.StdEncoding.Strict().DecodeString(signed.Signature)
	if err != nil || len(signature) != ed25519.SignatureSize {
		return OperationEnvelope{}, refuse("malformed", "the signature is not base64 of %d bytes", ed25519.SignatureSize)
	}

	key, ok := keys[signed.KeyID]
	if !ok || len(key) != ed25519.PublicKeySize {
		return OperationEnvelope{}, refuse("unknown_key", "key %d is not an operation key this node trusts", signed.KeyID)
	}

	if !ed25519.Verify(key, signedMessage(envelope), signature) {
		return OperationEnvelope{}, refuse("bad_signature", "the signature does not verify with key %d", signed.KeyID)
	}

	var op OperationEnvelope

	dec := json.NewDecoder(bytes.NewReader(envelope))
	dec.DisallowUnknownFields()

	if err := dec.Decode(&op); err != nil {
		return OperationEnvelope{}, refuse("malformed", "the envelope does not decode: %v", err)
	}

	if dec.More() {
		return OperationEnvelope{}, refuse("malformed", "the envelope has data after it")
	}

	canonical, err := CanonicalOperation(op)
	if err != nil || !bytes.Equal(canonical, envelope) {
		return OperationEnvelope{}, refuse("malformed", "the envelope is not in canonical form")
	}

	if len(envelope) > maxEnvelopeBytes(op.Capability) {
		return OperationEnvelope{}, refuse("malformed", "the envelope is %d bytes, more than %d", len(envelope), maxEnvelopeBytes(op.Capability))
	}

	if op.KeyID != signed.KeyID {
		return op, refuse("malformed", "the envelope names key %d but key %d signed it", op.KeyID, signed.KeyID)
	}

	if op.ProtocolVersion != SignedProtocolVersion {
		return op, refuse("unsupported_version", "protocol_version %q is not %q", op.ProtocolVersion, SignedProtocolVersion)
	}

	if !IsOperationID(op.OperationID) || op.ExpiresAt == nil || op.IssuedAt.IsZero() {
		return op, refuse("malformed", "operation_id, issued_at or expires_at is missing or malformed")
	}

	if op.NodeID != nodeID {
		return op, refuse("wrong_node", "the operation is for node %q", op.NodeID)
	}

	if op.IssuedAt.After(now.Add(OperationClockSkew)) {
		return op, refuse("not_yet_valid", "the operation was issued at %s, in the future", op.IssuedAt.UTC().Format(time.RFC3339Nano))
	}

	if now.After(op.ExpiresAt.Add(OperationClockSkew)) {
		return op, refuse("expired", "the operation expired at %s", op.ExpiresAt.UTC().Format(time.RFC3339Nano))
	}

	if lifetime := op.ExpiresAt.Sub(op.IssuedAt); lifetime <= 0 || lifetime > MaxOperationLifetime {
		return op, refuse("lifetime_too_long", "the operation is valid for %s, more than %s or not at all", lifetime, MaxOperationLifetime)
	}

	return op, nil
}
