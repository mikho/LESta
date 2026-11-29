package daemon

import (
	"bytes"
	"encoding/base64"
	"encoding/json"
	"errors"
	"strings"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// checkSigned runs the checks the applier will run that need no state of the applier's own (its
// record of operation IDs): signature, node, time. It lets the daemon answer a forged or damaged
// operation itself and leave an expired one for the panel to sign again, without bothering an
// applier. The applier still checks everything on its own.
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

// unverifiedEnvelope reads the identifying fields of a refused operation, only to address the
// rejected result to it. Nothing read here is trusted or acted on.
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

// refusedResult is the rejected result for an operation whose signature check failed. Its error
// code is the refusal's reason (bad_signature, wrong_node, ...).
func refusedResult(op protocol.OperationEnvelope, verr *protocol.VerifyError) protocol.ResultEnvelope {
	return protocol.ResultEnvelope{
		ProtocolVersion:      protocol.SignedProtocolVersion,
		Capability:           op.Capability,
		ResourceID:           op.ResourceID,
		IdempotencyKey:       op.IdempotencyKey,
		CorrelationID:        op.CorrelationID,
		Status:               protocol.StatusRejected,
		ObservedStateVersion: 0,
		ObservedStateDigest:  "sha256:" + strings.Repeat("0", 64),
		GenerationID:         "none",
		Errors:               []protocol.ResultError{{Code: verr.Reason, Message: verr.Message}},
		CompletedAt:          time.Now().UTC(),
	}
}
