//go:build linux

package nginx_test

import (
	"bytes"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"syscall"
	"testing"

	"github.com/mikho/LESta/agent/internal/capability/nginx"
	"github.com/mikho/LESta/agent/internal/posixacl"
)

// Audit A-02 (2026-12-17): docroots were world-readable, so one tenant's cron
// job read another's wp-config.php. The account's domains folder is now
// root's, 0750, and only the account and the web server user are let in.
func TestEnsureDocrootClosesTheDomainsFolderToOtherUsers(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("not running as root; the domains folder is chowned to root")
	}

	account, err := user.Current()
	if err != nil {
		t.Fatalf("looking up current user: %v", err)
	}
	web, err := user.Lookup("nobody")
	if err != nil {
		t.Skip("no user nobody to stand in for the web server")
	}

	accountsRoot := t.TempDir()
	cfg := nginx.Config{AccountsRoot: accountsRoot, DocrootWebUser: "nobody"}

	if code := nginx.EnsureDocroot(cfg, account.Username, "aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"); code != 0 {
		t.Fatalf("EnsureDocroot exited %d, expected 0", code)
	}

	domains := filepath.Join(accountsRoot, account.Username, "domains")

	info, err := os.Stat(domains)
	if err != nil {
		t.Fatalf("stat %s: %v", domains, err)
	}
	if info.Mode().Perm() != 0o750 {
		t.Fatalf("%s is mode %o, want 750", domains, info.Mode().Perm())
	}

	accountUID, _ := strconv.ParseUint(account.Uid, 10, 32)
	webUID, _ := strconv.ParseUint(web.Uid, 10, 32)
	want := posixacl.ACL{
		Owner: posixacl.Read | posixacl.Write | posixacl.Execute,
		Users: []posixacl.UserEntry{
			{UID: uint32(accountUID), Perm: posixacl.Read | posixacl.Execute},
			{UID: uint32(webUID), Perm: posixacl.Execute},
		},
	}.Encode()

	buf := make([]byte, 256)
	n, err := syscall.Getxattr(domains, "system.posix_acl_access", buf)
	if err != nil {
		t.Fatalf("reading the ACL of %s: %v", domains, err)
	}
	if !bytes.Equal(buf[:n], want) {
		t.Fatalf("ACL of %s is %x, want %x", domains, buf[:n], want)
	}
}
