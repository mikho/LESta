//go:build !linux

package peercred

import (
	"errors"
	"net"
)

// UID has no peer credentials off Linux, where nothing that checks them runs: it always fails, so a
// build for another platform can never serve by accident.
func UID(_ net.Conn) (uint32, error) {
	return 0, errors.New("peer credentials are not available on this platform")
}

// PID has no peer credentials off Linux: it always fails.
func PID(_ net.Conn) (int32, error) {
	return 0, errors.New("peer credentials are not available on this platform")
}

// Peer has no meaning off Linux.
type Peer struct{}

// Process always fails off Linux.
func Process(_ net.Conn) (*Peer, error) {
	return nil, errors.New("peer credentials are not available on this platform")
}

// Close does nothing.
func (p *Peer) Close() error { return nil }

// Alive is always false.
func (p *Peer) Alive() bool { return false }

// Cgroup always fails.
func (p *Peer) Cgroup() (string, error) {
	return "", errors.New("peer credentials are not available on this platform")
}
