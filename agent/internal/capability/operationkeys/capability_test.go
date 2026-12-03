package operationkeys

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/mikho/LESta/agent/internal/protocol"
)

const resourceID = "00000000-0000-4000-8000-000000000001"

var (
	keyA = strings.Repeat("a1", 32)
	keyB = strings.Repeat("b2", 32)
	keyC = strings.Repeat("c3", 32)
)

func readKeys(path string) (protocol.OperationKeys, error) {
	content, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}

	return protocol.ParseOperationKeys(content)
}

// pinned returns a capability over a keys file holding content.
func pinned(t *testing.T, content string) (*OperationKeysCapability, string) {
	t.Helper()

	path := filepath.Join(t.TempDir(), "operation-keys")
	if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}

	return New(Config{Path: path, Load: readKeys}), path
}

func op(key string, keyID int, body string) protocol.OperationEnvelope {
	return protocol.OperationEnvelope{
		ProtocolVersion:     protocol.SignedProtocolVersion,
		Capability:          "node.operation-keys.v1",
		Operation:           protocol.OperationUpdate,
		ResourceID:          resourceID,
		DesiredStateVersion: 1,
		IdempotencyKey:      key,
		CorrelationID:       "00000000-0000-4000-8000-0000000000c1",
		KeyID:               keyID,
		Payload:             json.RawMessage(body),
	}
}

func list(entries ...string) string {
	return `{"keys":[` + strings.Join(entries, ",") + `]}`
}

func entry(id, key string) string {
	return `{"key_id":` + id + `,"public_key":"` + key + `"}`
}

func apply(t *testing.T, c *OperationKeysCapability, env protocol.OperationEnvelope) protocol.ResultEnvelope {
	t.Helper()

	res, err := c.Apply(context.Background(), env)
	if err != nil {
		t.Fatal(err)
	}

	return res
}

func errorCode(res protocol.ResultEnvelope) string {
	if len(res.Errors) == 0 {
		return ""
	}

	return res.Errors[0].Code
}

func TestARotationAddsAndThenRetiresAKey(t *testing.T) {
	c, path := pinned(t, "1:"+keyA+"\n")

	res := apply(t, c, op("00000000-0000-4000-8000-000000000101", 1, list(entry("2", keyB), entry("1", keyA))))
	if res.Status != protocol.StatusApplied || string(res.Data) != `{"key_ids":[1,2]}` {
		t.Fatalf("adding key 2: %+v", res)
	}

	if got, _ := os.ReadFile(path); string(got) != "1:"+keyA+"\n2:"+keyB+"\n" {
		t.Fatalf("file holds %q, want the keys sorted by ID", got)
	}

	// Signed with the new key, the old one is dropped.
	res = apply(t, c, op("00000000-0000-4000-8000-000000000102", 2, list(entry("2", keyB))))
	if res.Status != protocol.StatusApplied {
		t.Fatalf("retiring key 1: %+v", res)
	}

	if got, _ := os.ReadFile(path); string(got) != "2:"+keyB+"\n" {
		t.Fatalf("file holds %q", got)
	}

	info, err := os.Stat(path)
	if err != nil || info.Mode().Perm() != 0o644 {
		t.Fatalf("mode %v, %v", info.Mode(), err)
	}

	// The same list again changes nothing.
	res = apply(t, c, op("00000000-0000-4000-8000-000000000103", 2, list(entry("2", keyB))))
	if res.Status != protocol.StatusAlreadyApplied {
		t.Fatalf("same list: %+v", res)
	}
}

func TestARotationThatWouldLockTheSignerOutIsRefused(t *testing.T) {
	before := "1:" + keyA + "\n2:" + keyB + "\n"

	for _, tc := range []struct {
		name  string
		keyID int
		body  string
		code  string
	}{
		{"drops the signing key", 1, list(entry("2", keyB)), "drops_signing_key"},
		{"rebinds the signing key", 1, list(entry("1", keyC)), "drops_signing_key"},
		{"signed by an unpinned key", 3, list(entry("3", keyC)), "drops_signing_key"},
		{"rebinds another pinned id", 1, list(entry("1", keyA), entry("2", keyC)), "key_id_reused"},
		{"unsigned, from root", 0, list(entry("1", keyA)), "not_signed"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			c, path := pinned(t, before)

			res := apply(t, c, op("00000000-0000-4000-8000-000000000201", tc.keyID, tc.body))
			if res.Status != protocol.StatusRejected || errorCode(res) != tc.code {
				t.Fatalf("got %s %s, want rejected %s", res.Status, errorCode(res), tc.code)
			}

			if got, _ := os.ReadFile(path); string(got) != before {
				t.Fatalf("the keys file changed: %q", got)
			}
		})
	}
}

func TestAnUnreadableKeysFileFailsWithoutWriting(t *testing.T) {
	c, path := pinned(t, "not a key\n")

	res := apply(t, c, op("00000000-0000-4000-8000-000000000301", 1, list(entry("1", keyA))))
	if res.Status != protocol.StatusFailed || errorCode(res) != "keys_unreadable" {
		t.Fatalf("got %+v", res)
	}

	if got, _ := os.ReadFile(path); string(got) != "not a key\n" {
		t.Fatalf("the keys file changed: %q", got)
	}
}

func TestValidatePayloadAcceptsOneToFourKeys(t *testing.T) {
	for _, raw := range []string{
		list(entry("1", keyA)),
		list(entry("65535", keyA), entry("1", keyB), entry("7", keyC), entry("8", strings.Repeat("d4", 32))),
	} {
		if err := ValidatePayload(protocol.OperationUpdate, resourceID, json.RawMessage(raw)); err != nil {
			t.Errorf("%s: %v", raw, err)
		}
	}
}

func TestValidatePayloadRefusesHostilePayloadsWithApplysCode(t *testing.T) {
	five := list(entry("1", keyA), entry("2", keyB), entry("3", keyC), entry("4", strings.Repeat("d4", 32)), entry("5", strings.Repeat("e5", 32)))

	for _, tc := range []struct {
		name      string
		operation protocol.Operation
		raw       string
		code      string
	}{
		{"delete", protocol.OperationDelete, list(entry("1", keyA)), "unsupported_operation"},
		{"create", protocol.OperationCreate, list(entry("1", keyA)), "unsupported_operation"},
		{"no keys", protocol.OperationUpdate, `{"keys":[]}`, "invalid_payload"},
		{"null keys", protocol.OperationUpdate, `{"keys":null}`, "invalid_payload"},
		{"empty", protocol.OperationUpdate, `{}`, "invalid_payload"},
		{"five keys", protocol.OperationUpdate, five, "invalid_payload"},
		{"id zero", protocol.OperationUpdate, list(entry("0", keyA)), "invalid_payload"},
		{"id negative", protocol.OperationUpdate, list(entry("-1", keyA)), "invalid_payload"},
		{"id too large", protocol.OperationUpdate, list(entry("65536", keyA)), "invalid_payload"},
		{"id as string", protocol.OperationUpdate, `{"keys":[{"key_id":"1","public_key":"` + keyA + `"}]}`, "invalid_payload"},
		{"same id twice", protocol.OperationUpdate, list(entry("1", keyA), entry("1", keyB)), "invalid_payload"},
		{"same key twice", protocol.OperationUpdate, list(entry("1", keyA), entry("2", keyA)), "invalid_payload"},
		{"upper-case hex", protocol.OperationUpdate, list(entry("1", strings.ToUpper(keyA))), "invalid_payload"},
		{"short key", protocol.OperationUpdate, list(entry("1", keyA[:62])), "invalid_payload"},
		{"newline in key", protocol.OperationUpdate, list(entry("1", keyA[:63]+`\n`)), "invalid_payload"},
		{"injected line", protocol.OperationUpdate, list(entry("1", keyA+`\n2:`+keyB)), "invalid_payload"},
		{"nul", protocol.OperationUpdate, list(entry("1", keyA[:63]+`\u0000`)), "invalid_payload"},
		{"unknown field", protocol.OperationUpdate, `{"keys":[{"key_id":1,"public_key":"` + keyA + `","x":1}]}`, "invalid_payload"},
		{"unknown top field", protocol.OperationUpdate, `{"keys":[],"path":"../etc"}`, "invalid_payload"},
		{"long", protocol.OperationUpdate, list(entry("1", strings.Repeat("a", 4096))), "invalid_payload"},
		{"two documents", protocol.OperationUpdate, list(entry("1", keyA)) + `{}`, "invalid_payload"},
		{"not json", protocol.OperationUpdate, `../`, "invalid_payload"},
	} {
		err := ValidatePayload(tc.operation, resourceID, json.RawMessage(tc.raw))

		var verr *ValidationError
		if !errors.As(err, &verr) || verr.Code != tc.code {
			t.Errorf("%s: got %v, want code %s", tc.name, err, tc.code)
		}
	}
}
