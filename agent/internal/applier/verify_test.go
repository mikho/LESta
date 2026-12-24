package applier_test

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"encoding/base64"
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

var (
	signingKey = ed25519.NewKeyFromSeed(bytes.Repeat([]byte{7}, ed25519.SeedSize))
	resultKey  = ed25519.NewKeyFromSeed(bytes.Repeat([]byte{9}, ed25519.SeedSize))
)

func withResultKey() (ed25519.PrivateKey, error) { return resultKey, nil }

// openResult checks a signed result's signature with the node's result key and decodes it.
func openResult(t *testing.T, signed protocol.SignedResult) protocol.ResultEnvelope {
	t.Helper()

	envelope, err := base64.StdEncoding.DecodeString(signed.Signed)
	if err != nil {
		t.Fatal(err)
	}

	signature, _ := base64.StdEncoding.DecodeString(signed.Signature)
	if !ed25519.Verify(resultKey.Public().(ed25519.PublicKey), append([]byte(protocol.ResultSignatureTag+"\x00"), envelope...), signature) {
		t.Fatal("the result's signature does not verify")
	}

	var result protocol.ResultEnvelope
	if err := json.Unmarshal(envelope, &result); err != nil {
		t.Fatal(err)
	}

	return result
}

func operationIDOf(t *testing.T, signed protocol.SignedOperation) string {
	t.Helper()

	raw, _ := base64.StdEncoding.DecodeString(signed.Signed)

	var op protocol.OperationEnvelope
	if err := json.Unmarshal(raw, &op); err != nil {
		t.Fatal(err)
	}

	return op.OperationID
}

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

	return serveVerifying(t, keys, echoHandler, withResultKey)
}

func serveVerifying(t *testing.T, keys func() (protocol.OperationKeys, error), handler applier.Handler, resultKeyOf func() (ed25519.PrivateKey, error)) applier.Remote {
	t.Helper()

	_, remote := serve(t, &applier.Server{
		Handler:     handler,
		ResultKey:   resultKeyOf,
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

	signedResult, err := remote.ApplySigned(context.Background(), signed)
	if err != nil {
		t.Fatal(err)
	}

	result := openResult(t, signedResult)
	if result.Status != protocol.StatusApplied || result.NodeID != thisNode || result.OperationID != operationIDOf(t, signed) || result.ProtocolVersion != protocol.SignedProtocolVersion {
		t.Fatalf("got %+v", result)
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

// A refusal of an operation whose signature verified is a signed rejection naming the reason,
// addressed to that operation and sent as this node.
func TestTheApplierSignsItsRefusalOfAnAuthenticOperation(t *testing.T) {
	for name, tc := range map[string]struct {
		signed protocol.SignedOperation
		reason string
	}{
		"another node":    {signedFor(t, "5f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6", "web.nginx.v1", `{"ok":true}`), "wrong_node"},
		"invalid payload": {signedFor(t, thisNode, "web.nginx.v1", `{"bad":true}`), "invalid_payload"},
	} {
		t.Run(name, func(t *testing.T) {
			signedResult, err := verifyingServer(t, pinned).ApplySigned(context.Background(), tc.signed)
			if err != nil {
				t.Fatal(err)
			}

			result := openResult(t, signedResult)
			if result.Status != protocol.StatusRejected || len(result.Errors) != 1 || result.Errors[0].Code != tc.reason {
				t.Fatalf("got %+v, want rejected %s", result, tc.reason)
			}

			if result.NodeID != thisNode || result.OperationID != operationIDOf(t, tc.signed) {
				t.Fatalf("addressed to node %s operation %s", result.NodeID, result.OperationID)
			}
		})
	}
}

// Scan F63: each instance keeps its own replay record, so a signed rejection from an instance that
// does not host the capability could stand for an operation the hosting instance then ran.
func TestAnOperationThisInstanceDoesNotHostGetsNoSignedRejection(t *testing.T) {
	remote := verifyingServer(t, pinned)

	if _, err := remote.ApplySigned(context.Background(), signedFor(t, thisNode, "dns.bind9.v1", `{"ok":true}`)); err == nil || !strings.Contains(err.Error(), applier.ReasonNotHosted) {
		t.Fatalf("got %v, want an unsigned not_hosted refusal", err)
	}
}

func TestAFailingCapabilityIsASignedFailure(t *testing.T) {
	remote := serveVerifying(t, pinned, func(context.Context, protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
		return protocol.ResultEnvelope{}, errors.New("nginx -t failed")
	}, withResultKey)

	signedResult, err := remote.ApplySigned(context.Background(), signedFor(t, thisNode, "web.nginx.v1", `{"ok":true}`))
	if err != nil {
		t.Fatal(err)
	}

	if result := openResult(t, signedResult); result.Status != protocol.StatusFailed || result.Errors[0].Code != "apply_failed" {
		t.Fatalf("got %+v", result)
	}
}

// Without a result key nothing runs: a result that cannot be reported would make the panel send
// the operation again.
func TestWithoutAResultKeyNothingRuns(t *testing.T) {
	ran := false

	remote := serveVerifying(t, pinned, func(ctx context.Context, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
		ran = true

		return echoHandler(ctx, op)
	}, func() (ed25519.PrivateKey, error) { return nil, protocol.ErrNoResultKey })

	if _, err := remote.ApplySigned(context.Background(), signedFor(t, thisNode, "web.nginx.v1", `{"ok":true}`)); err == nil || ran {
		t.Fatalf("ran=%v, err=%v", ran, err)
	}
}

// Nothing is signed for an operation whose own signature did not verify, or for a replay.
func TestTheApplierRefusesBadSignedOperations(t *testing.T) {
	tampered := signedFor(t, thisNode, "web.nginx.v1", `{"ok":true}`)
	tampered.Signature = strings.Repeat("A", 86) + "=="

	cases := map[string]struct {
		signed protocol.SignedOperation
		keys   func() (protocol.OperationKeys, error)
		reason string
	}{
		"bad signature": {tampered, pinned, "bad_signature"},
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
