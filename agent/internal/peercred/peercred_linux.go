//go:build linux

package peercred

import (
	"errors"
	"net"
	"syscall"
)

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
