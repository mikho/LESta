package nginx

import (
	"bytes"
	"fmt"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"

	"github.com/mikho/LESta/agent/internal/posixacl"
	"github.com/mikho/LESta/agent/internal/validate"
)

// docrootResourceIDPattern mirrors cron's own resourceIDPattern exactly: a
// strict UUID shape, re-validated here from scratch since a value reaching
// ensureDocrootPrivileged crosses a real process boundary (sudo, running as
// root), not just an in-process call.
var docrootResourceIDPattern = regexp.MustCompile(`^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$`)

// docrootUsernamePattern is the account a docroot belongs to (validate.AccountUsernamePattern).
var docrootUsernamePattern = validate.AccountUsernamePattern

// ensureDocroot creates resourceID's own per-domain docroot directory
// (Config.AccountsRoot/username/domains/resourceID/public) if it does not
// already exist, owned by username's own uid/gid, mode 0755, so the web
// server reads it through the "other" bits. What keeps other tenants out is
// the account's domains folder above it: root's, 0750, with an ACL that lets
// the account (its PHP pool, SFTP and cron) read and pass it and the web
// server pass it, and nobody else (audit A-02, 2026-12-17: the docroots were
// world-readable, and PHP source such as wp-config.php is executed, never
// served, so another tenant's cron job read its database password). The
// ACL is set on every call, so a resync closes folders made before.
// Idempotent: safe to call on every create/update, including a re-run against
// a domain that already has one.
func ensureDocroot(cfg Config, username, resourceID string) error {
	u, err := user.Lookup(username)
	if err != nil {
		return fmt.Errorf("looking up uid/gid for %s: %w", username, err)
	}

	uid, err := strconv.Atoi(u.Uid)
	if err != nil {
		return fmt.Errorf("parsing uid %q for %s: %w", u.Uid, username, err)
	}

	gid, err := strconv.Atoi(u.Gid)
	if err != nil {
		return fmt.Errorf("parsing gid %q for %s: %w", u.Gid, username, err)
	}

	docroot := filepath.Join(cfg.AccountsRoot, username, "domains", resourceID, "public")

	if err := os.MkdirAll(docroot, 0o755); err != nil {
		return fmt.Errorf("creating docroot %s: %w", docroot, err)
	}

	// Explicit chmod after MkdirAll: MkdirAll's own mode is subject to the
	// process umask, which could otherwise leave this narrower than the
	// real 0755 this directory needs to stay world-readable.
	if err := os.Chmod(docroot, 0o755); err != nil {
		return fmt.Errorf("setting permissions on docroot %s: %w", docroot, err)
	}

	if err := os.Chown(docroot, uid, gid); err != nil {
		return fmt.Errorf("setting ownership on docroot %s: %w", docroot, err)
	}

	if err := closeDomainsFolder(cfg, filepath.Join(cfg.AccountsRoot, username, "domains"), uint32(uid)); err != nil {
		return err
	}

	// The site's own temp folder, beside the docroot and never served: its PHP
	// pool keeps uploads, sessions and temp files here and not in the shared
	// /tmp, where another tenant could place a script for this pool to run
	// (audit 2026-12, C-02). The folder above it is root's, so nothing the
	// tenant holds can be in the way.
	tmp := filepath.Join(filepath.Dir(docroot), "tmp")

	if err := os.Mkdir(tmp, 0o700); err != nil && !os.IsExist(err) {
		return fmt.Errorf("creating temp folder %s: %w", tmp, err)
	}

	if err := os.Chmod(tmp, 0o700); err != nil {
		return fmt.Errorf("setting permissions on temp folder %s: %w", tmp, err)
	}

	if err := os.Lchown(tmp, uid, gid); err != nil {
		return fmt.Errorf("setting ownership on temp folder %s: %w", tmp, err)
	}

	return nil
}

// closeDomainsFolder makes an account's domains folder root:root 0750 with the
// ACL u::rwx, u:<account>:r-x, u:<web user>:--x, g::---, o::---. Nothing
// happens without Config.DocrootWebUser.
func closeDomainsFolder(cfg Config, domains string, accountUID uint32) error {
	if cfg.DocrootWebUser == "" {
		return nil
	}

	web, err := user.Lookup(cfg.DocrootWebUser)
	if err != nil {
		return fmt.Errorf("looking up web server user %s: %w", cfg.DocrootWebUser, err)
	}

	webUID, err := strconv.ParseUint(web.Uid, 10, 32)
	if err != nil {
		return fmt.Errorf("parsing uid %q for %s: %w", web.Uid, cfg.DocrootWebUser, err)
	}

	if err := os.Lchown(domains, 0, 0); err != nil {
		return fmt.Errorf("setting ownership on %s: %w", domains, err)
	}

	if err := os.Chmod(domains, 0o750); err != nil {
		return fmt.Errorf("setting permissions on %s: %w", domains, err)
	}

	return posixacl.Set(domains, posixacl.ACL{
		Owner: posixacl.Read | posixacl.Write | posixacl.Execute,
		Users: []posixacl.UserEntry{
			{UID: accountUID, Perm: posixacl.Read | posixacl.Execute},
			{UID: uint32(webUID), Perm: posixacl.Execute},
		},
	})
}

// EnsureDocrootPrivileged exposes ensureDocrootPrivileged to web.apache.v1,
// which serves the very same per-domain docroot when apache is the domain's
// web server.
func EnsureDocrootPrivileged(cfg Config, username, resourceID string) error {
	return ensureDocrootPrivileged(cfg, username, resourceID)
}

// ensureDocrootPrivileged runs ensureDocroot directly (cfg.SudoBinary
// empty) or, in production, via this same binary's own
// "nginx-ensure-docroot" CLI mode under sudo: the intermediate
// "username/domains/resourceID" path components land inside
// Config.AccountsRoot/username, which identity's own ensureChrootTree
// creates root-owned per OpenSSH's own ChrootDirectory requirement, so an
// unprivileged lesta-agent-daemon cannot create anything beneath it
// directly -- confirmed directly deploying to a real node, mirroring
// identity's own ensureChrootTreePrivileged exactly.
func ensureDocrootPrivileged(cfg Config, username, resourceID string) error {
	if cfg.SudoBinary == "" || cfg.AgentBinaryPath == "" {
		return ensureDocroot(cfg, username, resourceID)
	}

	cmd := exec.Command(cfg.SudoBinary, cfg.AgentBinaryPath, "nginx-ensure-docroot", username, resourceID) //nolint:gosec // fixed binary, argv-validated username/resourceID, no shell

	if out, err := cmd.CombinedOutput(); err != nil {
		return fmt.Errorf("ensuring docroot for %s/%s via sudo: %w: %s", username, resourceID, err, bytes.TrimSpace(out))
	}

	return nil
}

// EnsureDocroot is this CLI mode's own entry point (see
// cmd/lesta-agent/main.go's own "nginx-ensure-docroot" dispatch), invoked
// only via the narrowly-scoped sudoers rule
// .install/services/nginx/install.sh writes, which restricts the
// unprivileged lesta-agent-daemon to running exactly this subcommand (plus
// the real nginx binary) as root, nothing else. Returns a process exit
// code, matching identity.EnsureChrootTree's own shape.
func EnsureDocroot(cfg Config, username, resourceID string) int {
	if !docrootUsernamePattern.MatchString(username) {
		fmt.Fprintf(os.Stderr, "nginx-ensure-docroot: %q is not a valid username\n", username)

		return 1
	}

	if !docrootResourceIDPattern.MatchString(resourceID) {
		fmt.Fprintf(os.Stderr, "nginx-ensure-docroot: %q is not a valid resource id\n", resourceID)

		return 1
	}

	if err := ensureDocroot(cfg, username, resourceID); err != nil {
		fmt.Fprintln(os.Stderr, "nginx-ensure-docroot:", err)

		return 1
	}

	return 0
}
