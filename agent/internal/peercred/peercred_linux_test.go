//go:build linux

package peercred

import (
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// TestMain lets the test binary act as the peer: with PEERCRED_CONNECT set it connects to that
// socket, hands the connection to nobody and exits, which is what a process does that hopes its
// ID is given to another before it is looked up.
func TestMain(m *testing.M) {
	if socket := os.Getenv("PEERCRED_CONNECT"); socket != "" {
		conn, err := net.Dial("unix", socket)
		if err != nil {
			os.Exit(3)
		}

		_, _ = conn.Write([]byte("x"))
		os.Exit(0)
	}

	os.Exit(m.Run())
}

func listen(t *testing.T) (*net.UnixListener, string) {
	t.Helper()

	socket := filepath.Join(t.TempDir(), "s.sock")

	l, err := net.ListenUnix("unix", &net.UnixAddr{Name: socket, Net: "unix"})
	if err != nil {
		t.Fatal(err)
	}

	t.Cleanup(func() { _ = l.Close() })

	return l, socket
}

func TestALivePeerIsReadByItsOwnControlGroup(t *testing.T) {
	l, socket := listen(t)

	client, err := net.Dial("unix", socket)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = client.Close() }()

	conn, err := l.Accept()
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = conn.Close() }()

	peer, err := Process(conn)
	if err != nil {
		t.Skipf("no SO_PEERPIDFD on this kernel: %v", err)
	}
	defer func() { _ = peer.Close() }()

	own, err := os.ReadFile("/proc/self/cgroup")
	if err != nil {
		t.Fatal(err)
	}

	got, err := peer.Cgroup()
	if err != nil {
		t.Fatalf("a live peer was not read: %v", err)
	}

	if got != string(own) || !peer.Alive() {
		t.Fatalf("got %q alive %v, want this process's own group %q", got, peer.Alive(), own)
	}
}

// The peer connects and exits. Its process ID is free for another process from then on; the
// pidfd still names the process that connected, and says it is gone.
func TestAPeerThatExitedIsNotLookedUpByItsProcessID(t *testing.T) {
	l, socket := listen(t)

	cmd := exec.Command(os.Args[0], "-test.run=^$")
	cmd.Env = append(os.Environ(), "PEERCRED_CONNECT="+socket)

	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}

	_ = l.SetDeadline(time.Now().Add(10 * time.Second))

	conn, err := l.Accept()
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = conn.Close() }()

	peer, err := Process(conn)
	if err != nil {
		_ = cmd.Wait()
		t.Skipf("no SO_PEERPIDFD on this kernel: %v", err)
	}
	defer func() { _ = peer.Close() }()

	// The old way still answers with the process ID, which after Wait belongs to nobody.
	pid, err := PID(conn)
	if err != nil || int(pid) != cmd.Process.Pid {
		t.Fatalf("SO_PEERCRED gave %d, %v; the child was %d", pid, err, cmd.Process.Pid)
	}

	if err := cmd.Wait(); err != nil {
		t.Fatal(err)
	}

	if peer.Alive() {
		t.Fatal("the peer has exited and been reaped, but counts as alive")
	}

	if raw, err := peer.Cgroup(); err == nil || !strings.Contains(err.Error(), "exited") {
		t.Fatalf("an exited peer was looked up: %q, %v", raw, err)
	}
}
