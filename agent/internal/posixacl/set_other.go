//go:build !linux

package posixacl

import (
	"errors"
	"fmt"
)

// Set is only available on Linux, where the agent runs.
func Set(path string, _ ACL) error {
	return fmt.Errorf("setting the access ACL on %s: %w", path, errors.ErrUnsupported)
}
