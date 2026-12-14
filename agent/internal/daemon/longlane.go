package daemon

import (
	"log"
	"net/http"
	"sync"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// longLaneCapacity bounds the operations waiting in the long lane. One that does not fit is
// left Dispatched; the panel hands it out again on a later heartbeat.
const longLaneCapacity = 32

// longLane applies the operations of long-running capabilities (Config.LongRunning: a backup or
// restore takes up to hours) one at a time, away from the heartbeat, and reports each result on
// its own. The heartbeat keeps going meanwhile. Until a result is reported the panel hands the
// operation out again on every heartbeat; the lane skips one it already holds, by idempotency key.
// A result lost on its way is not retried here: the panel hands the operation out again and the
// applier answers from its receipt.
type longLane struct {
	mu      sync.Mutex
	holding map[string]bool
	queue   chan protocol.SignedOperation
}

func newLongLane(client *http.Client, cfg Config, credential string) *longLane {
	lane := &longLane{holding: map[string]bool{}, queue: make(chan protocol.SignedOperation, longLaneCapacity)}

	go lane.run(client, cfg, credential)

	return lane
}

// offer takes signed into the lane unless it already holds that operation or is full.
func (l *longLane) offer(signed protocol.SignedOperation, idempotencyKey string) {
	l.mu.Lock()
	defer l.mu.Unlock()

	if l.holding[idempotencyKey] {
		return
	}

	select {
	case l.queue <- signed:
		l.holding[idempotencyKey] = true
	default:
		log.Printf("operation %s left for a later heartbeat: the long lane is full", idempotencyKey)
	}
}

func (l *longLane) run(client *http.Client, cfg Config, credential string) {
	for signed := range l.queue {
		// An operation that waited too long behind another is left for the panel to sign again.
		if result, ok := applySigned(cfg, signed, true); ok {
			if err := postOperationResults(client, cfg, credential, []protocol.SignedResult{result}); err != nil {
				log.Printf("long operation result report failed: %v", err)
			}
		}

		envelope, _ := unverifiedEnvelope(signed)

		l.mu.Lock()
		delete(l.holding, envelope.IdempotencyKey)
		l.mu.Unlock()
	}
}
