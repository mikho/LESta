package fragment

import (
	"errors"
	"strings"
	"testing"
)

// Audit A-16: when the node's other live fragments already fail the check,
// the refusal says so instead of blaming the tenant's change.
func TestBlameLiveConfigTellsABadCandidateFromABrokenNode(t *testing.T) {
	refused := &ValidationError{Code: "nginx_config_invalid", Message: "in /etc/nginx/lesta/old.conf:3"}

	brokenNode := func(string) error { return refused }
	if err := BlameLiveConfig(refused, "/tmp/candidate", "nginx_live_config_invalid", brokenNode); !isCode(err, "nginx_live_config_invalid") || !strings.Contains(err.Error(), "old.conf") {
		t.Fatalf("a node broken without the candidate should be blamed, got %v", err)
	}

	healthyNode := func(string) error { return nil }
	if err := BlameLiveConfig(refused, "/tmp/candidate", "nginx_live_config_invalid", healthyNode); !isCode(err, "nginx_config_invalid") {
		t.Fatalf("a candidate refused on a healthy node should stay blamed, got %v", err)
	}

	if err := BlameLiveConfig(refused, "", "nginx_live_config_invalid", brokenNode); !isCode(err, "nginx_config_invalid") {
		t.Fatalf("a check without a candidate has nothing to tell apart, got %v", err)
	}

	harness := errors.New("scratch directory unavailable")
	if err := BlameLiveConfig(harness, "/tmp/candidate", "nginx_live_config_invalid", brokenNode); err != harness {
		t.Fatalf("a harness failure is passed on unchanged, got %v", err)
	}
}

func isCode(err error, code string) bool {
	var verr *ValidationError

	return errors.As(err, &verr) && verr.Code == code
}
