package signer

import (
	"bytes"
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"slices"
	"strings"
	"sync"
	"time"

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
)

// Server answers signing requests on a unix socket, one request per connection.
type Server struct {
	Signer *Signer
	// PanelUIDs are the users that may ask for signatures. Root is never one of them.
	PanelUIDs []uint32
	// PeerUID returns the user on the other end of a connection (peercred.UID in production).
	PeerUID func(net.Conn) (uint32, error)
	// Log receives one line per event.
	Log func(line string)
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

	_ = conn.SetDeadline(time.Now().Add(ConnectionTimeout))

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

	body, code := readFrame(conn)
	if code == "timeout" {
		s.log(fmt.Sprintf("lesta-signer event=sign_refused reason=timeout why=the_request_did_not_arrive_in_time peer_uid=%d", uid))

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

	// Root may only manage the passkeys that confirm destructive operations, which do not exist
	// yet: it gets nothing here.
	if !panel {
		return s.refused(&Refusal{Code: "not_allowed", Reason: "root may not ask for signatures"}, uid)
	}

	switch req.Request {
	case RequestPublicKeys:
		return Response{Keys: s.Signer.PublicKeys()}
	case RequestSignOperation:
		signed, op, refusal := s.Signer.Sign(req)
		if refusal != nil {
			return s.refused(refusal, uid)
		}

		s.log(fmt.Sprintf("lesta-signer event=operation_signed operation_id=%s node_id=%s capability=%s operation=%s key_id=%d issued_at=%d expires_at=%d confirmed=not_needed confirmed_by=- peer_uid=%d",
			op.OperationID, op.NodeID, clean(op.Capability), clean(string(op.Operation)), op.KeyID, op.IssuedAt.UnixMilli(), op.ExpiresAt.UnixMilli(), uid))

		return Response{SignedOperation: &signed, ExpiresAt: op.ExpiresAt, OperationID: op.OperationID}
	default:
		return s.refused(&Refusal{Code: "malformed", Reason: "unknown request type"}, uid)
	}
}

func (s *Server) refused(refusal *Refusal, uid uint32) Response {
	s.log(fmt.Sprintf("lesta-signer event=sign_refused reason=%s why=%s peer_uid=%d", clean(refusal.Code), clean(refusal.Reason), uid))

	return Response{Error: refusal.Code, Message: refusal.Reason}
}

// readFrame reads a u32 big-endian length and that many bytes. A length of zero or above
// MaxFrameBytes is answered without reading the body; a request that does not arrive within the
// connection's deadline is "timeout", closed without an answer.
func readFrame(r io.Reader) ([]byte, string) {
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
