// Package applier is the seam between the unprivileged daemon and the root process that applies
// node configuration. The daemon talks to the control plane and decides nothing about the machine;
// the applier, running as root, is the only process that renders configuration, writes the
// directories root services load, validates it and reloads those services.
//
// The two sides speak over a unix socket. Remote implements protocol.Capability by forwarding an
// OperationEnvelope; Server hosts real capabilities behind the same interface. Because the
// interface is the existing one, a capability moves behind the applier without changing, and the
// shared contract suite runs against Remote unchanged.
//
// The server trusts nothing it is sent beyond what the capabilities' own payload validators allow:
// it only serves the capabilities it hosts, only to the users it was told to accept (checked
// from the socket's kernel-reported peer credentials, not anything in the message), and bounds
// the size and time of every request. An operation from anyone but root must be signed by the
// operation signer for this node (Verifier); root, which the installers' self-tests run as and
// which could change the node anyway, may also send an unsigned one.
package applier

import (
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"slices"
	"sync"
	"time"

	"github.com/mikho/LESta/agent/internal/peercred"
	"github.com/mikho/LESta/agent/internal/protocol"
)

const (
	// MaxMessageBytes bounds one request or response. A file read through the file manager can
	// come back as 25 MB of base64-encoded content, so the bound is well above that; the only peers
	// are root and the daemon's own user.
	MaxMessageBytes = 48 << 20
	// DefaultOperationTimeout bounds one operation on the server when the client sets no earlier deadline.
	DefaultOperationTimeout = 10 * time.Minute
	// idleReadTimeout bounds how long the server waits for a client to send its request.
	idleReadTimeout = 30 * time.Second
)

// request and response are the two messages of the protocol: one of each per connection. A
// request carries either a signed operation or, from root only, an unsigned one.
type request struct {
	Operation *protocol.OperationEnvelope `json:"operation,omitempty"`
	Signed    *protocol.SignedOperation   `json:"signed,omitempty"`
}

type response struct {
	Result *protocol.ResultEnvelope `json:"result,omitempty"`
	Error  string                   `json:"error,omitempty"`
}

// writeFrame writes v as a 4-byte big-endian length and its JSON.
func writeFrame(w io.Writer, v any) error {
	body, err := json.Marshal(v)
	if err != nil {
		return err
	}

	if len(body) > MaxMessageBytes {
		return fmt.Errorf("message of %d bytes exceeds the %d byte limit", len(body), MaxMessageBytes)
	}

	header := make([]byte, 4)
	binary.BigEndian.PutUint32(header, uint32(len(body)))

	if _, err := w.Write(append(header, body...)); err != nil {
		return err
	}

	return nil
}

// readFrame reads one frame into v, refusing anything larger than MaxMessageBytes before reading it.
func readFrame(r io.Reader, v any) error {
	header := make([]byte, 4)
	if _, err := io.ReadFull(r, header); err != nil {
		return err
	}

	size := binary.BigEndian.Uint32(header)
	if size == 0 || size > MaxMessageBytes {
		return fmt.Errorf("message size %d is outside 1..%d", size, MaxMessageBytes)
	}

	body := make([]byte, size)
	if _, err := io.ReadFull(r, body); err != nil {
		return err
	}

	dec := json.NewDecoder(bytesReader(body))
	dec.DisallowUnknownFields()

	return dec.Decode(v)
}

// Handler applies one operation. The server calls it only for capabilities it hosts.
type Handler func(ctx context.Context, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error)

// Server serves operations from a listener to the allowed users.
type Server struct {
	// Handler applies an operation for a hosted capability.
	Handler Handler
	// Hosted is the set of capability names this server will apply; anything else is refused
	// before Handler is reached.
	Hosted map[string]bool
	// AllowedUIDs are the users whose connections are served, by the kernel-reported peer
	// credentials of the socket. Root is always served. A nil AllowedUIDs on a platform without
	// peer credentials serves nobody except through TrustAnyPeer (tests).
	AllowedUIDs []uint32
	// TrustAnyPeer skips the peer check and treats every peer as root. Tests only.
	TrustAnyPeer bool
	// PeerUID overrides how the peer's user is read (peercred.UID). Tests only.
	PeerUID func(net.Conn) (uint32, error)
	// Verifier checks signed operations; without one, every signed operation is refused.
	Verifier *Verifier
	// OperationTimeout bounds one operation; zero means DefaultOperationTimeout.
	OperationTimeout time.Duration
	// Logf receives one line per refused or failed connection; nil discards.
	Logf func(format string, args ...any)
}

func (s *Server) logf(format string, args ...any) {
	if s.Logf != nil {
		s.Logf(format, args...)
	}
}

// Serve accepts connections until ctx is cancelled or the listener fails. Each connection carries
// one request and is closed after its response.
func (s *Server) Serve(ctx context.Context, l net.Listener) error {
	go func() {
		<-ctx.Done()
		_ = l.Close()
	}()

	var wg sync.WaitGroup

	defer wg.Wait()

	for {
		conn, err := l.Accept()
		if err != nil {
			if ctx.Err() != nil {
				return nil
			}

			return err
		}

		wg.Add(1)

		go func() {
			defer wg.Done()

			s.serveConn(ctx, conn)
		}()
	}
}

func (s *Server) serveConn(ctx context.Context, conn net.Conn) {
	defer func() { _ = conn.Close() }()

	uid, err := s.peerUID(conn)
	if err != nil {
		s.logf("applier: refused a connection: %v", err)

		return
	}

	_ = conn.SetReadDeadline(time.Now().Add(idleReadTimeout))

	var req request
	if err := readFrame(conn, &req); err != nil {
		s.logf("applier: unreadable request: %v", err)
		_ = writeFrame(conn, response{Error: "the request could not be read"})

		return
	}

	_ = conn.SetReadDeadline(time.Time{})

	op, refusal := s.operation(req, uid)
	if refusal != "" {
		s.logf("applier: refused an operation from user %d: %s", uid, refusal)
		_ = writeFrame(conn, response{Error: refusal})

		return
	}

	timeout := s.OperationTimeout
	if timeout <= 0 {
		timeout = DefaultOperationTimeout
	}

	opCtx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()

	result, err := s.safeHandle(opCtx, op)
	if err != nil {
		s.logf("applier: %s %s failed: %v", op.Capability, op.Operation, err)
		_ = writeFrame(conn, response{Error: err.Error()})

		return
	}

	if err := writeFrame(conn, response{Result: &result}); err != nil {
		s.logf("applier: writing the result failed: %v", err)
	}
}

// peerUID returns the connecting user if it may connect at all: root or one of AllowedUIDs.
func (s *Server) peerUID(conn net.Conn) (uint32, error) {
	if s.TrustAnyPeer {
		return 0, nil
	}

	read := s.PeerUID
	if read == nil {
		read = peercred.UID
	}

	uid, err := read(conn)
	if err != nil {
		return 0, err
	}

	if uid == 0 || slices.Contains(s.AllowedUIDs, uid) {
		return uid, nil
	}

	return 0, fmt.Errorf("user %d is not allowed", uid)
}

// operation returns the operation a request carries, or why it is refused.
func (s *Server) operation(req request, uid uint32) (protocol.OperationEnvelope, string) {
	switch {
	case req.Signed != nil && req.Operation == nil:
		if s.Verifier == nil {
			return protocol.OperationEnvelope{}, "signed operation refused: unknown_key: this applier checks no signatures"
		}

		op, verr := s.Verifier.Verify(*req.Signed, s.Hosted)
		if verr != nil {
			return protocol.OperationEnvelope{}, "signed operation refused: " + verr.Error()
		}

		return op, ""
	case req.Operation != nil && req.Signed == nil:
		if uid != 0 {
			return protocol.OperationEnvelope{}, "unsigned operations are accepted from root only"
		}

		if !s.Hosted[req.Operation.Capability] {
			return protocol.OperationEnvelope{}, fmt.Sprintf("capability %q is not applied by the applier", req.Operation.Capability)
		}

		// key_id names the key a signature was verified with; an unsigned operation has none,
		// whatever it says.
		op := *req.Operation
		op.KeyID = 0

		return op, ""
	default:
		return protocol.OperationEnvelope{}, "a request carries exactly one of operation and signed"
	}
}

// safeHandle turns a panic in a capability into an error instead of ending the applier.
func (s *Server) safeHandle(ctx context.Context, op protocol.OperationEnvelope) (result protocol.ResultEnvelope, err error) {
	defer func() {
		if r := recover(); r != nil {
			err = fmt.Errorf("the capability panicked: %v", r)
		}
	}()

	return s.Handler(ctx, op)
}

// Remote is a protocol.Capability that applies operations through an applier's socket.
type Remote struct {
	// SocketPath is the applier's unix socket.
	SocketPath string
	// Timeout bounds a call whose context has no deadline of its own; zero means
	// DefaultOperationTimeout plus a minute. It must be longer than the server's.
	Timeout time.Duration
}

// Apply sends op to the applier and returns its result. An error means no verdict was reached: the
// applier could not be reached, refused the request, or failed without producing a result.
func (r Remote) Apply(ctx context.Context, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
	var dialer net.Dialer

	conn, err := dialer.DialContext(ctx, "unix", r.SocketPath)
	if err != nil {
		return protocol.ResultEnvelope{}, fmt.Errorf("the applier could not be reached: %w", err)
	}

	defer func() { _ = conn.Close() }()

	return r.call(ctx, conn, request{Operation: &op})
}

// ApplySigned sends a signed operation to the applier and returns its result, the same way Apply
// does for an unsigned one.
func (r Remote) ApplySigned(ctx context.Context, signed protocol.SignedOperation) (protocol.ResultEnvelope, error) {
	var dialer net.Dialer

	conn, err := dialer.DialContext(ctx, "unix", r.SocketPath)
	if err != nil {
		return protocol.ResultEnvelope{}, fmt.Errorf("the applier could not be reached: %w", err)
	}

	defer func() { _ = conn.Close() }()

	return r.call(ctx, conn, request{Signed: &signed})
}

func (r Remote) call(ctx context.Context, conn net.Conn, req request) (protocol.ResultEnvelope, error) {
	deadline, ok := ctx.Deadline()
	if !ok {
		timeout := r.Timeout
		if timeout <= 0 {
			timeout = DefaultOperationTimeout + time.Minute
		}

		deadline = time.Now().Add(timeout)
	}

	_ = conn.SetDeadline(deadline)

	// Closing the connection is how a cancelled context stops a read in flight.
	stop := context.AfterFunc(ctx, func() { _ = conn.Close() })
	defer stop()

	if err := writeFrame(conn, req); err != nil {
		return protocol.ResultEnvelope{}, fmt.Errorf("sending the operation to the applier: %w", err)
	}

	var resp response
	if err := readFrame(conn, &resp); err != nil {
		if ctx.Err() != nil {
			return protocol.ResultEnvelope{}, ctx.Err()
		}

		return protocol.ResultEnvelope{}, fmt.Errorf("reading the applier's answer: %w", err)
	}

	if resp.Error != "" {
		return protocol.ResultEnvelope{}, errors.New(resp.Error)
	}

	if resp.Result == nil {
		return protocol.ResultEnvelope{}, errors.New("the applier answered with neither a result nor an error")
	}

	return *resp.Result, nil
}
