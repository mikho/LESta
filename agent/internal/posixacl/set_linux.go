//go:build linux

package posixacl

import (
	"fmt"
	"syscall"
)

// Set writes a as path's access ACL. It fails on a file system without ACL
// support rather than leaving the folder open.
func Set(path string, a ACL) error {
	if err := syscall.Setxattr(path, "system.posix_acl_access", a.Encode(), 0); err != nil {
		return fmt.Errorf("setting the access ACL on %s: %w", path, err)
	}

	return nil
}
