package applier_test

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/applier"
	"github.com/mikho/LESta/agent/internal/protocol"
	"github.com/mikho/LESta/agent/internal/replay"
)

const (
	thisNode  = "4f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6"
	daemonUID = 990
)

var signingKey = ed25519.NewKeyFromSeed(bytes.Repeat([]byte{7}, ed25519.SeedSize))

func signedFor(t *testing.T, node, capability, payload string) protocol.SignedOperation {
	t.Helper()

	issued := time.Now().UTC().Truncate(time.Millisecond)
	expires := issued.Add(protocol.DefaultOperationLifetime)

	op := protocol.OperationEnvelope{
		ProtocolVersion:     protocol.SignedProtocolVersion,
		Capability:          capability,
		Operation:           protocol.OperationUpdate,
		ResourceID:          "0b1c2d3e-4f50-4a61-8b72-c3d4e5f60718",
		DesiredStateVersion: 1,
		IdempotencyKey:      "1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d",
		CorrelationID:       "2b3c4d5e-6f70-4b8c-9dae-1f2a3b4c5d6e",
		Deadline:            issued.Add(time.Minute),
		IssuedAt:            issued,
		Payload:             json.RawMessage(payload),
		NodeID:              node,
		OperationID:         nextOperationID(),
		ExpiresAt:           &expires,
		KeyID:               1,
	}

	digest, err := protocol.RequestDigest(op)
	if err != nil {
		t.Fatal(err)
	}

	op.RequestDigest = digest

	signed, err := protocol.SignOperation(op, 1, signingKey)
	if err != nil {
		t.Fatal(err)
	}

	return signed
}

var operationCounter int

// nextOperationID gives each signed operation its own ID.
func nextOperationID() string {
	operationCounter++

	return fmt.Sprintf("%032x", operationCounter)
}

func verifyingServer(t *testing.T, keys func() (protocol.OperationKeys, error)) applier.Remote {
	t.Helper()

	_, remote := serve(t, &applier.Server{
		Handler:     echoHandler,
		Hosted:      map[string]bool{"web.nginx.v1": true},
		AllowedUIDs: []uint32{daemonUID},
		PeerUID:     func(net.Conn) (uint32, error) { return daemonUID, nil },
		Verifier: &applier.Verifier{
			Keys:   keys,
			NodeID: func() (string, error) { return thisNode, nil },
			Replay: &replay.Store{Path: filepath.Join(t.TempDir(), "operation-ids")},
			Validate: func(_ string, _ protocol.Operation, _ string, payload json.RawMessage) error {
				if strings.Contains(string(payload), "bad") {
					return errors.New("invalid_value: bad")
				}

				return nil
			},
		},
	})

	return remote
}

func pinned() (protocol.OperationKeys, error) {
	return protocol.OperationKeys{1: signingKey.Public().(ed25519.PublicKey)}, nil
}

func TestTheApplierRunsASignedOperationOnce(t *testing.T) {
	remote := verifyingServer(t, pinned)
	signed := signedFor(t, thisNode, "web.nginx.v1", `{"ok":true}`)

	result, err := remote.ApplySigned(context.Background(), signed)
	if err != nil || result.Status != protocol.StatusApplied {
		t.Fatalf("got %+v, %v", result, err)
	}

	if _, err := remote.ApplySigned(context.Background(), signed); err == nil || !strings.Contains(err.Error(), "replayed") {
		t.Fatalf("a replay ran: %v", err)
	}
}

func TestTheApplierRefusesUnsignedOperationsFromTheDaemon(t *testing.T) {
	remote := verifyingServer(t, pinned)

	if _, err := remote.Apply(context.Background(), operation("web.nginx.v1")); err == nil || !strings.Contains(err.Error(), "root only") {
		t.Fatalf("an unsigned operation from the daemon ran: %v", err)
	}
}

func TestTheApplierRefusesBadSignedOperations(t *testing.T) {
	tampered := signedFor(t, thisNode, "web.nginx.v1", `{"ok":true}`)
	tampered.Signature = strings.Repeat("A", 86) + "=="

	cases := map[string]struct {
		signed protocol.SignedOperation
		keys   func() (protocol.OperationKeys, error)
		reason string
	}{
		"another node":    {signedFor(t, "5f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6", "web.nginx.v1", `{"ok":true}`), pinned, "wrong_node"},
		"bad signature":   {tampered, pinned, "bad_signature"},
		"not hosted":      {signedFor(t, thisNode, "dns.bind9.v1", `{"ok":true}`), pinned, "invalid_payload"},
		"invalid payload": {signedFor(t, thisNode, "web.nginx.v1", `{"bad":true}`), pinned, "invalid_payload"},
		"no pinned keys": {signedFor(t, thisNode, "web.nginx.v1", `{"ok":true}`), func() (protocol.OperationKeys, error) {
			return nil, protocol.ErrNoOperationKeys
		}, "unknown_key"},
	}

	for name, tc := range cases {
		t.Run(name, func(t *testing.T) {
			_, err := verifyingServer(t, tc.keys).ApplySigned(context.Background(), tc.signed)
			if err == nil || !strings.Contains(err.Error(), tc.reason) {
				t.Fatalf("got %v, want %s", err, tc.reason)
			}
		})
	}
}
