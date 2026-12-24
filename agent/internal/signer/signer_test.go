package signer

import (
	"bytes"
	"crypto/ed25519"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"strings"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

const (
	nodeID   = "4f2c0a8e-1b3d-4c5e-8f60-718293a4b5c6"
	panelUID = 33
)

var now = time.Date(2026, 11, 28, 10, 0, 0, 0, time.UTC)

func key(id int) Key {
	return Key{ID: id, Private: ed25519.NewKeyFromSeed(bytes.Repeat([]byte{byte(id)}, ed25519.SeedSize))}
}

func testSigner() *Signer {
	return &Signer{Keys: []Key{key(2), key(1)}, Now: func() time.Time { return now }}
}

func request() Request {
	deadline := now.Add(10 * time.Minute)

	return Request{
		Request:             RequestSignOperation,
		NodeID:              nodeID,
		Capability:          "node.service-control.v1",
		Operation:           protocol.OperationUpdate,
		ResourceID:          "0b1c2d3e-4f50-4a61-8b72-c3d4e5f60718",
		DesiredStateVersion: 1,
		IdempotencyKey:      "1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d",
		CorrelationID:       "2b3c4d5e-6f70-4b8c-9dae-1f2a3b4c5d6e",
		Deadline:            &deadline,
		Payload:             json.RawMessage(`{"action":"restart","unit":"nginx"}`),
	}
}

func publicKeys(s *Signer) protocol.OperationKeys {
	keys := protocol.OperationKeys{}
	for _, k := range s.Keys {
		keys[k.ID] = k.Private.Public().(ed25519.PublicKey)
	}

	return keys
}

func TestSignProducesWhatANodeAccepts(t *testing.T) {
	s := testSigner()

	signed, op, refusal := s.Sign(request())
	if refusal != nil {
		t.Fatalf("refused: %v", refusal)
	}

	if signed.KeyID != 2 || op.KeyID != 2 {
		t.Fatalf("signed with key %d, want the newest, 2", signed.KeyID)
	}

	got, err := protocol.VerifyOperation(signed, publicKeys(s), nodeID, now)
	if err != nil {
		t.Fatalf("a node refuses it: %v", err)
	}

	if got.ExpiresAt.Sub(got.IssuedAt) != protocol.DefaultOperationLifetime || !protocol.IsOperationID(got.OperationID) {
		t.Fatalf("unexpected signed fields: %+v", got)
	}

	if err := protocol.VerifyRequestDigest(got); err != nil {
		t.Fatalf("request_digest: %v", err)
	}

	second, _, _ := s.Sign(request())
	if second.Signed == signed.Signed {
		t.Fatal("two signatures of the same request share an operation id")
	}
}

func TestSignNeverOutlivesTheDeadline(t *testing.T) {
	req := request()
	deadline := now.Add(2 * time.Minute)
	req.Deadline = &deadline

	_, op, refusal := testSigner().Sign(req)
	if refusal != nil {
		t.Fatalf("refused: %v", refusal)
	}

	if !op.ExpiresAt.Equal(deadline) {
		t.Fatalf("expires at %s, want the deadline %s", op.ExpiresAt, deadline)
	}
}

func TestSignNeverUsesAStagedKey(t *testing.T) {
	staged := key(3)
	staged.Staged = true

	s := &Signer{Keys: []Key{key(1), staged}, Now: func() time.Time { return now }}

	signed, _, refusal := s.Sign(request())
	if refusal != nil || signed.KeyID != 1 {
		t.Fatalf("signed with key %d (%v), want 1", signed.KeyID, refusal)
	}

	if published := s.PublicKeys(); len(published) != 2 || published[1].KeyID != 3 {
		t.Fatalf("published %+v, want the staged key too", published)
	}
}

// Scan F28: a node pins every key a node.operation-keys.v1 operation lists, so the signer must not
// sign a list holding a key it does not hold.
func TestSignRefusesAnOperationKeysListWithAKeyItDoesNotHold(t *testing.T) {
	staged := key(3)
	staged.Staged = true

	s := &Signer{Keys: []Key{key(1), key(2), staged}, Now: func() time.Time { return now }}

	listOf := func(keys ...Key) json.RawMessage {
		entries := make([]string, 0, len(keys))
		for _, k := range keys {
			entries = append(entries, fmt.Sprintf(`{"key_id":%d,"public_key":"%s"}`, k.ID, hex.EncodeToString(k.Private.Public().(ed25519.PublicKey))))
		}

		return json.RawMessage(`{"keys":[` + strings.Join(entries, ",") + `]}`)
	}

	req := request()
	req.Capability = "node.operation-keys.v1"

	req.Payload = listOf(key(2), staged)
	if _, _, refusal := s.Sign(req); refusal != nil {
		t.Fatalf("a list of the signer's own keys was refused: %v", refusal)
	}

	stranger := key(9)
	foreign := key(7)
	foreign.ID = 2

	for name, list := range map[string]json.RawMessage{
		"a key it does not hold":      listOf(key(2), stranger),
		"another key under a held ID": listOf(key(1), foreign),
	} {
		t.Run(name, func(t *testing.T) {
			req.Payload = list
			if _, _, refusal := s.Sign(req); refusal == nil || refusal.Code != "invalid_payload" {
				t.Fatalf("got %v, want invalid_payload", refusal)
			}
		})
	}
}

func TestSignRefuses(t *testing.T) {
	cases := map[string]struct {
		change func(*Request)
		code   string
	}{
		"other request":         {func(r *Request) { r.Request = RequestPublicKeys }, "malformed"},
		"upper-case node":       {func(r *Request) { r.NodeID = strings.ToUpper(nodeID) }, "invalid_node"},
		"no node":               {func(r *Request) { r.NodeID = "" }, "invalid_node"},
		"resource not a uuid":   {func(r *Request) { r.ResourceID = "../etc" }, "malformed"},
		"no deadline":           {func(r *Request) { r.Deadline = nil }, "malformed"},
		"deadline passed":       {func(r *Request) { passed := now; r.Deadline = &passed }, "deadline_passed"},
		"unknown capability":    {func(r *Request) { r.Capability = "web.evil.v1" }, "unknown_operation"},
		"unsupported operation": {func(r *Request) { r.Operation = protocol.OperationDelete }, "unknown_operation"},
		"bad payload":           {func(r *Request) { r.Payload = json.RawMessage(`{"action":"reboot","unit":"nginx"}`) }, "invalid_payload"},
		"unknown payload field": {func(r *Request) { r.Payload = json.RawMessage(`{"action":"restart","unit":"nginx","x":1}`) }, "invalid_payload"},
		"unit with newline":     {func(r *Request) { r.Payload = json.RawMessage(`{"action":"restart","unit":"nginx\n"}`) }, "invalid_payload"},
	}

	for name, tc := range cases {
		t.Run(name, func(t *testing.T) {
			req := request()
			tc.change(&req)

			_, _, refusal := testSigner().Sign(req)
			if refusal == nil || refusal.Code != tc.code {
				t.Fatalf("got %v, want %s", refusal, tc.code)
			}
		})
	}
}

func TestSignRefusesAnOversizedEnvelope(t *testing.T) {
	req := request()
	req.Capability = "files.manager.v1"
	req.Operation = protocol.OperationObserve
	req.Payload = json.RawMessage(`{"account_username":"alice","path":"` + strings.Repeat("a/", 500) + `"}`)

	if _, _, refusal := testSigner().Sign(req); refusal != nil && refusal.Code == "too_large" {
		t.Fatalf("a small file manager envelope was too large: %v", refusal)
	}
}

func TestSignNeverUsesAZeroOperationID(t *testing.T) {
	s := testSigner()
	s.Random = bytes.NewReader(make([]byte, 64))

	if _, _, refusal := s.Sign(request()); refusal == nil || refusal.Code != "internal" {
		t.Fatalf("got %v, want internal", refusal)
	}
}

// exchange sends raw to a server connection from uid and returns the answer, or nil when the
// server closed without one.
func exchange(t *testing.T, uid uint32, raw []byte) *Response {
	t.Helper()

	var lines []string

	server := &Server{
		Signer:    testSigner(),
		PanelUIDs: []uint32{panelUID},
		PeerUID:   func(net.Conn) (uint32, error) { return uid, nil },
		Log:       func(line string) { lines = append(lines, line) },
	}

	client, conn := net.Pipe()
	done := make(chan struct{})

	go func() {
		server.serveConn(conn)
		close(done)
	}()

	_ = client.SetDeadline(time.Now().Add(ConnectionTimeout + time.Second))

	go func() { _, _ = client.Write(raw) }()

	var header [4]byte
	if _, err := io.ReadFull(client, header[:]); err != nil {
		<-done

		return nil
	}

	body := make([]byte, binary.BigEndian.Uint32(header[:]))
	if _, err := io.ReadFull(client, body); err != nil {
		t.Fatalf("reading the answer: %v", err)
	}

	<-done

	for _, line := range lines {
		if strings.ContainsAny(line, "\n\r") || !strings.HasPrefix(line, "lesta-signer event=") {
			t.Fatalf("log line breaks the format: %q", line)
		}
	}

	var response Response
	if err := json.Unmarshal(body, &response); err != nil {
		t.Fatal(err)
	}

	return &response
}

func frame(body string) []byte {
	var header [4]byte
	binary.BigEndian.PutUint32(header[:], uint32(len(body)))

	return append(header[:], body...)
}

func requestJSON(t *testing.T, req Request) string {
	raw, err := json.Marshal(req)
	if err != nil {
		t.Fatal(err)
	}

	return string(raw)
}

func TestServerSignsForThePanel(t *testing.T) {
	response := exchange(t, panelUID, frame(requestJSON(t, request())))
	if response == nil || response.Error != "" || response.SignedOperation == nil {
		t.Fatalf("got %+v", response)
	}

	keys := exchange(t, panelUID, frame(`{"request":"public_keys"}`))
	if keys == nil || len(keys.Keys) != 2 || keys.Keys[0].KeyID != 1 {
		t.Fatalf("got %+v", keys)
	}
}

func TestServerRefusesOtherUsersWithoutAnAnswer(t *testing.T) {
	if response := exchange(t, 1000, frame(requestJSON(t, request()))); response != nil {
		t.Fatalf("answered a stranger: %+v", response)
	}
}

func TestServerRefusesRootASignature(t *testing.T) {
	response := exchange(t, 0, frame(requestJSON(t, request())))
	if response == nil || response.Error != "not_allowed" {
		t.Fatalf("got %+v", response)
	}
}

func TestServerRefusesBrokenFrames(t *testing.T) {
	signRequest := requestJSON(t, request())

	cases := map[string]struct {
		raw  []byte
		code string
	}{
		"empty frame":   {frame(""), "malformed"},
		"oversized":     {[]byte{0xff, 0xff, 0xff, 0xff}, "too_large"},
		"not json":      {frame("not json"), "malformed"},
		"unknown field": {frame(strings.Replace(signRequest, `{"request"`, `{"x":1,"request"`, 1)), "malformed"},
		"own issued_at": {frame(strings.Replace(signRequest, `{"request"`, `{"issued_at":"2026-11-28T10:00:00Z","request"`, 1)), "malformed"},
		"own operation": {frame(strings.Replace(signRequest, `{"request"`, `{"operation_id":"00112233445566778899aabbccddeeff","request"`, 1)), "malformed"},
		"own key":       {frame(strings.Replace(signRequest, `{"request"`, `{"key_id":1,"request"`, 1)), "malformed"},
		"two requests":  {frame(signRequest + signRequest), "malformed"},
		"unknown kind":  {frame(`{"request":"add_passkey"}`), "malformed"},
	}

	for name, tc := range cases {
		t.Run(name, func(t *testing.T) {
			response := exchange(t, panelUID, tc.raw)
			if response == nil || response.Error != tc.code {
				t.Fatalf("got %+v, want %s", response, tc.code)
			}
		})
	}
}

// A request that stops halfway holds its connection until the timeout and is closed unanswered.
func TestServerClosesAHalfFrameAtTheTimeout(t *testing.T) {
	started := time.Now()

	if response := exchange(t, panelUID, frame(requestJSON(t, request()))[:20]); response != nil {
		t.Fatalf("answered a half frame: %+v", response)
	}

	if waited := time.Since(started); waited < ConnectionTimeout-time.Second {
		t.Fatalf("closed after %s, before the timeout", waited)
	}
}

func TestCleanKeepsLogValuesOnOneField(t *testing.T) {
	if got := clean("a b\nc=d\x00e/f:g,h-i.j"); got != "a_b_c_d_e/f:g,h-i.j" {
		t.Fatalf("got %q", got)
	}

	if got := clean(""); got != "-" {
		t.Fatalf("got %q", got)
	}
}

// Scan F51: sixteen file manager frames of 9 MB were read and decoded at once under a 64 MB
// MemoryMax. A large frame is read only when no other large frame is held.
func TestServerHoldsOneLargeFrameAtATime(t *testing.T) {
	server := &Server{
		Signer:    testSigner(),
		PanelUIDs: []uint32{panelUID},
		PeerUID:   func(net.Conn) (uint32, error) { return panelUID, nil },
	}

	if !server.takeLargeSlot(time.Now().Add(time.Second)) {
		t.Fatal("the first large slot was not free")
	}

	client, conn := net.Pipe()
	done := make(chan struct{})

	go func() {
		server.serveConn(conn)
		close(done)
	}()

	_ = client.SetDeadline(time.Now().Add(ConnectionTimeout + time.Second))

	go func() { _, _ = client.Write(frame(strings.Repeat("x", LargeFrameBytes+1))) }()

	answered := make(chan struct{})

	go func() {
		var header [4]byte
		if _, err := io.ReadFull(client, header[:]); err == nil {
			close(answered)
		}
	}()

	select {
	case <-answered:
		t.Fatal("a large frame was read while another one held the slot")
	case <-time.After(300 * time.Millisecond):
	}

	server.releaseLargeSlot()

	select {
	case <-answered:
	case <-time.After(2 * time.Second):
		t.Fatal("the large frame was not answered once the slot was free")
	}

	_ = client.Close()
	<-done
}
