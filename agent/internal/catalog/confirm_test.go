package catalog

import (
	"encoding/json"
	"os"
	"slices"
	"testing"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// Every capability in the catalog has decided whether it needs a passkey.
func TestEveryCapabilityDecidesWhetherItNeedsConfirmation(t *testing.T) {
	decided := make([]string, 0, len(confirmations))
	for name := range confirmations {
		decided = append(decided, name)
	}

	known := Capabilities()

	slices.Sort(decided)
	slices.Sort(known)

	if !slices.Equal(decided, known) {
		t.Fatalf("confirmations decide %v, the catalog has %v", decided, known)
	}
}

func TestNeedsConfirmationMatchesTheSharedVectors(t *testing.T) {
	raw, err := os.ReadFile("../../../docs/protocol/confirmation-vectors.json")
	if err != nil {
		t.Fatal(err)
	}

	var vectors struct {
		Cases []struct {
			Capability        string             `json:"capability"`
			Operation         protocol.Operation `json:"operation"`
			Payload           json.RawMessage    `json:"payload"`
			NeedsConfirmation bool               `json:"needs_confirmation"`
		} `json:"cases"`
	}

	if err := json.Unmarshal(raw, &vectors); err != nil {
		t.Fatal(err)
	}

	for _, c := range vectors.Cases {
		if got := NeedsConfirmation(c.Capability, c.Operation, c.Payload); got != c.NeedsConfirmation {
			t.Errorf("%s %s %s: got %v, want %v", c.Capability, c.Operation, c.Payload, got, c.NeedsConfirmation)
		}
	}
}
