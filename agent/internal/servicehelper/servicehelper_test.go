package servicehelper_test

import (
	"context"
	"errors"
	"net"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/mikho/LESta/agent/internal/servicehelper"
)

func TestOnlyTheListedActionsOnTheListedUnitsAreAllowed(t *testing.T) {
	for _, c := range []struct {
		action, unit string
		want         bool
	}{
		{"reload", "apache2", true},
		{"reload", "exim4", true},
		{"reload", "dovecot", true},
		{"reload", "php8.4-fpm", true},
		{"is-active", "php8.3-fpm", true},
		{"restart", "mariadb@tenant.service", true},
		{"restart", "mariadb@tenant", true},
		{"stop", "nginx", true},
		{"state", "named", true},
		{"reload", "ssh", true},
		// ssh is never stopped or restarted from a sandbox.
		{"stop", "ssh", false},
		{"restart", "ssh", false},
		// Nothing of the agent's own, the panel's or the system's.
		{"restart", "lesta-applier-maintenance", false},
		{"stop", "lesta-agent-daemon", false},
		{"restart", "mariadb", false},
		{"restart", "mariadb@control-plane", false},
		{"start", "systemd-run", false},
		{"start", "php8.4-fpm.socket", false},
		{"start", "php-fpm", false},
		{"start", "../nginx", false},
		{"start", "nginx --now", false},
		// No action systemd would read as something else.
		{"enable", "nginx", false},
		{"daemon-reload", "nginx", false},
		{"edit", "nginx", false},
		{"--version", "nginx", false},
		{"", "nginx", false},
		{"restart", "", false},
	} {
		if got := servicehelper.Allowed(c.action, c.unit); got != c.want {
			t.Errorf("%s %s: got %v, want %v", c.action, c.unit, got, c.want)
		}
	}
}

// helper starts a server whose systemctl is a script that prints its arguments, and returns the
// socket and where the script records what it was run with.
func helper(t *testing.T, uid uint32) (string, string) {
	t.Helper()

	dir := t.TempDir()
	record := filepath.Join(dir, "ran")
	script := filepath.Join(dir, "systemctl")

	if err := os.WriteFile(script, []byte("#!/bin/sh\necho \"$@\" >> "+record+"\necho \"ran $*\"\n[ \"$1\" = is-active ] && exit 3\nexit 0\n"), 0o755); err != nil { //nolint:gosec // a test stand-in
		t.Fatal(err)
	}

	// A short path: a unix socket's name is limited to about a hundred bytes.
	socketDir, err := os.MkdirTemp("", "sh")
	if err != nil {
		t.Fatal(err)
	}

	t.Cleanup(func() { _ = os.RemoveAll(socketDir) })

	socket := filepath.Join(socketDir, "h.sock")

	l, err := net.Listen("unix", socket)
	if err != nil {
		t.Fatal(err)
	}

	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})

	server := &servicehelper.Server{Systemctl: script, PeerUID: func(net.Conn) (uint32, error) { return uid, nil }}

	go func() {
		defer close(done)

		_ = server.Serve(ctx, l)
	}()

	t.Cleanup(func() {
		cancel()
		<-done
	})

	return socket, record
}

func TestAnAllowedRequestRunsSystemctlAndReturnsItsCodeAndOutput(t *testing.T) {
	socket, record := helper(t, 0)

	res, err := servicehelper.Ask(context.Background(), socket, servicehelper.Request{Action: "reload", Unit: "apache2"})
	if err != nil || res.Code != 0 || !strings.Contains(res.Output, "ran reload -- apache2") {
		t.Fatalf("reload: %+v, %v", res, err)
	}

	res, err = servicehelper.Ask(context.Background(), socket, servicehelper.Request{Action: "is-active", Unit: "php8.4-fpm"})
	if err != nil || res.Code != 3 {
		t.Fatalf("is-active must give systemctl's own code: %+v, %v", res, err)
	}

	res, err = servicehelper.Ask(context.Background(), socket, servicehelper.Request{Action: "state", Unit: "nginx"})
	if err != nil || !strings.Contains(res.Output, "show --property=ActiveState --value -- nginx") {
		t.Fatalf("state: %+v, %v", res, err)
	}

	ran, _ := os.ReadFile(record)
	if got := strings.Count(string(ran), "\n"); got != 3 {
		t.Fatalf("systemctl ran %d times: %s", got, ran)
	}
}

func TestARefusedRequestRunsNothing(t *testing.T) {
	socket, record := helper(t, 0)

	for _, req := range []servicehelper.Request{
		{Action: "start", Unit: "lesta-applier-maintenance"},
		{Action: "stop", Unit: "ssh"},
		{Action: "enable", Unit: "nginx"},
		{Action: "restart", Unit: "nginx; touch /tmp/x"},
	} {
		res, err := servicehelper.Ask(context.Background(), socket, req)
		if err != nil || res.Code != 126 || res.Error == "" {
			t.Errorf("%+v: got %+v, %v", req, res, err)
		}
	}

	if _, err := os.Stat(record); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("systemctl ran for a refused request")
	}
}

func TestOnlyRootIsServed(t *testing.T) {
	socket, record := helper(t, 999)

	res, err := servicehelper.Ask(context.Background(), socket, servicehelper.Request{Action: "reload", Unit: "apache2"})
	if err != nil || res.Code != 126 {
		t.Fatalf("got %+v, %v", res, err)
	}

	if _, err := os.Stat(record); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("systemctl ran for another user")
	}
}

func TestAMissingHelperIsToldApartFromAFailure(t *testing.T) {
	dir, err := os.MkdirTemp("", "sh")
	if err != nil {
		t.Fatal(err)
	}

	t.Cleanup(func() { _ = os.RemoveAll(dir) })

	_, err = servicehelper.Ask(context.Background(), filepath.Join(dir, "none.sock"), servicehelper.Request{Action: "reload", Unit: "apache2"})
	if !errors.Is(err, servicehelper.ErrNoHelper) {
		t.Fatalf("got %v", err)
	}
}
