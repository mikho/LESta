package daemon

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// operationResultsRequest is the JSON body POSTed to
// <ControlPlaneURL>/agent/v1/operation-results. Every result in it was signed by the applier that
// ran the operation; the daemon only carries it.
type operationResultsRequest struct {
	Results []protocol.SignedResult `json:"results"`
}

// reportOperationResults hands each of pending's signed operations to its applier via
// cfg.Dispatch, then POSTs the signed results in one request. An operation of a long-running
// capability goes to the long lane instead, which reports it on its own. The result of a capability in
// cfg.ReportAtOnce is posted as soon as it exists. An operation that expired while the
// ones before it ran is skipped without a result: it stays Dispatched and the panel signs it again
// on the next heartbeat. An operation the applier gives no result for (a forged signature, a
// replay, an applier that cannot be reached) is only logged; the panel times it out. A non-2xx
// response from the POST is returned as an error and not retried within this cycle; the
// operation stays Dispatched server-side and is redelivered on the next heartbeat.
func reportOperationResults(client *http.Client, cfg Config, credential string, pending []protocol.SignedOperation) error {
	results := make([]protocol.SignedResult, 0, len(pending))

	for _, signed := range pending {
		envelope, readable := unverifiedEnvelope(signed)

		if cfg.longLane != nil && readable && cfg.LongRunning[envelope.Capability] {
			cfg.longLane.offer(signed, envelope.IdempotencyKey)

			continue
		}

		result, ok := applySigned(cfg, signed, true)
		if !ok {
			continue
		}

		results = append(results, result)

		// An operation that restarts this daemon a moment after it answers (an agent upgrade) is
		// reported at once, with what came before it. Waiting for the rest of the batch would let
		// the restart come first: the result would be lost and the panel would never confirm the
		// upgrade.
		if readable && cfg.ReportAtOnce[envelope.Capability] {
			if err := postOperationResults(client, cfg, credential, results); err != nil {
				return err
			}

			results = results[:0]
		}
	}

	if len(results) == 0 {
		return nil
	}

	return postOperationResults(client, cfg, credential, results)
}

// applySigned hands one signed operation to the applier instance its capability names and returns
// the result that applier signed. ok is false when there is no result to report: a late
// operation when skipLate is set, one too damaged to route, or one the applier gave no result
// for. The capability read here only routes the operation; the applier checks everything itself
// and signs a rejection for whatever it refuses after the signature verified.
func applySigned(cfg Config, signed protocol.SignedOperation, skipLate bool) (protocol.SignedResult, bool) {
	envelope, addressable := unverifiedEnvelope(signed)
	if !addressable {
		log.Printf("refused an operation that cannot be read")

		return protocol.SignedResult{}, false
	}

	if skipLate {
		if _, verr := cfg.checkSigned(signed); verr != nil && isLate(verr) {
			log.Printf("operation %s left for the panel to sign again: %v", envelope.IdempotencyKey, verr)

			return protocol.SignedResult{}, false
		}
	}

	result, err := cfg.Dispatch(context.Background(), signed, envelope.Capability)
	if err != nil {
		log.Printf("operation %s: no result: %v", envelope.IdempotencyKey, err)

		return protocol.SignedResult{}, false
	}

	return result, true
}

// postOperationResults POSTs one batch to the control plane. A non-2xx response or network
// error is returned as an error.
func postOperationResults(client *http.Client, cfg Config, credential string, results []protocol.SignedResult) error {
	body, err := json.Marshal(operationResultsRequest{Results: results})
	if err != nil {
		return fmt.Errorf("marshaling operation-results request: %w", err)
	}

	httpReq, err := http.NewRequest(http.MethodPost, cfg.ControlPlaneURL+"/agent/v1/operation-results", bytes.NewReader(body))
	if err != nil {
		return fmt.Errorf("building operation-results request: %w", err)
	}

	httpReq.Header.Set("Content-Type", "application/json")
	httpReq.Header.Set("Authorization", "Bearer "+credential)

	resp, err := client.Do(httpReq)
	if err != nil {
		return fmt.Errorf("sending operation-results request: %w", err)
	}
	defer resp.Body.Close()

	respBody, _ := io.ReadAll(io.LimitReader(resp.Body, maxAckBody))

	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		return fmt.Errorf("operation-results request returned status %d: %s", resp.StatusCode, string(respBody))
	}

	return nil
}
