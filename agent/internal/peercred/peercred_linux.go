//go:build linux

package peercred

import (
	"errors"
	"net"
	"syscall"
)

// UID returns the user ID of the process that connected conn.
func UID(conn net.Conn) (uint32, error) {
	unixConn, ok := conn.(*net.UnixConn)
	if !ok {
		return 0, errors.New("not a unix connection")
	}

	raw, err := unixConn.SyscallConn()
	if err != nil {
		return 0, err
	}

	var (
		cred    *syscall.Ucred
		credErr error
	)

	if err := raw.Control(func(fd uintptr) {
		cred, credErr = syscall.GetsockoptUcred(int(fd), syscall.SOL_SOCKET, syscall.SO_PEERCRED)
	}); err != nil {
		return 0, err
	}

	if credErr != nil {
		return 0, credErr
	}

	return cred.Uid, nil
}
