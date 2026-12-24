package daemon

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"sync/atomic"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// TestPollAndDispatchFileOpsReportsResultWithoutWaitingForDispatch proves
// the one real behavior this fast lane exists for: pollAndDispatchFileOps
// itself returns immediately after kicking off a dispatch goroutine per
// operation, never blocking the caller (and so never blocking the next
// poll tick) on a slow Dispatch call -- the result still reaches the
// results endpoint, just asynchronously.
func TestPollAndDispatchFileOpsReportsResultWithoutWaitingForDispatch(t *testing.T) {
	resultReceived := make(chan protocol.SignedResult, 1)
	signed := signTestOperation(t, protocol.OperationEnvelope{
		Capability:     "files.manager.v1",
		Operation:      protocol.OperationObserve,
		ResourceID:     "11111111-1111-1111-1111-111111111111",
		IdempotencyKey: "22222222-2222-2222-2222-222222222222",
		CorrelationID:  "33333333-3333-3333-3333-333333333333",
		Deadline:       time.Now().Add(time.Minute).UTC().Truncate(time.Second),
	})

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/agent/v1/file-operations/poll":
			_ = json.NewEncoder(w).Encode(fileOpsPollResponse{
				PendingOperations: []protocol.SignedOperation{signed},
			})
		case "/agent/v1/operation-results":
			var body operationResultsRequest
			_ = json.NewDecoder(r.Body).Decode(&body)

			if len(body.Results) == 1 {
				resultReceived <- body.Results[0]
			}

			w.Write([]byte(`{"accepted":1}`))
		}
	}))
	defer server.Close()

	dispatchStarted := make(chan struct{})

	cfg := *withSigning(&Config{
		ControlPlaneURL: server.URL,
		Dispatch: func(ctx context.Context, signed protocol.SignedOperation, capability string) (protocol.SignedResult, error) {
			close(dispatchStarted)
			// A deliberately slow dispatch: proves pollAndDispatchFileOps
			// itself already returned well before this completes.
			time.Sleep(50 * time.Millisecond)

			return routedDispatch(ctx, signed, capability)
		},
	})

	pollStarted := time.Now()

	if err := pollAndDispatchFileOps(server.Client(), cfg, "credential"); err != nil {
		t.Fatalf("pollAndDispatchFileOps returned an error: %v", err)
	}

	if elapsed := time.Since(pollStarted); elapsed >= 50*time.Millisecond {
		t.Fatalf("pollAndDispatchFileOps took %v, expected it to return well before the 50ms slow dispatch completes", elapsed)
	}

	select {
	case <-dispatchStarted:
	case <-time.After(time.Second):
		t.Fatal("Dispatch was never called")
	}

	select {
	case result := <-resultReceived:
		if result.Signature != "applied:files.manager.v1" || result.Signed != signed.Signed {
			t.Fatalf("result = %+v, want the one the applier signed for the operation", result)
		}
	case <-time.After(time.Second):
		t.Fatal("no result was ever reported to /agent/v1/operation-results")
	}
}

// TestFileOpsPollIntervalDefaultIsMuchTighterThanAHeartbeat documents and
// locks in the one real property this whole fast lane exists for: its own
// default poll interval is an order of magnitude tighter than a typical
// production heartbeat interval (60s, confirmed in
// cmd/lesta-agent/main.go's own readDaemonConfig default).
func TestFileOpsPollIntervalDefaultIsMuchTighterThanAHeartbeat(t *testing.T) {
	const typicalHeartbeatInterval = 60 * time.Second

	if defaultFileOpsPollInterval >= typicalHeartbeatInterval {
		t.Fatalf("defaultFileOpsPollInterval = %v, expected well under the typical %v heartbeat interval", defaultFileOpsPollInterval, typicalHeartbeatInterval)
	}
}

// TestPollAndDispatchFileOpsNeverStartsARunningOperationTwice: a poll that returns an operation
// still running from an earlier poll does not start it again.
func TestPollAndDispatchFileOpsNeverStartsARunningOperationTwice(t *testing.T) {
	signed := signTestOperation(t, protocol.OperationEnvelope{
		Capability:     "files.manager.v1",
		Operation:      protocol.OperationObserve,
		ResourceID:     "11111111-1111-1111-1111-111111111111",
		IdempotencyKey: "44444444-4444-4444-4444-444444444444",
		CorrelationID:  "33333333-3333-3333-3333-333333333333",
		Deadline:       time.Now().Add(time.Minute).UTC().Truncate(time.Second),
	})

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/agent/v1/file-operations/poll" {
			_ = json.NewEncoder(w).Encode(fileOpsPollResponse{
				PendingOperations: []protocol.SignedOperation{signed},
			})

			return
		}

		w.Write([]byte(`{"accepted":1}`))
	}))
	defer server.Close()

	var started atomic.Int32
	release := make(chan struct{})
	finished := make(chan struct{})

	cfg := *withSigning(&Config{
		ControlPlaneURL: server.URL,
		Dispatch: func(ctx context.Context, signed protocol.SignedOperation, capability string) (protocol.SignedResult, error) {
			started.Add(1)
			<-release
			defer close(finished)

			return routedDispatch(ctx, signed, capability)
		},
	})

	for range 3 {
		if err := pollAndDispatchFileOps(server.Client(), cfg, "credential"); err != nil {
			t.Fatal(err)
		}
	}

	time.Sleep(20 * time.Millisecond)
	if n := started.Load(); n != 1 {
		t.Fatalf("the operation was started %d times, want 1", n)
	}

	close(release)
	<-finished
}

// TestPollAndDispatchFileOpsRunsAtMostALimitedNumberAtOnce: a poll that hands out more operations
// than the limit starts only maxConcurrentFileOps of them, and the rest still run once a slot frees.
func TestPollAndDispatchFileOpsRunsAtMostALimitedNumberAtOnce(t *testing.T) {
	const handedOut = maxConcurrentFileOps + 6

	var pending []protocol.SignedOperation
	for i := range handedOut {
		pending = append(pending, signTestOperation(t, protocol.OperationEnvelope{
			Capability:     "files.manager.v1",
			Operation:      protocol.OperationObserve,
			ResourceID:     "11111111-1111-1111-1111-111111111111",
			IdempotencyKey: fmt.Sprintf("55555555-5555-5555-5555-%012d", i),
			CorrelationID:  "33333333-3333-3333-3333-333333333333",
			Deadline:       time.Now().Add(time.Minute).UTC().Truncate(time.Second),
		}))
	}

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/agent/v1/file-operations/poll" {
			_ = json.NewEncoder(w).Encode(fileOpsPollResponse{PendingOperations: pending})

			return
		}

		w.Write([]byte(`{"accepted":1}`))
	}))
	defer server.Close()

	var running, started atomic.Int32
	release := make(chan struct{})
	finished := make(chan struct{}, handedOut)

	cfg := *withSigning(&Config{
		ControlPlaneURL: server.URL,
		Dispatch: func(ctx context.Context, signed protocol.SignedOperation, capability string) (protocol.SignedResult, error) {
			running.Add(1)
			started.Add(1)
			<-release
			running.Add(-1)
			defer func() { finished <- struct{}{} }()

			return routedDispatch(ctx, signed, capability)
		},
	})

	if err := pollAndDispatchFileOps(server.Client(), cfg, "credential"); err != nil {
		t.Fatal(err)
	}

	time.Sleep(50 * time.Millisecond)
	if n := running.Load(); n != maxConcurrentFileOps {
		t.Fatalf("%d operations run at once, want %d", n, maxConcurrentFileOps)
	}

	close(release)

	for range handedOut {
		select {
		case <-finished:
		case <-time.After(5 * time.Second):
			t.Fatalf("only %d of %d operations ran", started.Load(), handedOut)
		}
	}
}
