// Package peercred reads the user of the process on the other end of a unix socket connection,
// from the credentials the kernel recorded when that process connected. Nothing the peer sends
// can change them.
package peercred
