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

// routedDispatch is a fake Dispatch: its "signed result" names the capability the operation was
// routed by and carries the operation it was given, so a test sees what the daemon forwarded.
func routedDispatch(_ context.Context, signed protocol.SignedOperation, capability string) (protocol.SignedResult, error) {
	return protocol.SignedResult{Signed: signed.Signed, Signature: "applied:" + capability}, nil
}

func TestReportOperationResultsPostsTheResultTheApplierSigned(t *testing.T) {
	var received operationResultsRequest

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if err := json.NewDecoder(r.Body).Decode(&received); err != nil {
			t.Fatalf("decoding request body: %v", err)
		}

		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	signed := signTestOperation(t, testEnvelope("33333333-3333-3333-3333-333333333333"))
	cfg := *withSigning(&Config{ControlPlaneURL: server.URL, Dispatch: routedDispatch})

	if err := reportOperationResults(server.Client(), cfg, "credential", []protocol.SignedOperation{signed}); err != nil {
		t.Fatalf("reportOperationResults returned error: %v", err)
	}

	if len(received.Results) != 1 || received.Results[0].Signature != "applied:web.nginx.v1" || received.Results[0].Signed != signed.Signed {
		t.Fatalf("got %+v, want the one result the applier signed", received.Results)
	}
}

// An agent upgrade restarts the daemon three seconds after it answers, so its result goes out
// before the operations after it are applied.
func TestReportOperationResultsPostsAnUpgradeResultBeforeTheRestOfTheBatch(t *testing.T) {
	var events []string

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var body operationResultsRequest
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			t.Fatalf("decoding request body: %v", err)
		}

		for _, result := range body.Results {
			events = append(events, "posted "+result.Signature)
		}

		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	dispatch := func(ctx context.Context, signed protocol.SignedOperation, capability string) (protocol.SignedResult, error) {
		events = append(events, "applied "+capability)

		return routedDispatch(ctx, signed, capability)
	}

	upgrade := testEnvelope("44444444-4444-4444-4444-444444444444")
	upgrade.Capability = "node.agent-upgrade.v1"

	pending := []protocol.SignedOperation{
		signTestOperation(t, testEnvelope("33333333-3333-3333-3333-333333333333")),
		signTestOperation(t, upgrade),
		signTestOperation(t, testEnvelope("55555555-5555-5555-5555-555555555555")),
	}

	cfg := *withSigning(&Config{ControlPlaneURL: server.URL, Dispatch: dispatch, ReportAtOnce: map[string]bool{"node.agent-upgrade.v1": true}})

	if err := reportOperationResults(server.Client(), cfg, "credential", pending); err != nil {
		t.Fatalf("reportOperationResults returned error: %v", err)
	}

	want := "applied web.nginx.v1;applied node.agent-upgrade.v1;posted applied:web.nginx.v1;posted applied:node.agent-upgrade.v1;applied web.nginx.v1;posted applied:web.nginx.v1"
	if got := strings.Join(events, ";"); got != want {
		t.Fatalf("got  %s\nwant %s", got, want)
	}
}

// The daemon never makes a result up: an applier that gives none leaves nothing to report.
func TestReportOperationResultsReportsNothingWhenTheApplierGivesNoResult(t *testing.T) {
	posted := false

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		posted = true
		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	cfg := *withSigning(&Config{
		ControlPlaneURL: server.URL,
		Dispatch: func(context.Context, protocol.SignedOperation, string) (protocol.SignedResult, error) {
			return protocol.SignedResult{}, errors.New("boom")
		},
	})

	if err := reportOperationResults(server.Client(), cfg, "credential", []protocol.SignedOperation{signTestOperation(t, testEnvelope("44444444-4444-4444-4444-444444444444"))}); err != nil {
		t.Fatalf("reportOperationResults returned error: %v", err)
	}

	if posted {
		t.Fatal("a result was posted although the applier gave none")
	}
}

// An empty pending_operations list never reaching reportOperationResults at all is
// runOneCycle's own responsibility (it gates the call on len(pending) > 0), covered by
// TestRunOneCycleSkipsOperationResultsWhenNoPendingOperations in daemon_test.go.

// The heartbeat lane leaves an operation that only waited too long for the panel to sign again
// and drops one it cannot read. Everything else goes to the applier, which decides what to sign:
// a forged operation and one for another node are its to refuse.
func TestReportOperationResultsSkipsLateOperationsAndForwardsTheRest(t *testing.T) {
	var received operationResultsRequest

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if err := json.NewDecoder(r.Body).Decode(&received); err != nil {
			t.Fatalf("decoding request body: %v", err)
		}

		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	var dispatched []string

	cfg := *withSigning(&Config{
		ControlPlaneURL: server.URL,
		Dispatch: func(ctx context.Context, signed protocol.SignedOperation, capability string) (protocol.SignedResult, error) {
			dispatched = append(dispatched, signed.Signed)

			return routedDispatch(ctx, signed, capability)
		},
	})

	forged := signTestOperation(t, testEnvelope("55555555-5555-5555-5555-555555555555"))
	forged.Signature = strings.Repeat("A", 86) + "=="

	late := signTestOperationAt(t, testEnvelope("77777777-7777-7777-7777-777777777777"), time.Now().Add(-time.Hour))
	garbage := protocol.SignedOperation{Signed: "!!", KeyID: 1, Signature: forged.Signature}

	if err := reportOperationResults(server.Client(), cfg, "credential", []protocol.SignedOperation{forged, late, garbage}); err != nil {
		t.Fatal(err)
	}

	if len(dispatched) != 1 || dispatched[0] != forged.Signed || len(received.Results) != 1 {
		t.Fatalf("dispatched %d operations and reported %d results, want only the forged one forwarded", len(dispatched), len(received.Results))
	}
}
