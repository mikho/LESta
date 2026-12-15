// Package servicehelper is the one way a sandboxed applier reaches systemd: it asks a small root
// service to reload, restart, start, stop or look at one unit from a fixed list.
//
// The sandboxed applier units cannot reach the system bus or systemd's own socket (see
// .install/lib/applier.sh): root there could otherwise ask systemd to start a unit with no
// sandbox at all, and the sandbox would stop accidents but no attacker (audit 2026-12, H-04).
// What the capabilities still need of systemd is narrow, and it is all here: an action from
// Actions on a unit Allowed says it may have. A compromised applier can at most reload or
// restart the services the panel can restart anyway.
//
// The helper (lesta-service-helper.service, "lesta-agent service-helper") listens on a unix
// socket and serves root only. A request is one JSON line, the answer one JSON line.
package servicehelper

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"os"
	"os/exec"
	"regexp"
	"strings"
	"sync"
	"syscall"
	"time"
)

// SocketPath is where the helper listens in production.
const SocketPath = "/run/lesta/service-helper.sock"

// ActionTimeout bounds one systemctl run. A restart of the tenant database is the slowest.
const ActionTimeout = 120 * time.Second

// maxLine bounds a request and an answer.
const maxLine = 64 << 10

// Request is what a client sends.
type Request struct {
	Action string `json:"action"`
	Unit   string `json:"unit"`
}

// Response is what the helper answers: systemctl's exit code and what it printed, or why the
// request was refused (Code is then 126).
type Response struct {
	Code   int    `json:"code"`
	Output string `json:"output"`
	Error  string `json:"error,omitempty"`
}

// control is what the panel may do to a customer-facing service (node.service-control.v1).
var control = []string{"start", "stop", "restart", "reload", "is-active", "state"}

// fixed lists the units by name and what may be done to each. ssh is reloaded when an account's
// SFTP configuration changes and is never stopped from here.
var fixed = map[string][]string{
	"nginx":          control,
	"apache2":        control,
	"named":          control,
	"mariadb@tenant": control,
	"cron":           control,
	"exim4":          control,
	"dovecot":        control,
	"ssh":            {"reload", "is-active", "state"},
}

// phpUnit is a PHP version's FastCGI manager, whichever versions the node has.
var phpUnit = regexp.MustCompile(`^php[0-9]{1,2}\.[0-9]{1,2}-fpm$`)

// Allowed reports whether action may be run on unit. A ".service" suffix is the same unit.
func Allowed(action, unit string) bool {
	unit = strings.TrimSuffix(unit, ".service")

	actions, ok := fixed[unit]
	if !ok && phpUnit.MatchString(unit) {
		actions, ok = control, true
	}

	if !ok {
		return false
	}

	for _, allowed := range actions {
		if allowed == action {
			return true
		}
	}

	return false
}

// arguments is the systemctl command line of an allowed request. "state" is what
// node.service-control.v1 reports after an action.
func arguments(action, unit string) []string {
	if action == "state" {
		return []string{"show", "--property=ActiveState", "--value", "--", unit}
	}

	return []string{action, "--", unit}
}

// Server is the helper.
type Server struct {
	// Systemctl is the binary run; empty means /usr/bin/systemctl.
	Systemctl string
	// PeerUID returns the user that connected; a peer other than root is refused. Nil refuses
	// everyone, so a server built without it serves nobody.
	PeerUID func(net.Conn) (uint32, error)
	// Logf logs a refusal or a failure; nil is silent.
	Logf func(format string, args ...any)
}

// Serve answers requests on l until ctx is done.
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
			defer func() { _ = conn.Close() }()

			s.serve(ctx, conn)
		}()
	}
}

func (s *Server) serve(ctx context.Context, conn net.Conn) {
	answer := func(r Response) {
		raw, _ := json.Marshal(r)
		_, _ = conn.Write(append(raw, '\n'))
	}

	if s.PeerUID == nil {
		answer(Response{Code: 126, Error: "this helper serves nobody"})

		return
	}

	if uid, err := s.PeerUID(conn); err != nil || uid != 0 {
		s.logf("service-helper: refused a connection (user %d, %v)", uid, err)
		answer(Response{Code: 126, Error: "only root is served"})

		return
	}

	_ = conn.SetReadDeadline(time.Now().Add(10 * time.Second))

	line, err := bufio.NewReaderSize(conn, maxLine).ReadSlice('\n')
	if err != nil {
		answer(Response{Code: 126, Error: "the request could not be read"})

		return
	}

	var req Request
	if err := json.Unmarshal(line, &req); err != nil {
		answer(Response{Code: 126, Error: "the request is not JSON"})

		return
	}

	if !Allowed(req.Action, req.Unit) {
		s.logf("service-helper: refused %q on %q", req.Action, req.Unit)
		answer(Response{Code: 126, Error: fmt.Sprintf("%s on %s is not allowed", req.Action, req.Unit)})

		return
	}

	binary := s.Systemctl
	if binary == "" {
		binary = "/usr/bin/systemctl"
	}

	runCtx, cancel := context.WithTimeout(ctx, ActionTimeout)
	defer cancel()

	out, err := exec.CommandContext(runCtx, binary, arguments(req.Action, req.Unit)...).CombinedOutput() //nolint:gosec // allow-listed action and unit

	code := 0

	var exit *exec.ExitError

	switch {
	case errors.As(err, &exit):
		code = exit.ExitCode()
	case err != nil:
		code = 127
		out = append(out, []byte(err.Error())...)
	}

	if len(out) > maxLine/2 {
		out = out[:maxLine/2]
	}

	answer(Response{Code: code, Output: string(out)})
}

func (s *Server) logf(format string, args ...any) {
	if s.Logf != nil {
		s.Logf(format, args...)
	}
}

// ErrNoHelper means nothing listens on the socket: a node whose installer has not set the
// helper up yet.
var ErrNoHelper = errors.New("the service helper is not running")

// Ask sends one request to the helper on socketPath and returns its answer.
func Ask(ctx context.Context, socketPath string, req Request) (Response, error) {
	var d net.Dialer

	conn, err := d.DialContext(ctx, "unix", socketPath)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) || errors.Is(err, syscall.ECONNREFUSED) {
			return Response{}, ErrNoHelper
		}

		return Response{}, err
	}
	defer func() { _ = conn.Close() }()

	deadline, ok := ctx.Deadline()
	if !ok {
		deadline = time.Now().Add(ActionTimeout + 15*time.Second)
	}

	_ = conn.SetDeadline(deadline)

	raw, err := json.Marshal(req)
	if err != nil {
		return Response{}, err
	}

	// A helper that refuses the caller answers and hangs up without reading, so the write can fail
	// with the refusal already waiting: the answer is read either way.
	_, writeErr := conn.Write(append(raw, '\n'))

	line, err := bufio.NewReaderSize(conn, maxLine).ReadSlice('\n')
	if err != nil {
		if writeErr != nil {
			return Response{}, writeErr
		}

		return Response{}, fmt.Errorf("reading the helper's answer: %w", err)
	}

	var res Response
	if err := json.Unmarshal(line, &res); err != nil {
		return Response{}, fmt.Errorf("the helper's answer is not JSON: %w", err)
	}

	return res, nil
}
