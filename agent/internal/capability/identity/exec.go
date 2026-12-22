package identity

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os/exec"
	"strconv"
	"strings"
)

// userExists reports whether username already exists as a system user, via
// `id -u <username>`. A non-zero exit from id (its own documented signal for
// "no such user") is treated as exists == false, nil error, never
// propagated as a Go error; any other failure to even run id (binary
// missing, context deadline) is a real error, matching runSQL's own
// "an *exec.ExitError is a well-formed answer, anything else is a real
// failure" distinction in internal/capability/mariadb/exec.go.
func userExists(ctx context.Context, cfg Config, username string) (bool, error) {
	cmd := exec.CommandContext(ctx, cfg.idBinary(), "-u", username)

	var stderr bytes.Buffer
	cmd.Stderr = &stderr

	if err := cmd.Run(); err != nil {
		var exitErr *exec.ExitError
		if errors.As(err, &exitErr) {
			return false, nil
		}

		return false, err
	}

	return true, nil
}

// createSystemUser execs useradd --system --no-create-home --shell
// /usr/sbin/nologin --home-dir /public <username>. Relying on useradd's own
// platform default of also creating a same-named primary group (never
// passing --no-user-group): runner.go's own per-account directory
// permissions (see Part B.4's own StateRoot/accounts/<username> layout)
// depend on that primary group existing so chown root:<username> mode 2750
// restricts access to this one account's own dedicated Linux user alone.
//
// --home-dir /public (not the real host path, --no-create-home means
// nothing is created at it): sshd's own ChrootDirectory support resolves a
// session's home directory *after* chrooting, so a passwd entry of
// "/public" lands an SFTP session directly inside AccountsRoot/<username>/
// public -- the same directory ensureChrootTree (chroot.go) already
// creates and chowns to this exact user -- rather than at the chroot root
// itself, where the tenant would otherwise have to `cd public` by hand on
// every connection. --no-create-home means useradd never touches this path
// on disk; it only writes the passwd field.
func createSystemUser(ctx context.Context, cfg Config, username string) error {
	var cmd *exec.Cmd
	if cfg.SudoBinary != "" && cfg.AgentBinaryPath != "" {
		// In production the daemon never runs useradd itself: it asks this binary's own
		// "identity-useradd" mode, which only accepts a per-account name (see privileged.go).
		cmd = exec.CommandContext(ctx, cfg.SudoBinary, cfg.AgentBinaryPath, "identity-useradd", username) //nolint:gosec // fixed binary, argv-validated username, no shell
	} else {
		cmd = cfg.command(ctx, cfg.useraddBinary(), systemUserArgs(username)...)
	}

	var stderr bytes.Buffer
	cmd.Stderr = &stderr

	if err := cmd.Run(); err != nil {
		return errorWithStderr(err, stderr.String())
	}

	return nil
}

// accountUIDBase puts account users above every range useradd allocates from.
// useradd --system took them from SYS_UID_MIN..SYS_UID_MAX (101-999 on
// Ubuntu), shared with packaged services: about 900 accounts filled a node,
// and a freed UID went to the next account, which then owned the files the
// deleted one left behind (audit A-15).
const accountUIDBase = 200000

// accountUID is the UID of an account's user, lesta-t<id>: accountUIDBase+id,
// never handed to anyone else. ok is false for a name without an account id
// (the installers' lesta-t0 self-test, a test's own user), which useradd
// numbers as before.
func accountUID(username string) (uid int, ok bool) {
	digits, found := strings.CutPrefix(username, "lesta-t")
	if !found {
		return 0, false
	}

	id, err := strconv.Atoi(digits)
	if err != nil || id < 1 || id > 1<<31-1-accountUIDBase || strconv.Itoa(id) != digits {
		return 0, false
	}

	return accountUIDBase + id, true
}

// systemUserArgs is the one fixed argument list every useradd this capability
// runs uses. --no-log-init keeps the high UIDs out of lastlog and faillog,
// which are sized by UID. Checked with useradd on Ubuntu 24.04.
func systemUserArgs(username string) []string {
	args := []string{"--system", "--no-create-home", "--no-log-init", "--shell", "/usr/sbin/nologin", "--home-dir", "/public"}
	if uid, ok := accountUID(username); ok {
		// The user's own group gets the same number: the SYS_GID bounds
		// narrowed to it, so useradd fails rather than pick a shared one.
		n := strconv.Itoa(uid)
		args = append(args, "--uid", n, "-K", "SYS_GID_MIN="+n, "-K", "SYS_GID_MAX="+n)
	}

	return append(args, username)
}

// deleteSystemUser execs userdel <username>.
func deleteSystemUser(ctx context.Context, cfg Config, username string) error {
	var cmd *exec.Cmd
	if cfg.SudoBinary != "" && cfg.AgentBinaryPath != "" {
		cmd = exec.CommandContext(ctx, cfg.SudoBinary, cfg.AgentBinaryPath, "identity-userdel", username) //nolint:gosec // fixed binary, argv-validated username, no shell
	} else {
		cmd = cfg.command(ctx, cfg.userdelBinary(), username)
	}

	var stderr bytes.Buffer
	cmd.Stderr = &stderr

	if err := cmd.Run(); err != nil {
		return errorWithStderr(err, stderr.String())
	}

	return nil
}

// errorWithStderr folds a command's own captured stderr into its error, the
// same "%w: %s" shape runSQL uses in internal/capability/mariadb/exec.go, so
// a failed()'s own Message carries the real diagnostic text, not just an
// opaque exit-status error.
func errorWithStderr(err error, stderr string) error {
	trimmed := strings.TrimSpace(stderr)
	if trimmed == "" {
		return err
	}

	return fmt.Errorf("%w: %s", err, trimmed)
}
