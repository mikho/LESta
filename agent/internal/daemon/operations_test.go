package daemon

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

func testEnvelope(idempotencyKey string) protocol.OperationEnvelope {
	return protocol.OperationEnvelope{
		ProtocolVersion:     "1",
		Capability:          "web.nginx.v1",
		Operation:           protocol.OperationCreate,
		ResourceID:          "11111111-1111-1111-1111-111111111111",
		DesiredStateVersion: 1,
		IdempotencyKey:      idempotencyKey,
		CorrelationID:       "22222222-2222-2222-2222-222222222222",
		Deadline:            time.Now().Add(5 * time.Minute),
		IssuedAt:            time.Now(),
		RequestDigest:       "sha256:" + strings.Repeat("0", 64),
		Payload:             json.RawMessage(`{}`),
	}
}

func TestReportOperationResultsPostsDispatchedResult(t *testing.T) {
	var received operationResultsRequest

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if err := json.NewDecoder(r.Body).Decode(&received); err != nil {
			t.Fatalf("decoding request body: %v", err)
		}

		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	envelope := testEnvelope("33333333-3333-3333-3333-333333333333")

	cfg := *withSigning(&Config{
		ControlPlaneURL: server.URL,
		Dispatch: func(ctx context.Context, _ protocol.SignedOperation, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
			return protocol.ResultEnvelope{
				ProtocolVersion:      op.ProtocolVersion,
				Capability:           op.Capability,
				ResourceID:           op.ResourceID,
				IdempotencyKey:       op.IdempotencyKey,
				CorrelationID:        op.CorrelationID,
				Status:               protocol.StatusApplied,
				ObservedStateVersion: op.DesiredStateVersion,
				ObservedStateDigest:  "sha256:" + strings.Repeat("1", 64),
				GenerationID:         "gen-1",
				Errors:               []protocol.ResultError{},
				CompletedAt:          time.Now().UTC(),
			}, nil
		},
	})

	if err := reportOperationResults(server.Client(), cfg, "credential", []protocol.SignedOperation{signTestOperation(t, envelope)}); err != nil {
		t.Fatalf("reportOperationResults returned error: %v", err)
	}

	if len(received.Results) != 1 {
		t.Fatalf("got %d results, want 1", len(received.Results))
	}

	if received.Results[0].IdempotencyKey != envelope.IdempotencyKey {
		t.Errorf("IdempotencyKey = %q, want %q", received.Results[0].IdempotencyKey, envelope.IdempotencyKey)
	}

	if received.Results[0].Status != protocol.StatusApplied {
		t.Errorf("Status = %q, want %q", received.Results[0].Status, protocol.StatusApplied)
	}
}

func TestReportOperationResultsSendsSyntheticFailedResultWhenDispatchErrors(t *testing.T) {
	var received operationResultsRequest

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if err := json.NewDecoder(r.Body).Decode(&received); err != nil {
			t.Fatalf("decoding request body: %v", err)
		}

		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	envelope := testEnvelope("44444444-4444-4444-4444-444444444444")

	cfg := *withSigning(&Config{
		ControlPlaneURL: server.URL,
		Dispatch: func(ctx context.Context, _ protocol.SignedOperation, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
			return protocol.ResultEnvelope{}, errors.New("boom")
		},
	})

	if err := reportOperationResults(server.Client(), cfg, "credential", []protocol.SignedOperation{signTestOperation(t, envelope)}); err != nil {
		t.Fatalf("reportOperationResults returned error: %v", err)
	}

	if len(received.Results) != 1 {
		t.Fatalf("got %d results, want 1", len(received.Results))
	}

	result := received.Results[0]

	if result.Status != protocol.StatusFailed {
		t.Errorf("Status = %q, want %q", result.Status, protocol.StatusFailed)
	}

	if result.IdempotencyKey != envelope.IdempotencyKey {
		t.Errorf("IdempotencyKey = %q, want %q", result.IdempotencyKey, envelope.IdempotencyKey)
	}

	if len(result.Errors) != 1 || result.Errors[0].Code != "dispatch_failed" {
		t.Errorf("Errors = %+v, want one dispatch_failed entry", result.Errors)
	}
}

// An empty pending_operations list never reaching reportOperationResults at all is
// runOneCycle's own responsibility (it gates the call on len(pending) > 0), covered by
// TestRunOneCycleSkipsOperationResultsWhenNoPendingOperations in daemon_test.go.

// An operation that fails the signature check never reaches Dispatch: a forged one is answered
// rejected with the reason, one that only waited too long is left for the panel to sign again.
func TestReportOperationResultsChecksSignaturesBeforeDispatch(t *testing.T) {
	var received operationResultsRequest

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if err := json.NewDecoder(r.Body).Decode(&received); err != nil {
			t.Fatalf("decoding request body: %v", err)
		}

		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	dispatched := 0

	cfg := *withSigning(&Config{
		ControlPlaneURL: server.URL,
		Dispatch: func(ctx context.Context, _ protocol.SignedOperation, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
			dispatched++

			return protocol.ResultEnvelope{IdempotencyKey: op.IdempotencyKey, Status: protocol.StatusApplied, Errors: []protocol.ResultError{}}, nil
		},
	})

	forged := signTestOperation(t, testEnvelope("55555555-5555-5555-5555-555555555555"))
	forged.Signature = strings.Repeat("A", 86) + "=="

	otherNode := testEnvelope("66666666-6666-6666-6666-666666666666")
	otherSigned := signTestOperation(t, otherNode)
	cfgOther := cfg
	cfgOther.NodeUUID = "5f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6"

	late := signTestOperationAt(t, testEnvelope("77777777-7777-7777-7777-777777777777"), time.Now().Add(-time.Hour))
	garbage := protocol.SignedOperation{Signed: "!!", KeyID: 1, Signature: forged.Signature}

	if err := reportOperationResults(server.Client(), cfg, "credential", []protocol.SignedOperation{forged, late, garbage}); err != nil {
		t.Fatal(err)
	}

	if dispatched != 0 {
		t.Fatalf("%d refused operations were dispatched", dispatched)
	}

	if len(received.Results) != 1 || received.Results[0].Status != protocol.StatusRejected || received.Results[0].Errors[0].Code != "bad_signature" || received.Results[0].IdempotencyKey != "55555555-5555-5555-5555-555555555555" {
		t.Fatalf("got %+v, want one bad_signature rejection", received.Results)
	}

	received = operationResultsRequest{}

	if err := reportOperationResults(server.Client(), cfgOther, "credential", []protocol.SignedOperation{otherSigned}); err != nil {
		t.Fatal(err)
	}

	if dispatched != 0 || len(received.Results) != 1 || received.Results[0].Errors[0].Code != "wrong_node" {
		t.Fatalf("got %+v, want one wrong_node rejection", received.Results)
	}
}
