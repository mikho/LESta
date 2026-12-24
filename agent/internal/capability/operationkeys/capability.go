// Package operationkeys implements node.operation-keys.v1: replacing the operation keys the node
// pins (protocol.OperationKeysPath) with a complete new list, which is how the operation signing key
// is rotated. The operation is itself signed, so only a key the node already trusts can change the
// list, and the new list must keep that key. lesta-signer signs it only when every key listed is
// one it holds (signer.CheckHeldKeys), so a rotation cannot pin a key of the panel's own; the node
// cannot check that itself. A key ID keeps its key for good; a list that binds a pinned ID to
// another key is refused.
//
// A node whose signing key was stolen is rekeyed over ssh instead (install.sh
// --rekey-operation-keys), because the thief can sign this operation too. It runs in the
// maintenance applier, as root.
package operationkeys

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/mikho/LESta/agent/internal/atomicfile"
	"github.com/mikho/LESta/agent/internal/idempotency"
	"github.com/mikho/LESta/agent/internal/protocol"
)

// Config is the capability's configuration.
type Config struct {
	// Path is the pinned keys file; empty means protocol.OperationKeysPath.
	Path string
	// Load reads the pinned keys; nil means protocol.LoadOperationKeys (tests, which are not root,
	// use protocol.ParseOperationKeys on the file).
	Load func(path string) (protocol.OperationKeys, error)
}

type keyEntry struct {
	KeyID     int    `json:"key_id"`
	PublicKey string `json:"public_key"`
}

type payload struct {
	Keys []keyEntry `json:"keys"`
}

type result struct {
	KeyIDs []int `json:"key_ids"`
}

// OperationKeysCapability applies node.operation-keys.v1 operations.
type OperationKeysCapability struct {
	cfg      Config
	receipts *idempotency.Store
}

// New returns the capability.
func New(cfg Config) *OperationKeysCapability {
	if cfg.Path == "" {
		cfg.Path = protocol.OperationKeysPath
	}

	if cfg.Load == nil {
		cfg.Load = protocol.LoadOperationKeys
	}

	return &OperationKeysCapability{cfg: cfg, receipts: idempotency.New()}
}

// Apply runs one update operation: {"keys": [{"key_id": N, "public_key": "<64 hex>"}, ...]}.
func (c *OperationKeysCapability) Apply(_ context.Context, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
	if prior, ok := c.receipts.Lookup(op.IdempotencyKey); ok {
		if prior.Status == protocol.StatusApplied {
			prior.Status = protocol.StatusAlreadyApplied
		}

		return prior, nil
	}

	res := c.apply(op)
	c.receipts.Record(op.IdempotencyKey, res)

	return res, nil
}

// ValidationError is a well-formed payload rejection: the code, message and field of the rejected
// result.
type ValidationError struct {
	Code    string
	Message string
	Field   string
}

func (e *ValidationError) Error() string {
	return fmt.Sprintf("%s: %s (field=%s)", e.Code, e.Message, e.Field)
}

// ValidatePayload runs every check this capability makes on an operation's payload before it
// touches the system. The operation signer calls it before signing; Apply makes the same checks.
func ValidatePayload(operation protocol.Operation, _ string, raw json.RawMessage) error {
	if _, _, verr := parsePayload(operation, raw); verr != nil {
		return verr
	}

	return nil
}

var publicKeyPattern = regexp.MustCompile(`^[0-9a-f]{64}$`)

// parsePayload checks the payload and returns the keys file it describes (sorted by ID) and the
// parsed keys.
func parsePayload(operation protocol.Operation, raw json.RawMessage) ([]byte, protocol.OperationKeys, *ValidationError) {
	if operation != protocol.OperationUpdate {
		return nil, nil, &ValidationError{Code: "unsupported_operation", Message: fmt.Sprintf("operation %q is not supported; only update", operation)}
	}

	var p payload

	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()

	if err := dec.Decode(&p); err != nil || dec.More() {
		message := "the payload does not decode"
		if err != nil {
			message = err.Error()
		}

		return nil, nil, &ValidationError{Code: "invalid_payload", Message: message, Field: "keys"}
	}

	if len(p.Keys) == 0 || len(p.Keys) > protocol.MaxPinnedOperationKeys {
		return nil, nil, &ValidationError{Code: "invalid_payload", Message: fmt.Sprintf("keys must list 1 to %d keys", protocol.MaxPinnedOperationKeys), Field: "keys"}
	}

	slices.SortFunc(p.Keys, func(a, b keyEntry) int { return a.KeyID - b.KeyID })

	var lines strings.Builder

	seen := map[string]bool{}

	for _, key := range p.Keys {
		if key.KeyID < 1 || key.KeyID > protocol.MaxOperationKeyID {
			return nil, nil, &ValidationError{Code: "invalid_payload", Message: fmt.Sprintf("key_id must be 1 to %d", protocol.MaxOperationKeyID), Field: "keys"}
		}

		if !publicKeyPattern.MatchString(key.PublicKey) {
			return nil, nil, &ValidationError{Code: "invalid_payload", Message: "public_key must be 64 lower-case hex digits", Field: "keys"}
		}

		if seen[key.PublicKey] {
			return nil, nil, &ValidationError{Code: "invalid_payload", Message: "a public key is listed twice", Field: "keys"}
		}

		seen[key.PublicKey] = true

		lines.WriteString(strconv.Itoa(key.KeyID) + ":" + key.PublicKey + "\n")
	}

	content := []byte(lines.String())

	// The file is checked as the applier will read it, which also refuses an ID listed twice.
	keys, err := protocol.ParseOperationKeys(content)
	if err != nil {
		return nil, nil, &ValidationError{Code: "invalid_payload", Message: err.Error(), Field: "keys"}
	}

	return content, keys, nil
}

func (c *OperationKeysCapability) apply(op protocol.OperationEnvelope) protocol.ResultEnvelope {
	content, next, verr := parsePayload(op.Operation, op.Payload)
	if verr != nil {
		return c.envelope(op, protocol.StatusRejected, nil, verr.Code, verr.Message, verr.Field)
	}

	// An unsigned operation reaches an applier only from root on the node itself, which rekeys
	// with the installer instead.
	if op.KeyID == 0 {
		return c.envelope(op, protocol.StatusRejected, nil, "not_signed", "the operation keys are changed only by a signed operation", "")
	}

	current, err := c.cfg.Load(c.cfg.Path)
	if err != nil {
		return c.envelope(op, protocol.StatusFailed, nil, "keys_unreadable", err.Error(), "")
	}

	signing, ok := current[op.KeyID]
	if !ok || !bytes.Equal(next[op.KeyID], signing) {
		return c.envelope(op, protocol.StatusRejected, nil, "drops_signing_key", fmt.Sprintf("the new list must keep key %d, which signed this operation", op.KeyID), "keys")
	}

	for id, key := range next {
		if pinned, ok := current[id]; ok && !bytes.Equal(pinned, key) {
			return c.envelope(op, protocol.StatusRejected, nil, "key_id_reused", fmt.Sprintf("key %d is pinned with another public key", id), "keys")
		}
	}

	data := &result{KeyIDs: sortedIDs(next)}

	if existing, err := os.ReadFile(c.cfg.Path); err == nil && bytes.Equal(existing, content) {
		return c.envelope(op, protocol.StatusAlreadyApplied, data, "", "", "")
	}

	if err := atomicfile.Write(c.cfg.Path, content, 0o644); err != nil {
		return c.envelope(op, protocol.StatusFailed, nil, "keys_not_saved", err.Error(), "")
	}

	return c.envelope(op, protocol.StatusApplied, data, "", "", "")
}

func sortedIDs(keys protocol.OperationKeys) []int {
	ids := make([]int, 0, len(keys))
	for id := range keys {
		ids = append(ids, id)
	}

	slices.Sort(ids)

	return ids
}

func (c *OperationKeysCapability) envelope(op protocol.OperationEnvelope, status protocol.Status, data *result, code, message, field string) protocol.ResultEnvelope {
	errs := []protocol.ResultError{}

	if code != "" {
		var fieldPtr *string
		if field != "" {
			fieldPtr = &field
		}

		errs = append(errs, protocol.ResultError{Code: code, Message: message, Field: fieldPtr})
	}

	observed := "unchanged"
	res := protocol.ResultEnvelope{
		ProtocolVersion:      op.ProtocolVersion,
		Capability:           op.Capability,
		ResourceID:           op.ResourceID,
		IdempotencyKey:       op.IdempotencyKey,
		CorrelationID:        op.CorrelationID,
		Status:               status,
		ObservedStateVersion: op.DesiredStateVersion,
		GenerationID:         "none",
		Errors:               errs,
		CompletedAt:          time.Now().UTC(),
	}

	if data != nil {
		observed = fmt.Sprintf("key_ids=%v", data.KeyIDs)

		if encoded, err := json.Marshal(data); err == nil {
			res.Data = encoded
		}
	}

	sum := sha256.Sum256([]byte(observed))
	res.ObservedStateDigest = "sha256:" + hex.EncodeToString(sum[:])

	return res
}
