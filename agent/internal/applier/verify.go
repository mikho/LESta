package applier

import (
	"encoding/json"
	"errors"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
	"github.com/mikho/LESta/agent/internal/replay"
)

// ReasonNotHosted is the refusal of an operation for a capability this instance does not host.
const ReasonNotHosted = "not_hosted"

// Verifier checks a signed operation before an applier instance runs it: the signature with the
// node's pinned keys, the node, the time, that it was never run before, that this instance hosts
// its capability and that its payload passes the capability's own check.
type Verifier struct {
	// Keys returns the pinned operation keys (protocol.LoadOperationKeys), read per operation so a
	// node enrolled again needs no restart.
	Keys func() (protocol.OperationKeys, error)
	// NodeID returns this node's own ID.
	NodeID func() (string, error)
	// Replay is this instance's record of operation IDs already run.
	Replay *replay.Store
	// Validate is the capability's payload check (catalog.ValidatePayload).
	Validate func(capability string, operation protocol.Operation, resourceID string, payload json.RawMessage) error
	// Now defaults to the clock.
	Now func() time.Time
}

// Verify returns the operation signed carries if it may run here. A refusal made after the
// signature verified also returns the operation (see protocol.VerifyOperation); before that, the
// operation is empty.
func (v *Verifier) Verify(signed protocol.SignedOperation, hosted map[string]bool) (protocol.OperationEnvelope, *protocol.VerifyError) {
	now := time.Now()
	if v.Now != nil {
		now = v.Now()
	}

	keys, err := v.Keys()
	if err != nil {
		return protocol.OperationEnvelope{}, &protocol.VerifyError{Reason: "unknown_key", Message: err.Error()}
	}

	nodeID, err := v.NodeID()
	if err != nil || !protocol.IsNodeID(nodeID) {
		return protocol.OperationEnvelope{}, &protocol.VerifyError{Reason: "wrong_node", Message: "this node's own id is not known"}
	}

	op, err := protocol.VerifyOperation(signed, keys, nodeID, now)
	if err != nil {
		var verr *protocol.VerifyError
		if errors.As(err, &verr) {
			return op, verr
		}

		return protocol.OperationEnvelope{}, &protocol.VerifyError{Reason: "malformed", Message: err.Error()}
	}

	if err := protocol.VerifyRequestDigest(op); err != nil {
		return op, &protocol.VerifyError{Reason: "malformed", Message: err.Error()}
	}

	// Checked before the replay record: another instance may host it and run it, so this refusal
	// is answered unsigned (see Server.serveSigned, scan F63).
	if !hosted[op.Capability] {
		return op, &protocol.VerifyError{Reason: ReasonNotHosted, Message: "capability " + op.Capability + " is not applied by this applier"}
	}

	if err := v.Replay.Admit(op.OperationID, *op.ExpiresAt, now); err != nil {
		reason := "replayed"
		if errors.Is(err, replay.ErrFull) {
			reason = "replay_store_full"
		} else if errors.Is(err, replay.ErrClockBehind) {
			reason = "expired"
		} else if !errors.Is(err, replay.ErrReplayed) {
			reason = "replay_store_unavailable"
		}

		return op, &protocol.VerifyError{Reason: reason, Message: err.Error()}
	}

	if err := v.Validate(op.Capability, op.Operation, op.ResourceID, op.Payload); err != nil {
		return op, &protocol.VerifyError{Reason: "invalid_payload", Message: err.Error()}
	}

	return op, nil
}
