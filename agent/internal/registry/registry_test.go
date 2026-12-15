package registry_test

import (
	"os"
	"slices"
	"testing"

	"github.com/mikho/LESta/agent/internal/catalog"
	"github.com/mikho/LESta/agent/internal/registry"
)

// The panel's tests read this file; it must be what the registry says.
func TestTheCommittedJSONIsTheRegistry(t *testing.T) {
	committed, err := os.ReadFile("../../../docs/protocol/capabilities.json")
	if err != nil {
		t.Fatal(err)
	}

	if string(committed) != string(registry.JSON()) {
		t.Fatal("docs/protocol/capabilities.json is not the registry: write it again with `go run ./cmd/lesta-agent capabilities > ../docs/protocol/capabilities.json` (from agent/)")
	}
}

// The signer signs only what the catalog knows, and the appliers host what the registry lists:
// the two must name the same capabilities.
func TestTheCatalogNamesExactlyTheRegistry(t *testing.T) {
	known := catalog.Capabilities()
	listed := registry.Names()

	slices.Sort(known)
	slices.Sort(listed)

	if !slices.Equal(known, listed) {
		t.Fatalf("catalog %v, registry %v", known, listed)
	}
}

func TestEveryCapabilityHasOneKnownInstance(t *testing.T) {
	instances := map[string]registry.Instance{}
	for _, instance := range registry.Instances {
		instances[instance.Name] = instance
	}

	seen := map[string]bool{}

	for _, capability := range registry.Capabilities {
		if seen[capability.Name] {
			t.Errorf("%s is listed twice", capability.Name)
		}

		seen[capability.Name] = true

		if _, ok := instances[capability.Instance]; !ok {
			t.Errorf("%s names the unknown instance %q", capability.Name, capability.Instance)
		}
	}
}

// A long-running capability needs a deadline on the panel that is longer than its instance's
// timeout, so the node gives up first and its real result is not dropped; anything else has none.
func TestALongRunningCapabilityOutlastsItsInstance(t *testing.T) {
	instances := map[string]registry.Instance{}
	for _, instance := range registry.Instances {
		instances[instance.Name] = instance
	}

	for _, capability := range registry.Capabilities {
		timeout := instances[capability.Instance].TimeoutMinutes

		switch {
		case capability.LongRunning && capability.DeadlineMinutes <= timeout:
			t.Errorf("%s: deadline %d minutes is not longer than its instance's %d", capability.Name, capability.DeadlineMinutes, timeout)
		case capability.LongRunning && timeout == 0:
			t.Errorf("%s is long-running in an instance with the default two-minute timeout", capability.Name)
		case !capability.LongRunning && capability.DeadlineMinutes != 0:
			t.Errorf("%s has a deadline but is not long-running", capability.Name)
		}
	}
}
