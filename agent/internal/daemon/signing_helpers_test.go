package daemon

import (
	"bytes"
	"crypto/ed25519"
	"encoding/json"
	"fmt"
	"sync/atomic"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

const testNodeID = "4f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6"

var (
	testOperationKey  = ed25519.NewKeyFromSeed(bytes.Repeat([]byte{9}, ed25519.SeedSize))
	testOperationSeen atomic.Int64
)

// withSigning makes cfg this test node with the test key pinned.
func withSigning(cfg *Config) *Config {
	cfg.NodeUUID = testNodeID
	cfg.OperationKeys = func() (protocol.OperationKeys, error) {
		return protocol.OperationKeys{1: testOperationKey.Public().(ed25519.PublicKey)}, nil
	}

	return cfg
}

// signTestOperation fills in what the signer sets and signs op for the test node, issued now.
func signTestOperation(t *testing.T, op protocol.OperationEnvelope) protocol.SignedOperation {
	t.Helper()

	return signTestOperationAt(t, op, time.Now())
}

func signTestOperationAt(t *testing.T, op protocol.OperationEnvelope, issued time.Time) protocol.SignedOperation {
	t.Helper()

	issued = issued.UTC().Truncate(time.Millisecond)
	expires := issued.Add(protocol.DefaultOperationLifetime)

	op.ProtocolVersion = protocol.SignedProtocolVersion
	op.NodeID = testNodeID
	op.OperationID = fmt.Sprintf("%032x", testOperationSeen.Add(1))
	op.IssuedAt = issued
	op.ExpiresAt = &expires
	op.KeyID = 1

	if len(op.Payload) == 0 {
		op.Payload = json.RawMessage(`{}`)
	}

	digest, err := protocol.RequestDigest(op)
	if err != nil {
		t.Fatal(err)
	}

	op.RequestDigest = digest

	signed, err := protocol.SignOperation(op, 1, testOperationKey)
	if err != nil {
		t.Fatal(err)
	}

	return signed
}

// pendingJSON is a heartbeat or poll body handing out ops, signed.
func pendingJSON(t *testing.T, ops ...protocol.SignedOperation) string {
	t.Helper()

	raw, err := json.Marshal(map[string]any{"ack": true, "next_heartbeat_seconds": 60, "pending_operations": ops})
	if err != nil {
		t.Fatal(err)
	}

	return string(raw)
}

// nginxCreate is the operation the cycle tests hand out.
func nginxCreate() protocol.OperationEnvelope {
	return protocol.OperationEnvelope{
		Capability:          "web.nginx.v1",
		Operation:           protocol.OperationCreate,
		ResourceID:          "11111111-1111-1111-1111-111111111111",
		DesiredStateVersion: 1,
		IdempotencyKey:      "22222222-2222-2222-2222-222222222222",
		CorrelationID:       "33333333-3333-3333-3333-333333333333",
		Deadline:            time.Now().Add(5 * time.Minute).UTC().Truncate(time.Second),
		Payload:             json.RawMessage(`{}`),
	}
}
