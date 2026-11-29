package protocol

import (
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"errors"
	"strings"
	"testing"
	"time"
)

const testNodeID = "4f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6"

var testNow = time.Date(2026, 11, 28, 10, 0, 0, 0, time.UTC)

func testKey(seed byte) ed25519.PrivateKey {
	return ed25519.NewKeyFromSeed([]byte(strings.Repeat(string([]byte{seed}), ed25519.SeedSize)))
}

func testEnvelope() OperationEnvelope {
	expires := testNow.Add(DefaultOperationLifetime)

	return OperationEnvelope{
		ProtocolVersion:     SignedProtocolVersion,
		Capability:          "web.nginx.v1",
		Operation:           OperationUpdate,
		ResourceID:          "0b1c2d3e-4f50-4a61-8b72-c3d4e5f60718",
		DesiredStateVersion: 3,
		IdempotencyKey:      "1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d",
		CorrelationID:       "2b3c4d5e-6f70-4b8c-9dae-1f2a3b4c5d6e",
		Deadline:            testNow.Add(10 * time.Minute),
		IssuedAt:            testNow,
		RequestDigest:       "sha256:" + strings.Repeat("ab", 32),
		Payload:             json.RawMessage(`{"server_name":"example.test","php":{"socket":"/run/x.sock"}}`),
		NodeID:              testNodeID,
		OperationID:         "00112233445566778899aabbccddeeff",
		ExpiresAt:           &expires,
		KeyID:               1,
	}
}

func testKeys() OperationKeys {
	return OperationKeys{1: testKey(1).Public().(ed25519.PublicKey)}
}

func mustSign(t *testing.T, op OperationEnvelope) SignedOperation {
	t.Helper()

	signed, err := SignOperation(op, op.KeyID, testKey(byte(op.KeyID)))
	if err != nil {
		t.Fatalf("signing: %v", err)
	}

	return signed
}

// signRaw signs arbitrary envelope bytes, the way a holder of the key could, to show the verifier
// refuses envelopes the signer would never produce.
func signRaw(envelope string, keyID int) SignedOperation {
	return SignedOperation{
		Signed:    base64.StdEncoding.EncodeToString([]byte(envelope)),
		KeyID:     keyID,
		Signature: base64.StdEncoding.EncodeToString(ed25519.Sign(testKey(byte(keyID)), signedMessage([]byte(envelope)))),
	}
}

func wantReason(t *testing.T, err error, reason string) {
	t.Helper()

	var verr *VerifyError
	if !errors.As(err, &verr) {
		t.Fatalf("got %v, want a refusal with reason %s", err, reason)
	}

	if verr.Reason != reason {
		t.Fatalf("got reason %s (%s), want %s", verr.Reason, verr.Message, reason)
	}
}

func TestCanonicalOperationIsStable(t *testing.T) {
	canonical, err := CanonicalOperation(testEnvelope())
	if err != nil {
		t.Fatal(err)
	}

	want := `{"capability":"web.nginx.v1","correlation_id":"2b3c4d5e-6f70-4b8c-9dae-1f2a3b4c5d6e","deadline":"2026-11-28T10:10:00Z","desired_state_version":3,"expires_at":"2026-11-28T10:05:00Z","idempotency_key":"1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d","issued_at":"2026-11-28T10:00:00Z","key_id":1,"node_id":"4f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6","operation":"update","operation_id":"00112233445566778899aabbccddeeff","payload":{"php":{"socket":"/run/x.sock"},"server_name":"example.test"},"protocol_version":"2","request_digest":"sha256:` + strings.Repeat("ab", 32) + `","resource_id":"0b1c2d3e-4f50-4a61-8b72-c3d4e5f60718"}`
	if string(canonical) != want {
		t.Fatalf("canonical form changed:\n got %s\nwant %s", canonical, want)
	}
}

func TestVerifyOperationAcceptsWhatTheSignerSigns(t *testing.T) {
	op := testEnvelope()

	got, err := VerifyOperation(mustSign(t, op), testKeys(), testNodeID, testNow)
	if err != nil {
		t.Fatalf("verify: %v", err)
	}

	again, _ := CanonicalOperation(got)
	original, _ := CanonicalOperation(op)

	if string(again) != string(original) {
		t.Fatalf("the verified envelope differs from the signed one")
	}
}

func TestVerifyOperationRefusesAChangedByte(t *testing.T) {
	signed := mustSign(t, testEnvelope())
	envelope, _ := base64.StdEncoding.DecodeString(signed.Signed)
	envelope[len(envelope)/2] ^= 0x01
	signed.Signed = base64.StdEncoding.EncodeToString(envelope)

	_, err := VerifyOperation(signed, testKeys(), testNodeID, testNow)
	wantReason(t, err, "bad_signature")
}

func TestVerifyOperationRefusesAChangedSignature(t *testing.T) {
	signed := mustSign(t, testEnvelope())
	signature, _ := base64.StdEncoding.DecodeString(signed.Signature)
	signature[0] ^= 0x80
	signed.Signature = base64.StdEncoding.EncodeToString(signature)

	_, err := VerifyOperation(signed, testKeys(), testNodeID, testNow)
	wantReason(t, err, "bad_signature")
}

func TestVerifyOperationRefusesAnotherKey(t *testing.T) {
	signed := mustSign(t, testEnvelope())

	signed.KeyID = 2
	_, err := VerifyOperation(signed, testKeys(), testNodeID, testNow)
	wantReason(t, err, "unknown_key")

	keys := testKeys()
	keys[2] = testKey(2).Public().(ed25519.PublicKey)
	_, err = VerifyOperation(signed, keys, testNodeID, testNow)
	wantReason(t, err, "bad_signature")
}

func TestVerifyOperationRefusesTheKeyIDInsideDifferingFromTheSigner(t *testing.T) {
	op := testEnvelope()
	op.KeyID = 2
	envelope, _ := CanonicalOperation(op)

	// Signed by key 1 but claiming key 2 inside.
	_, err := VerifyOperation(signRaw(string(envelope), 1), testKeys(), testNodeID, testNow)
	wantReason(t, err, "malformed")
}

func TestVerifyOperationRefusesAnotherNode(t *testing.T) {
	_, err := VerifyOperation(mustSign(t, testEnvelope()), testKeys(), "5f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6", testNow)
	wantReason(t, err, "wrong_node")
}

func TestVerifyOperationRefusesNonCanonicalEnvelopes(t *testing.T) {
	canonical, _ := CanonicalOperation(testEnvelope())
	c := string(canonical)

	cases := map[string]string{
		"whitespace":         strings.Replace(c, `,"deadline"`, `, "deadline"`, 1),
		"reordered keys":     `{"correlation_id":"2b3c4d5e-6f70-4b8c-9dae-1f2a3b4c5d6e","capability":"web.nginx.v1"` + c[len(`{"capability":"web.nginx.v1","correlation_id":"2b3c4d5e-6f70-4b8c-9dae-1f2a3b4c5d6e"`):],
		"unknown field":      strings.Replace(c, `{"capability"`, `{"aa":1,"capability"`, 1),
		"upper-case key":     strings.Replace(c, `"capability"`, `"Capability"`, 1),
		"duplicate key":      strings.Replace(c, `{"capability":"web.nginx.v1"`, `{"capability":"web.apache.v1","capability":"web.nginx.v1"`, 1),
		"escaped slash":      strings.Replace(c, `/run/x.sock`, `\/run\/x.sock`, 1),
		"fractional zeros":   strings.Replace(c, `"issued_at":"2026-11-28T10:00:00Z"`, `"issued_at":"2026-11-28T10:00:00.000Z"`, 1),
		"trailing data":      c + ` {}`,
		"not json":           "not json",
		"payload whitespace": strings.Replace(c, `{"php":`, `{ "php":`, 1),
	}

	for name, envelope := range cases {
		t.Run(name, func(t *testing.T) {
			if envelope == c {
				t.Fatal("the case did not change the envelope")
			}

			_, err := VerifyOperation(signRaw(envelope, 1), testKeys(), testNodeID, testNow)
			wantReason(t, err, "malformed")
		})
	}
}

func TestVerifyOperationRefusesOversizedEnvelopes(t *testing.T) {
	op := testEnvelope()
	op.Payload = json.RawMessage(`{"pad":"` + strings.Repeat("a", MaxSignedOperationBytes) + `"}`)
	envelope, _ := CanonicalOperation(op)

	if _, err := SignOperation(op, 1, testKey(1)); err == nil {
		t.Fatal("the signer signed an oversized envelope")
	}

	_, err := VerifyOperation(signRaw(string(envelope), 1), testKeys(), testNodeID, testNow)
	wantReason(t, err, "malformed")

	// The file manager carries file content, up to its own larger bound.
	op.Capability = filesManagerCapability
	if _, err := VerifyOperation(mustSign(t, op), testKeys(), testNodeID, testNow); err != nil {
		t.Fatalf("a large file manager envelope was refused: %v", err)
	}

	op.Payload = json.RawMessage(`{"pad":"` + strings.Repeat("a", MaxSignedFileOperationBytes) + `"}`)
	envelope, _ = CanonicalOperation(op)
	_, err = VerifyOperation(signRaw(string(envelope), 1), testKeys(), testNodeID, testNow)
	wantReason(t, err, "malformed")
}

func TestVerifyOperationChecksTime(t *testing.T) {
	op := testEnvelope()
	signed := mustSign(t, op)

	if _, err := VerifyOperation(signed, testKeys(), testNodeID, op.ExpiresAt.Add(OperationClockSkew)); err != nil {
		t.Fatalf("refused at the last moment allowed: %v", err)
	}

	_, err := VerifyOperation(signed, testKeys(), testNodeID, op.ExpiresAt.Add(OperationClockSkew+time.Millisecond))
	wantReason(t, err, "expired")

	_, err = VerifyOperation(signed, testKeys(), testNodeID, testNow.Add(-OperationClockSkew-time.Millisecond))
	wantReason(t, err, "not_yet_valid")

	long := testEnvelope()
	expires := long.IssuedAt.Add(MaxOperationLifetime + time.Millisecond)
	long.ExpiresAt = &expires
	_, err = VerifyOperation(mustSign(t, long), testKeys(), testNodeID, testNow)
	wantReason(t, err, "lifetime_too_long")

	backwards := testEnvelope()
	before := backwards.IssuedAt.Add(-time.Second)
	backwards.ExpiresAt = &before
	_, err = VerifyOperation(mustSign(t, backwards), testKeys(), testNodeID, testNow)
	wantReason(t, err, "lifetime_too_long")
}

func TestVerifyOperationRefusesMissingOrWrongSignedFields(t *testing.T) {
	cases := map[string]func(*OperationEnvelope){
		"unsigned version":  func(op *OperationEnvelope) { op.ProtocolVersion = "1" },
		"zero operation id": func(op *OperationEnvelope) { op.OperationID = zeroOperationID },
		"short operation id": func(op *OperationEnvelope) {
			op.OperationID = "0011"
		},
		"no expiry": func(op *OperationEnvelope) { op.ExpiresAt = nil },
	}
	reasons := map[string]string{"unsigned version": "unsupported_version"}

	for name, change := range cases {
		t.Run(name, func(t *testing.T) {
			op := testEnvelope()
			change(&op)

			want := reasons[name]
			if want == "" {
				want = "malformed"
			}

			_, err := VerifyOperation(mustSign(t, op), testKeys(), testNodeID, testNow)
			wantReason(t, err, want)
		})
	}
}

func TestVerifyOperationRefusesBrokenEncodings(t *testing.T) {
	good := mustSign(t, testEnvelope())

	cases := map[string]SignedOperation{
		"envelope not base64":  {Signed: "!!!", KeyID: 1, Signature: good.Signature},
		"empty envelope":       {Signed: "", KeyID: 1, Signature: good.Signature},
		"short signature":      {Signed: good.Signed, KeyID: 1, Signature: base64.StdEncoding.EncodeToString(make([]byte, 63))},
		"signature not base64": {Signed: good.Signed, KeyID: 1, Signature: "%%%"},
	}

	for name, signed := range cases {
		t.Run(name, func(t *testing.T) {
			_, err := VerifyOperation(signed, testKeys(), testNodeID, testNow)
			wantReason(t, err, "malformed")
		})
	}
}
