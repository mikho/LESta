package acme_test

import (
	"context"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"syscall"
	"testing"

	"github.com/mikho/LESta/agent/internal/capability/acme"
	"github.com/mikho/LESta/agent/internal/protocol"
)

// Exim opens its TLS key as its own user, so the mail host name's key must be readable by the
// mail group; every other key stays 0600 (2026-12-26: a 0600 root key reset every TLS connection
// to 25, 465 and 587).
func TestOnlyTheMailHostnamesKeyIsReadableByTheMailGroup(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root: the key is written root:<group>")
	}

	current, err := user.Current()
	if err != nil {
		t.Fatalf("current user: %v", err)
	}
	group, err := user.LookupGroupId(current.Gid)
	if err != nil {
		t.Fatalf("primary group: %v", err)
	}
	wantGid, _ := strconv.Atoi(current.Gid)

	stateRoot := t.TempDir()
	hostnamePath := filepath.Join(t.TempDir(), "mail-hostname")
	if err := os.WriteFile(hostnamePath, []byte("Mail.Example.test\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	capability := acme.New(acme.Config{StateRoot: stateRoot, MailHostnamePath: hostnamePath, MailKeyGroup: group.Name})
	ctx := context.Background()

	for domain, wantMode := range map[string]os.FileMode{"mail.example.test": 0o640, "www.example.test": 0o600} {
		result, err := capability.Apply(ctx, newOp(protocol.OperationCreate, newTestUUID(), newTestUUID(), 1, certificatePayload(domain, fakeFullChainPEM, fakePrivateKeyPEM)))
		requireApplied(t, domain, result, err)

		info, err := os.Stat(filepath.Join(stateRoot, "certs", domain, "privkey.pem"))
		if err != nil {
			t.Fatalf("%s: %v", domain, err)
		}
		if info.Mode().Perm() != wantMode {
			t.Errorf("%s: privkey.pem is mode %o, want %o", domain, info.Mode().Perm(), wantMode)
		}
		if wantMode == 0o640 && int(info.Sys().(*syscall.Stat_t).Gid) != wantGid {
			t.Errorf("%s: privkey.pem has group %d, want %d", domain, info.Sys().(*syscall.Stat_t).Gid, wantGid)
		}
	}
}

func TestNoRecordedMailHostnameKeepsEveryKeyPrivate(t *testing.T) {
	stateRoot := t.TempDir()
	capability := acme.New(acme.Config{StateRoot: stateRoot, MailHostnamePath: filepath.Join(t.TempDir(), "missing"), MailKeyGroup: "lesta-mail"})

	result, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, newTestUUID(), newTestUUID(), 1, certificatePayload("mail.example.test", fakeFullChainPEM, fakePrivateKeyPEM)))
	requireApplied(t, "create", result, err)

	info, err := os.Stat(filepath.Join(stateRoot, "certs", "mail.example.test", "privkey.pem"))
	if err != nil {
		t.Fatal(err)
	}
	if info.Mode().Perm() != 0o600 {
		t.Errorf("privkey.pem is mode %o, want 600", info.Mode().Perm())
	}
}
