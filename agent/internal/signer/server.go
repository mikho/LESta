package signer

import (
	"bytes"
	"context"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/mikho/LESta/agent/internal/catalog"
	"github.com/mikho/LESta/agent/internal/protocol"
)

const (
	// MaxFrameBytes bounds one request or response: a file manager upload (4 MB of content, base64
	// encoded) with room for the rest of the request.
	MaxFrameBytes = protocol.MaxSignedFileOperationBytes + 1<<20
	// ConnectionTimeout bounds one connection, from accept to the last byte of the answer.
	ConnectionTimeout = 5 * time.Second
	// MaxConnections is how many connections are served at once; more wait in the backlog.
	MaxConnections = 16
	// LargeFrameBytes is the size above which a frame is large: only a file manager upload is.
	// One large frame is held at a time, read only once the one before it is answered, so the
	// copies a multi-megabyte request makes stay well inside the unit's MemoryMax (scan F51).
	LargeFrameBytes = 256 << 10
	// MaxLargeFrames is how many large frames are held at once.
	MaxLargeFrames = 1
)

// Server answers signing requests on a unix socket, one request per connection.
type Server struct {
	Signer *Signer
	// PanelUIDs are the users that may ask for signatures. Root is never one of them.
	PanelUIDs []uint32
	// PeerUID returns the user on the other end of a connection (peercred.UID in production).
	PeerUID func(net.Conn) (uint32, error)
	// Confirm checks the passkey confirmations destructive operations need. Without it every such
	// operation is refused.
	Confirm *Confirmer
	// Log receives one line per event.
	Log func(line string)

	largeOnce  sync.Once
	largeSlots chan struct{}
}

// takeLargeSlot waits until a large frame may be read, or until deadline; it reports whether it
// got the slot.
func (s *Server) takeLargeSlot(deadline time.Time) bool {
	s.largeOnce.Do(func() { s.largeSlots = make(chan struct{}, MaxLargeFrames) })

	timer := time.NewTimer(time.Until(deadline))
	defer timer.Stop()

	select {
	case s.largeSlots <- struct{}{}:
		return true
	case <-timer.C:
		return false
	}
}

func (s *Server) releaseLargeSlot() {
	<-s.largeSlots
}

func (s *Server) log(line string) {
	if s.Log != nil {
		s.Log(line)
	}
}

// Serve accepts connections until ctx ends or the listener fails.
func (s *Server) Serve(ctx context.Context, l net.Listener) error {
	go func() {
		<-ctx.Done()
		_ = l.Close()
	}()

	slots := make(chan struct{}, MaxConnections)

	var wg sync.WaitGroup

	defer wg.Wait()

	for {
		select {
		case slots <- struct{}{}:
		case <-ctx.Done():
			return nil
		}

		conn, err := l.Accept()
		if err != nil {
			<-slots

			if ctx.Err() != nil {
				return nil
			}

			return err
		}

		wg.Add(1)

		go func() {
			defer wg.Done()
			defer func() { <-slots }()

			s.serveConn(conn)
		}()
	}
}

func (s *Server) serveConn(conn net.Conn) {
	defer func() { _ = conn.Close() }()

	deadline := time.Now().Add(ConnectionTimeout)
	_ = conn.SetDeadline(deadline)

	uid, err := s.PeerUID(conn)
	if err != nil {
		s.log("lesta-signer event=peer_refused uid=unknown why=" + clean(err.Error()))

		return
	}

	panel := uid != 0 && slices.Contains(s.PanelUIDs, uid)
	if !panel && uid != 0 {
		s.log(fmt.Sprintf("lesta-signer event=peer_refused uid=%d", uid))

		return
	}

	release := func() {}
	defer func() { release() }()

	body, code := readFrame(conn, func(size uint32) bool {
		if size <= LargeFrameBytes {
			return true
		}

		if !s.takeLargeSlot(deadline) {
			return false
		}

		release = s.releaseLargeSlot

		return true
	})
	if code == "timeout" {
		s.log(fmt.Sprintf("lesta-signer event=sign_refused reason=timeout why=the_request_did_not_arrive_in_time peer_uid=%d", uid))

		return
	}

	// Closed unanswered, like a timeout: the panel takes the signer as unreachable and asks again.
	if code == "busy" {
		s.log(fmt.Sprintf("lesta-signer event=sign_refused reason=busy why=another_large_request_held_the_slot_until_the_timeout peer_uid=%d", uid))

		return
	}

	if code != "" {
		s.log(fmt.Sprintf("lesta-signer event=sign_refused reason=%s why=unreadable_frame peer_uid=%d", code, uid))
		writeFrame(conn, Response{Error: code, Message: "the request frame is " + strings.ReplaceAll(code, "_", " ")})

		return
	}

	writeFrame(conn, s.answer(body, uid, panel))
}

// answer decodes and answers one request.
func (s *Server) answer(body []byte, uid uint32, panel bool) Response {
	var req Request

	dec := json.NewDecoder(bytes.NewReader(body))
	dec.DisallowUnknownFields()

	if err := dec.Decode(&req); err != nil || dec.More() {
		return s.refused(&Refusal{Code: "malformed", Reason: "the request does not decode"}, uid)
	}

	// Root may only manage the passkeys that confirm destructive operations: it can read the signing
	// key anyway, so this gives it nothing new.
	if !panel {
		switch req.Request {
		case RequestPasskeys, RequestPasskeyAdd, RequestPasskeyRemove:
		default:
			return s.refused(&Refusal{Code: "not_allowed", Reason: "root may only manage passkeys"}, uid)
		}
	}

	switch req.Request {
	case RequestPublicKeys:
		return Response{Keys: s.Signer.PublicKeys()}
	case RequestSignOperation:
		return s.signOperation(req, uid)
	case RequestChallenge:
		return s.challenge(req, uid)
	case RequestPasskeys:
		if s.Confirm == nil {
			return Response{Passkeys: []PasskeyInfo{}}
		}

		return Response{Passkeys: passkeyInfos(s.Confirm.Passkeys.List())}
	case RequestPasskeyAdd, RequestPasskeyRemove:
		return s.changePasskeys(req, uid, panel)
	default:
		return s.refused(&Refusal{Code: "malformed", Reason: "unknown request type"}, uid)
	}
}

func (s *Server) signOperation(req Request, uid uint32) Response {
	confirmedBy := "-"
	confirmed := "not_needed"

	if refusal := Check(req); refusal != nil {
		return s.refused(refusal, uid)
	}

	if catalog.NeedsConfirmation(req.Capability, req.Operation, req.Payload) {
		passkey, refusal := s.confirm(req, uid)
		if refusal != nil {
			return s.refused(refusal, uid)
		}

		confirmed, confirmedBy = "passkey", passkey.Name()
	} else if req.Assertion != nil {
		return s.refused(&Refusal{Code: "not_needed", Reason: "this operation needs no confirmation"}, uid)
	}

	req.Assertion = nil

	signed, op, refusal := s.Signer.Sign(req)
	if refusal != nil {
		return s.refused(refusal, uid)
	}

	s.log(fmt.Sprintf("lesta-signer event=operation_signed operation_id=%s node_id=%s capability=%s operation=%s key_id=%d issued_at=%d expires_at=%d confirmed=%s confirmed_by=%s peer_uid=%d",
		op.OperationID, op.NodeID, clean(op.Capability), clean(string(op.Operation)), op.KeyID, op.IssuedAt.UnixMilli(), op.ExpiresAt.UnixMilli(), confirmed, confirmedBy, uid))

	response := Response{SignedOperation: &signed, ExpiresAt: op.ExpiresAt, OperationID: op.OperationID}
	if confirmed == "passkey" {
		response.ConfirmedBy = confirmedBy
	}

	return response
}

// confirm checks the assertion req carries against the challenge issued for req.
func (s *Server) confirm(req Request, uid uint32) (Passkey, *Refusal) {
	if s.Confirm == nil {
		return Passkey{}, &Refusal{Code: "confirmation_unavailable", Reason: "the signer has no origin to check passkeys against"}
	}

	if req.Assertion == nil {
		return Passkey{}, &Refusal{Code: "confirmation_required", Reason: "this operation needs a passkey's confirmation"}
	}

	digest, err := ActionDigest(req)
	if err != nil {
		return Passkey{}, refuse("malformed", "%v", err)
	}

	passkey, refusal := s.Confirm.Verify(digest, *req.Assertion)
	if refusal != nil {
		s.log(fmt.Sprintf("lesta-signer event=confirmation_refused why=%s peer_uid=%d", clean(refusal.Reason), uid))

		return Passkey{}, &Refusal{Code: refusal.Code, Reason: "the passkey confirmation is not valid"}
	}

	return passkey, nil
}

// challenge issues a challenge for the action req names, after checking it the way it will be
// checked when it comes back.
func (s *Server) challenge(req Request, uid uint32) Response {
	if s.Confirm == nil {
		return s.refused(&Refusal{Code: "confirmation_unavailable", Reason: "the signer has no origin to check passkeys against"}, uid)
	}

	action := req.Action
	if action == nil || req.NodeID != "" || req.Capability != "" || req.Passkey != nil || req.CredentialName != "" || req.Assertion != nil || action.Action != nil || action.Assertion != nil {
		return s.refused(&Refusal{Code: "malformed", Reason: "a challenge request carries only its action"}, uid)
	}

	switch action.Request {
	case RequestSignOperation:
		if refusal := Check(*action); refusal != nil {
			return s.refused(refusal, uid)
		}

		if refusal := s.Signer.CheckHeldKeys(*action); refusal != nil {
			return s.refused(refusal, uid)
		}

		if !catalog.NeedsConfirmation(action.Capability, action.Operation, action.Payload) {
			return s.refused(&Refusal{Code: "not_needed", Reason: "this operation needs no confirmation"}, uid)
		}
	case RequestPasskeyAdd, RequestPasskeyRemove:
		if refusal := s.checkPasskeyChange(*action); refusal != nil {
			return s.refused(refusal, uid)
		}
	default:
		return s.refused(&Refusal{Code: "malformed", Reason: "a challenge is for sign_operation, passkey_add or passkey_remove"}, uid)
	}

	digest, err := ActionDigest(*action)
	if err != nil {
		return s.refused(refuse("malformed", "%v", err), uid)
	}

	challenge, expiresAt, refusal := s.Confirm.Issue(digest)
	if refusal != nil {
		return s.refused(refusal, uid)
	}

	s.log(fmt.Sprintf("lesta-signer event=challenge_issued action=%s expires_at=%d peer_uid=%d", clean(actionName(*action)), expiresAt.UnixMilli(), uid))

	return Response{Challenge: challenge, ExpiresAt: &expiresAt, RelyingPartyID: s.Confirm.relyingPartyID()}
}

func actionName(action Request) string {
	if action.Request == RequestSignOperation {
		return action.Capability + "/" + string(action.Operation)
	}

	return action.Request
}

// checkPasskeyChange checks a passkey_add or passkey_remove before anything is confirmed or changed.
func (s *Server) checkPasskeyChange(req Request) *Refusal {
	if req.NodeID != "" || req.Capability != "" || req.Payload != nil || req.Action != nil {
		return refuse("malformed", "a passkey change names only the passkey")
	}

	switch req.Request {
	case RequestPasskeyAdd:
		if req.Passkey == nil || req.CredentialName != "" {
			return refuse("malformed", "passkey_add carries the passkey")
		}

		if err := req.Passkey.Validate(); err != nil {
			return refuse("invalid_passkey", "%v", err)
		}

		id, _ := hex.DecodeString(req.Passkey.CredentialID)
		if _, listed := s.Confirm.Passkeys.Lookup(id); listed {
			return refuse("invalid_passkey", "the passkey is already on the list")
		}

		if len(s.Confirm.Passkeys.List()) >= MaxPasskeys {
			return refuse("invalid_passkey", "the list already holds %d passkeys", MaxPasskeys)
		}
	case RequestPasskeyRemove:
		if req.Passkey != nil || !credentialName(req.CredentialName) {
			return refuse("malformed", "passkey_remove names the passkey by its 32-character name")
		}

		if !slices.ContainsFunc(s.Confirm.Passkeys.List(), func(p Passkey) bool { return p.Name() == req.CredentialName }) {
			return refuse("unknown_passkey", "no passkey on the list has that name")
		}
	}

	return nil
}

// changePasskeys adds or removes a passkey: for root without an assertion, for the panel with the
// assertion of a passkey already on the list (so a new passkey never vouches for itself).
func (s *Server) changePasskeys(req Request, uid uint32, panel bool) Response {
	if s.Confirm == nil {
		return s.refused(&Refusal{Code: "confirmation_unavailable", Reason: "the signer has no origin to check passkeys against"}, uid)
	}

	if refusal := s.checkPasskeyChange(req); refusal != nil {
		return s.refused(refusal, uid)
	}

	by, confirmedBy := "admin", "-"

	if panel {
		passkey, refusal := s.confirm(req, uid)
		if refusal != nil {
			return s.refused(refusal, uid)
		}

		by, confirmedBy = "passkey", passkey.Name()
	} else if req.Assertion != nil {
		return s.refused(&Refusal{Code: "malformed", Reason: "root changes passkeys without an assertion"}, uid)
	}

	if req.Request == RequestPasskeyAdd {
		passkey := *req.Passkey
		passkey.SignCount = 0
		passkey.AddedAt = time.Now().UTC().Truncate(time.Second)

		if err := s.Confirm.Passkeys.Add(passkey); err != nil {
			return s.refused(refuse("invalid_passkey", "%v", err), uid)
		}

		s.log(fmt.Sprintf("lesta-signer event=passkey_added credential=%s by=%s confirmed_by=%s passkeys=%d peer_uid=%d", passkey.Name(), by, confirmedBy, len(s.Confirm.Passkeys.List()), uid))
	} else {
		if _, err := s.Confirm.Passkeys.Remove(req.CredentialName); err != nil {
			return s.refused(refuse("unknown_passkey", "%v", err), uid)
		}

		s.log(fmt.Sprintf("lesta-signer event=passkey_removed credential=%s by=%s confirmed_by=%s passkeys=%d peer_uid=%d", req.CredentialName, by, confirmedBy, len(s.Confirm.Passkeys.List()), uid))
	}

	response := Response{Passkeys: passkeyInfos(s.Confirm.Passkeys.List())}
	if panel {
		response.ConfirmedBy = confirmedBy
	}

	return response
}

func (s *Server) refused(refusal *Refusal, uid uint32) Response {
	s.log(fmt.Sprintf("lesta-signer event=sign_refused reason=%s why=%s peer_uid=%d", clean(refusal.Code), clean(refusal.Reason), uid))

	return Response{Error: refusal.Code, Message: refusal.Reason}
}

// readFrame reads a u32 big-endian length and that many bytes. A length of zero or above
// MaxFrameBytes is answered without reading the body; a request that does not arrive within the
// connection's deadline is "timeout", closed without an answer. admit is asked before the body is
// allocated; when it says no the frame is "busy".
func readFrame(r io.Reader, admit func(size uint32) bool) ([]byte, string) {
	var header [4]byte
	if _, err := io.ReadFull(r, header[:]); err != nil {
		return nil, readFailure(err)
	}

	size := binary.BigEndian.Uint32(header[:])
	if size == 0 {
		return nil, "malformed"
	}

	if size > MaxFrameBytes {
		return nil, "too_large"
	}

	if !admit(size) {
		return nil, "busy"
	}

	body := make([]byte, size)
	if _, err := io.ReadFull(r, body); err != nil {
		return nil, readFailure(err)
	}

	return body, ""
}

func readFailure(err error) string {
	var netErr net.Error
	if errors.As(err, &netErr) && netErr.Timeout() {
		return "timeout"
	}

	return "malformed"
}

func writeFrame(w io.Writer, response Response) {
	body, err := json.Marshal(response)
	if err != nil {
		return
	}

	var header [4]byte
	binary.BigEndian.PutUint32(header[:], uint32(len(body)))

	_, _ = w.Write(append(header[:], body...))
}

// clean keeps a logged value on one line and one field: anything outside [A-Za-z0-9._:/,-]
// becomes an underscore, and it is cut at 200 bytes.
func clean(value string) string {
	var out strings.Builder

	for _, r := range value {
		if out.Len() >= 200 {
			break
		}

		switch {
		case r >= 'A' && r <= 'Z', r >= 'a' && r <= 'z', r >= '0' && r <= '9', strings.ContainsRune("._:/,-", r):
			out.WriteRune(r)
		default:
			out.WriteByte('_')
		}
	}

	if out.Len() == 0 {
		return "-"
	}

	return out.String()
}

// Call sends req to the signer at socketPath and returns its answer.
func Call(socketPath string, req Request) (Response, error) {
	conn, err := net.DialTimeout("unix", socketPath, ConnectionTimeout)
	if err != nil {
		return Response{}, err
	}

	defer func() { _ = conn.Close() }()

	_ = conn.SetDeadline(time.Now().Add(ConnectionTimeout))

	body, err := json.Marshal(req)
	if err != nil {
		return Response{}, err
	}

	var header [4]byte
	binary.BigEndian.PutUint32(header[:], uint32(len(body)))

	if _, err := conn.Write(append(header[:], body...)); err != nil {
		return Response{}, err
	}

	answer, code := readFrame(conn, func(uint32) bool { return true })
	if code != "" {
		return Response{}, fmt.Errorf("the signer's answer is %s", strings.ReplaceAll(code, "_", " "))
	}

	var response Response
	if err := json.Unmarshal(answer, &response); err != nil {
		return Response{}, err
	}

	return response, nil
}
