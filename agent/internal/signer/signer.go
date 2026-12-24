// Package signer is the operation signer: the only holder of the key that signs operations for
// nodes. The panel asks it to sign; it checks what it is asked to sign the way a node will, fills
// in the fields only it may set (when, until when, for which node, with which key, under which
// operation ID) and signs the result. See agent/cmd/lesta-signer.
package signer

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/mikho/LESta/agent/internal/catalog"
	"github.com/mikho/LESta/agent/internal/protocol"
)

// Request types.
const (
	RequestSignOperation = "sign_operation"
	RequestPublicKeys    = "public_keys"
	// RequestChallenge asks for a challenge a passkey answers to confirm Action.
	RequestChallenge = "challenge"
	// RequestPasskeys lists the passkeys that may confirm.
	RequestPasskeys = "passkeys"
	// RequestPasskeyAdd and RequestPasskeyRemove change that list: from root without an
	// assertion, from the panel with the assertion of a passkey already on it.
	RequestPasskeyAdd    = "passkey_add"
	RequestPasskeyRemove = "passkey_remove"
)

var uuidPattern = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)

// Request is one request to the signer. Only the panel's fields exist: issued_at, expires_at,
// operation_id, key_id and protocol_version are the signer's own, so a request naming any of
// them is refused as an unknown field.
type Request struct {
	Request             string             `json:"request"`
	NodeID              string             `json:"node_id,omitempty"`
	Capability          string             `json:"capability,omitempty"`
	Operation           protocol.Operation `json:"operation,omitempty"`
	ResourceID          string             `json:"resource_id,omitempty"`
	DesiredStateVersion int                `json:"desired_state_version,omitempty"`
	IdempotencyKey      string             `json:"idempotency_key,omitempty"`
	CorrelationID       string             `json:"correlation_id,omitempty"`
	Deadline            *time.Time         `json:"deadline,omitempty"`
	Payload             json.RawMessage    `json:"payload,omitempty"`
	// Passkey is the passkey a passkey_add puts on the list; CredentialName names the one a
	// passkey_remove takes off.
	Passkey        *Passkey `json:"passkey,omitempty"`
	CredentialName string   `json:"credential_name,omitempty"`
	// Action is what a challenge request asks a confirmation for: a sign_operation, passkey_add
	// or passkey_remove request without its assertion.
	Action *Request `json:"action,omitempty"`
	// Assertion is the passkey's answer to the challenge issued for this request.
	Assertion *Assertion `json:"assertion,omitempty"`
}

// PublicKey is one operation key's public half.
type PublicKey struct {
	KeyID     int    `json:"key_id"`
	PublicKey string `json:"public_key"`
}

// Response is the signer's answer. Error is empty on success.
type Response struct {
	Error           string                    `json:"error,omitempty"`
	Message         string                    `json:"message,omitempty"`
	SignedOperation *protocol.SignedOperation `json:"signed_operation,omitempty"`
	ExpiresAt       *time.Time                `json:"expires_at,omitempty"`
	OperationID     string                    `json:"operation_id,omitempty"`
	Keys            []PublicKey               `json:"keys,omitempty"`
	Challenge       string                    `json:"challenge,omitempty"`
	RelyingPartyID  string                    `json:"relying_party_id,omitempty"`
	Passkeys        []PasskeyInfo             `json:"passkeys,omitempty"`
	// ConfirmedBy names the passkey that confirmed the request.
	ConfirmedBy string `json:"confirmed_by,omitempty"`
}

// Refusal is a request the signer will not answer with a signature.
type Refusal struct {
	Code   string
	Reason string
}

func (r *Refusal) Error() string {
	return r.Code + ": " + r.Reason
}

func refuse(code, format string, args ...any) *Refusal {
	return &Refusal{Code: code, Reason: fmt.Sprintf(format, args...)}
}

// Key is one operation signing key.
type Key struct {
	ID      int
	Private ed25519.PrivateKey
	// Staged is a key that is published but does not sign yet (see GenerateKey).
	Staged bool
}

// Signer signs with the newest of its active keys and publishes the public half of all of them,
// staged ones too, so a node that enrolls during a rotation pins the next key as well.
type Signer struct {
	Keys []Key
	// Now and Random default to the clock and crypto/rand; tests replace them.
	Now    func() time.Time
	Random io.Reader
}

func (s *Signer) now() time.Time {
	if s.Now != nil {
		return s.Now()
	}

	return time.Now()
}

func (s *Signer) random() io.Reader {
	if s.Random != nil {
		return s.Random
	}

	return rand.Reader
}

func (s *Signer) current() (Key, error) {
	var current Key

	for _, key := range s.Keys {
		if !key.Staged && key.ID > current.ID {
			current = key
		}
	}

	if current.ID == 0 {
		return Key{}, errors.New("the signer has no active key")
	}

	return current, nil
}

// PublicKeys returns the public half of every key, by ascending ID.
func (s *Signer) PublicKeys() []PublicKey {
	keys := make([]PublicKey, 0, len(s.Keys))
	for _, key := range s.Keys {
		keys = append(keys, PublicKey{KeyID: key.ID, PublicKey: hex.EncodeToString(key.Private.Public().(ed25519.PublicKey))})
	}

	slices.SortFunc(keys, func(a, b PublicKey) int { return a.KeyID - b.KeyID })

	return keys
}

// Check runs the checks Sign runs before it signs, in a fixed order; the first one that fails is
// the refusal. A request for a confirmation is checked the same way first, so nobody confirms
// something that would be refused.
func Check(req Request) *Refusal {
	if req.Request != RequestSignOperation {
		return refuse("malformed", "the request is not %s", RequestSignOperation)
	}

	if !protocol.IsNodeID(req.NodeID) {
		return refuse("invalid_node", "node_id is not a lower-case UUID")
	}

	if !uuidPattern.MatchString(req.ResourceID) || !uuidPattern.MatchString(req.IdempotencyKey) || !uuidPattern.MatchString(req.CorrelationID) {
		return refuse("malformed", "resource_id, idempotency_key and correlation_id must be lower-case UUIDs")
	}

	if req.DesiredStateVersion < 1 || req.Deadline == nil || len(req.Payload) == 0 {
		return refuse("malformed", "desired_state_version, deadline and payload are required")
	}

	if !catalog.Known(req.Capability) {
		return refuse("unknown_operation", "capability %q is not one a node applies", req.Capability)
	}

	if err := catalog.ValidatePayload(req.Capability, req.Operation, req.ResourceID, req.Payload); err != nil {
		if strings.HasPrefix(err.Error(), "unsupported_operation:") {
			return refuse("unknown_operation", "%s does not implement %q", req.Capability, req.Operation)
		}

		return refuse("invalid_payload", "%v", err)
	}

	if req.Passkey != nil || req.CredentialName != "" || req.Action != nil {
		return refuse("malformed", "a sign_operation request names no passkey and no action")
	}

	return nil
}

// operationKeysCapability is the capability that replaces the operation keys a node pins.
const operationKeysCapability = "node.operation-keys.v1"

// CheckHeldKeys refuses a node.operation-keys.v1 request that lists a key this signer does not hold
// (staged ones count). A node pins every key such an operation lists, so a list with a key of the
// panel's own would let a compromised panel sign for nodes without the signer after one passkey
// confirmation (scan F28). Other requests pass.
func (s *Signer) CheckHeldKeys(req Request) *Refusal {
	if req.Capability != operationKeysCapability {
		return nil
	}

	var listed struct {
		Keys []PublicKey `json:"keys"`
	}

	if err := json.Unmarshal(req.Payload, &listed); err != nil {
		return refuse("invalid_payload", "the keys do not decode: %v", err)
	}

	held := map[int]string{}
	for _, key := range s.PublicKeys() {
		held[key.KeyID] = key.PublicKey
	}

	for _, key := range listed.Keys {
		if public, ok := held[key.KeyID]; !ok || public != key.PublicKey {
			return refuse("invalid_payload", "key %d is not one this signer holds", key.KeyID)
		}
	}

	return nil
}

// Sign checks req and signs the envelope it describes. Whether it needs a passkey's confirmation
// is decided by the caller (Server).
func (s *Signer) Sign(req Request) (protocol.SignedOperation, protocol.OperationEnvelope, *Refusal) {
	var none protocol.OperationEnvelope

	if refusal := Check(req); refusal != nil {
		return protocol.SignedOperation{}, none, refusal
	}

	if refusal := s.CheckHeldKeys(req); refusal != nil {
		return protocol.SignedOperation{}, none, refusal
	}

	key, err := s.current()
	if err != nil {
		return protocol.SignedOperation{}, none, refuse("internal", "%v", err)
	}

	operationID, err := s.operationID()
	if err != nil {
		return protocol.SignedOperation{}, none, refuse("internal", "%v", err)
	}

	issuedAt := s.now().UTC().Truncate(time.Millisecond)
	expiresAt := issuedAt.Add(protocol.DefaultOperationLifetime)

	// The panel fails an operation at its deadline; a node must not start it after that.
	if deadline := req.Deadline.UTC().Truncate(time.Millisecond); deadline.Before(expiresAt) {
		if !deadline.After(issuedAt) {
			return protocol.SignedOperation{}, none, refuse("deadline_passed", "the operation's deadline %s has passed", deadline.Format(time.RFC3339))
		}

		expiresAt = deadline
	}

	op := protocol.OperationEnvelope{
		ProtocolVersion:     protocol.SignedProtocolVersion,
		Capability:          req.Capability,
		Operation:           req.Operation,
		ResourceID:          req.ResourceID,
		DesiredStateVersion: req.DesiredStateVersion,
		IdempotencyKey:      req.IdempotencyKey,
		CorrelationID:       req.CorrelationID,
		Deadline:            req.Deadline.UTC(),
		IssuedAt:            issuedAt,
		Payload:             req.Payload,
		NodeID:              req.NodeID,
		OperationID:         operationID,
		ExpiresAt:           &expiresAt,
		KeyID:               key.ID,
	}

	digest, err := protocol.RequestDigest(op)
	if err != nil {
		return protocol.SignedOperation{}, none, refuse("invalid_payload", "%v", err)
	}

	op.RequestDigest = digest

	signed, err := protocol.SignOperation(op, key.ID, key.Private)
	if err != nil {
		return protocol.SignedOperation{}, none, refuse("too_large", "%v", err)
	}

	return signed, op, nil
}

// operationID is 16 random bytes in hex, never all zero.
func (s *Signer) operationID() (string, error) {
	for range 4 {
		var raw [16]byte
		if _, err := io.ReadFull(s.random(), raw[:]); err != nil {
			return "", fmt.Errorf("reading random bytes: %w", err)
		}

		if id := hex.EncodeToString(raw[:]); protocol.IsOperationID(id) {
			return id, nil
		}
	}

	return "", errors.New("the random source returned zeros")
}
