package main

import (
	"slices"
	"testing"

	"github.com/mikho/LESta/agent/internal/catalog"
)

// The signer signs only what the catalog knows, and the appliers host what applierInstances
// lists: the two must name the same capabilities, or the panel could have an operation signed that
// no applier takes, or a capability no signature can ever reach.
func TestTheCatalogNamesExactlyTheHostedCapabilities(t *testing.T) {
	var hosted []string

	for _, instance := range applierInstances {
		for capability := range instance.hosted {
			hosted = append(hosted, capability)
		}
	}

	known := catalog.Capabilities()

	slices.Sort(hosted)
	slices.Sort(known)

	if !slices.Equal(hosted, known) {
		t.Fatalf("hosted %v, catalog %v", hosted, known)
	}
}
