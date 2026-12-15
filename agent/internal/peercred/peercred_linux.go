//go:build linux

package peercred

import (
	"errors"
	"fmt"
	"net"
	"os"
	"strconv"
	"strings"
	"syscall"
)

// soPeerPidfd is SO_PEERPIDFD (Linux 6.5): a pidfd of the process that connected, made by the
// kernel at connect time. The syscall package has no name for it.
const soPeerPidfd = 77

// sysPidfdSendSignal is pidfd_send_signal(2) on amd64 and arm64.
const sysPidfdSendSignal = 424

// UID returns the user ID of the process that connected conn.
func UID(conn net.Conn) (uint32, error) {
	cred, err := ucred(conn)
	if err != nil {
		return 0, err
	}

	return cred.Uid, nil
}

// PID returns the process ID of the process that connected conn.
func PID(conn net.Conn) (int32, error) {
	cred, err := ucred(conn)
	if err != nil {
		return 0, err
	}

	return cred.Pid, nil
}

func ucred(conn net.Conn) (*syscall.Ucred, error) {
	unixConn, ok := conn.(*net.UnixConn)
	if !ok {
		return nil, errors.New("not a unix connection")
	}

	raw, err := unixConn.SyscallConn()
	if err != nil {
		return nil, err
	}

	var (
		cred    *syscall.Ucred
		credErr error
	)

	if err := raw.Control(func(fd uintptr) {
		cred, credErr = syscall.GetsockoptUcred(int(fd), syscall.SOL_SOCKET, syscall.SO_PEERCRED)
	}); err != nil {
		return nil, err
	}

	return cred, credErr
}

// Peer is the process that connected a unix socket, held by a pidfd, so that it stays the same
// process for as long as it is asked about. A process ID alone can be given to another process
// once the first has exited.
type Peer struct {
	fd int
}

// Process returns the peer of conn. It fails on a kernel without SO_PEERPIDFD (before 6.5).
func Process(conn net.Conn) (*Peer, error) {
	unixConn, ok := conn.(*net.UnixConn)
	if !ok {
		return nil, errors.New("not a unix connection")
	}

	raw, err := unixConn.SyscallConn()
	if err != nil {
		return nil, err
	}

	var (
		pidfd   int
		sockErr error
	)

	if err := raw.Control(func(fd uintptr) {
		pidfd, sockErr = syscall.GetsockoptInt(int(fd), syscall.SOL_SOCKET, soPeerPidfd)
	}); err != nil {
		return nil, err
	}

	if sockErr != nil {
		return nil, fmt.Errorf("SO_PEERPIDFD: %w", sockErr)
	}

	syscall.CloseOnExec(pidfd)

	return &Peer{fd: pidfd}, nil
}

// Close releases the pidfd.
func (p *Peer) Close() error {
	return syscall.Close(p.fd)
}

// Alive reports whether the peer is still running. While it is, its process ID belongs to it and
// to no other process.
func (p *Peer) Alive() bool {
	_, _, errno := syscall.Syscall6(sysPidfdSendSignal, uintptr(p.fd), 0, 0, 0, 0, 0)

	return errno == 0
}

// Cgroup returns the peer's /proc/<pid>/cgroup. The peer is checked alive after the read, so the
// file read was this process's own and not that of a later process with the same ID.
func (p *Peer) Cgroup() (string, error) {
	info, err := os.ReadFile("/proc/self/fdinfo/" + strconv.Itoa(p.fd))
	if err != nil {
		return "", err
	}

	pid := 0

	for _, line := range strings.Split(string(info), "\n") {
		if value, ok := strings.CutPrefix(line, "Pid:"); ok {
			pid, _ = strconv.Atoi(strings.TrimSpace(value))
		}
	}

	if pid <= 0 {
		return "", errors.New("the peer has exited")
	}

	raw, err := os.ReadFile("/proc/" + strconv.Itoa(pid) + "/cgroup")
	if err != nil {
		return "", err
	}

	if !p.Alive() {
		return "", errors.New("the peer exited while it was looked up")
	}

	return string(raw), nil
}
