package daemon

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"sync"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// A long operation runs away from the heartbeat: reporting returns while it still works, the same
// operation handed out again is not run twice, and its result is reported when it ends.
func TestALongOperationRunsBesideTheHeartbeatOnceAndReportsItself(t *testing.T) {
	var (
		mu       sync.Mutex
		reported []string
	)

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var body operationResultsRequest
		_ = json.NewDecoder(r.Body).Decode(&body)

		mu.Lock()
		for _, result := range body.Results {
			reported = append(reported, result.Signature)
		}
		mu.Unlock()

		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	release := make(chan struct{})
	started := make(chan struct{}, 4)

	cfg := *withSigning(&Config{
		ControlPlaneURL: server.URL,
		LongRunning:     map[string]bool{"backup.encrypted-artifacts.v1": true},
		Dispatch: func(ctx context.Context, signed protocol.SignedOperation, capability string) (protocol.SignedResult, error) {
			if capability == "backup.encrypted-artifacts.v1" {
				started <- struct{}{}
				<-release
			}

			return routedDispatch(ctx, signed, capability)
		},
	})
	cfg.longLane = newLongLane(server.Client(), cfg, "credential")

	backupEnvelope := testEnvelope("88888888-8888-4888-8888-888888888888")
	backupEnvelope.Capability = "backup.encrypted-artifacts.v1"
	backup := signTestOperation(t, backupEnvelope)
	nginx := signTestOperation(t, testEnvelope("99999999-9999-4999-8999-999999999999"))

	for range 2 {
		done := make(chan error, 1)
		go func() {
			done <- reportOperationResults(server.Client(), cfg, "credential", []protocol.SignedOperation{backup, nginx})
		}()

		select {
		case err := <-done:
			if err != nil {
				t.Fatal(err)
			}
		case <-time.After(5 * time.Second):
			t.Fatal("reporting waited for the long operation")
		}
	}

	<-started
	close(release)

	deadline := time.Now().Add(5 * time.Second)
	for {
		mu.Lock()
		got := append([]string(nil), reported...)
		mu.Unlock()

		backups := 0
		for _, signature := range got {
			if signature == "applied:backup.encrypted-artifacts.v1" {
				backups++
			}
		}

		if backups == 1 && len(got) == 3 {
			break
		}

		if time.Now().After(deadline) {
			t.Fatalf("reported %v, want two nginx results and the backup once", got)
		}

		time.Sleep(10 * time.Millisecond)
	}

	if len(started) != 0 {
		t.Fatal("the long operation ran twice")
	}
}
