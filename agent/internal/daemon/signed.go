package daemon

import (
	"bytes"
	"encoding/base64"
	"encoding/json"
	"errors"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// checkSigned runs the checks the applier will run that need no state of the applier's own (its
// record of operation IDs): signature, node, time. The heartbeat lane uses it to leave an expired
// operation for the panel to sign again instead of having the applier reject it. The applier
// still checks everything on its own.
func (cfg Config) checkSigned(signed protocol.SignedOperation) (protocol.OperationEnvelope, *protocol.VerifyError) {
	now := time.Now()
	if cfg.Now != nil {
		now = cfg.Now()
	}

	if cfg.OperationKeys == nil {
		return protocol.OperationEnvelope{}, &protocol.VerifyError{Reason: "unknown_key", Message: protocol.ErrNoOperationKeys.Error()}
	}

	keys, err := cfg.OperationKeys()
	if err != nil {
		return protocol.OperationEnvelope{}, &protocol.VerifyError{Reason: "unknown_key", Message: err.Error()}
	}

	op, err := protocol.VerifyOperation(signed, keys, cfg.NodeUUID, now)
	if err != nil {
		var verr *protocol.VerifyError
		if errors.As(err, &verr) {
			return protocol.OperationEnvelope{}, verr
		}

		return protocol.OperationEnvelope{}, &protocol.VerifyError{Reason: "malformed", Message: err.Error()}
	}

	return op, nil
}

// isLate reports a refusal that only means the operation waited too long (or the clocks differ):
// the panel signs it again when it hands it out again.
func isLate(verr *protocol.VerifyError) bool {
	return verr.Reason == "expired" || verr.Reason == "not_yet_valid"
}

// unverifiedEnvelope reads the identifying fields of an operation, only to route it to an applier
// and to name it in the log. Nothing read here is trusted or acted on.
func unverifiedEnvelope(signed protocol.SignedOperation) (protocol.OperationEnvelope, bool) {
	raw, err := base64.StdEncoding.DecodeString(signed.Signed)
	if err != nil || len(raw) > protocol.MaxSignedFileOperationBytes {
		return protocol.OperationEnvelope{}, false
	}

	var op protocol.OperationEnvelope
	if err := json.NewDecoder(bytes.NewReader(raw)).Decode(&op); err != nil || op.IdempotencyKey == "" {
		return protocol.OperationEnvelope{}, false
	}

	return op, true
}
