package agentupgrade

import (
	"encoding/json"
	"errors"
	"strings"
	"testing"

	"github.com/mikho/LESta/agent/internal/protocol"
)

const validateResourceID = "00000000-0000-4000-8000-000000000001"

func TestValidatePayloadAcceptsARequest(t *testing.T) {
	f := newFixture(t)

	if err := ValidatePayload(protocol.OperationUpdate, validateResourceID, f.request(nil).Payload); err != nil {
		t.Error(err)
	}
}

func TestValidatePayloadRefusesHostilePayloadsWithApplysCode(t *testing.T) {
	f := newFixture(t)
	long := strings.Repeat("a", 4096)

	for _, tc := range []struct {
		name   string
		mutate func(*payload)
		code   string
	}{
		{"version", func(p *payload) { p.Version = "1.0.90\n" }, "invalid_version"},
		{"version path", func(p *payload) { p.Version = "../1.0.90" }, "invalid_version"},
		{"version leading zero", func(p *payload) { p.Version = "1.0.090" }, "invalid_version"},
		{"release path", func(p *payload) { p.ReleaseURL = f.server.URL + "/agent/v1/../agent-release" }, "invalid_download"},
		{"release subpath", func(p *payload) { p.ReleaseURL += "/binary" }, "invalid_download"},
		{"release query", func(p *payload) { p.ReleaseURL += "?x=1" }, "invalid_download"},
		{"release fragment", func(p *payload) { p.ReleaseURL += "#x" }, "invalid_download"},
		{"release no host", func(p *payload) { p.ReleaseURL = "/agent/v1/agent-release" }, "invalid_download"},
		{"token newline", func(p *payload) { p.DownloadToken = token + "\n" }, "invalid_download"},
		{"token long", func(p *payload) { p.DownloadToken = long }, "invalid_download"},
	} {
		err := ValidatePayload(protocol.OperationUpdate, validateResourceID, f.request(tc.mutate).Payload)
		assertCode(t, tc.name, err, tc.code)

		res, _ := f.cap.Apply(t.Context(), f.request(tc.mutate))
		if res.Status != protocol.StatusRejected || len(res.Errors) != 1 || res.Errors[0].Code != tc.code {
			t.Errorf("%s: Apply gave %s %+v, want %s", tc.name, res.Status, res.Errors, tc.code)
		}
	}

	for _, tc := range []struct {
		name      string
		operation protocol.Operation
		raw       string
		code      string
	}{
		{"create", protocol.OperationCreate, `{}`, "unsupported_operation"},
		{"delete", protocol.OperationDelete, `{}`, "unsupported_operation"},
		{"unknown field", protocol.OperationUpdate, `{"version":"1.0.90","binary_path":"/tmp/x"}`, "invalid_payload"},
		{"not json", protocol.OperationUpdate, `nope`, "invalid_payload"},
	} {
		assertCode(t, tc.name, ValidatePayload(tc.operation, validateResourceID, json.RawMessage(tc.raw)), tc.code)
	}
}

func assertCode(t *testing.T, name string, err error, code string) {
	t.Helper()

	var verr *ValidationError
	if !errors.As(err, &verr) || verr.Code != code {
		t.Errorf("%s: got %v, want code %s", name, err, code)
	}
}
