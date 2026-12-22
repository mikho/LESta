//go:build linux

package posixacl

import (
	"bytes"
	"errors"
	"syscall"
	"testing"
)

func TestSetWritesTheAttribute(t *testing.T) {
	dir := t.TempDir()
	acl := ACL{Owner: 7, Group: 5, Users: []UserEntry{{UID: 33, Perm: Execute}}}

	if err := Set(dir, acl); err != nil {
		if errors.Is(err, syscall.ENOTSUP) || errors.Is(err, syscall.EOPNOTSUPP) {
			t.Skip("the test folder's file system has no ACL support")
		}
		t.Fatalf("Set: %v", err)
	}

	buf := make([]byte, 256)
	n, err := syscall.Getxattr(dir, "system.posix_acl_access", buf)
	if err != nil {
		t.Fatalf("Getxattr: %v", err)
	}
	if !bytes.Equal(buf[:n], acl.Encode()) {
		t.Fatalf("read back %x, want %x", buf[:n], acl.Encode())
	}
}
