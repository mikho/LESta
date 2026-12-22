package backup

import (
	"net"
	"net/http"
	"net/url"
	"strings"
)

// Config parameterizes BackupCapability by the fixed, root-owned artifact
// directory it writes to and the fixed set of other capabilities' own state
// roots it may snapshot. Every field here is fixed at process start
// (cmd/lesta-agent/main.go's own backupProductionConfig), never overridable
// via payload content, mirroring every other real capability's own Config
// discipline.
type Config struct {
	// ArtifactsRoot is the one owned directory
	// (.install/services/backups/manifest.json's own owned_roots) every
	// backup artifact is written under and read back from on delete. Must
	// exist (or be creatable) and be writable.
	ArtifactsRoot string

	// StateRoots maps a backed-up capability's own protocol name (e.g.
	// "web.nginx.v1") to the fixed directory that capability's own Config
	// renders its live state under (e.g. nginx.Config's own StateRoot).
	// Backups discovers which of these are actually present and non-empty
	// on this node at apply time; whichever qualify are the "included
	// capabilities" a given artifact actually captures. There is no
	// hardcoded expectation that every entry is present on every node: a
	// node running only dns.bind9.v1 backs up only its own bind state.
	//
	// Deliberately never database.control-plane.v1/database.tenant.v1's own
	// real datadir: those two are captured via DatabaseDumpSockets instead
	// (a real mysqldump/mariadb-dump, not a raw filesystem copy of a live
	// InnoDB directory). database.tenant.v1's own small, redacted
	// generation-history bookkeeping directory (never the datadir itself)
	// is safe to include here like any other capability's StateRoot.
	StateRoots map[string]string

	// DatabaseDumpSockets maps database.control-plane.v1/database.tenant.v1
	// to the real local unix socket path a real, live MariaDB instance is
	// listening on (e.g. /run/mysqld/mysqld.tenant.sock), the same sockets
	// this project's own installer health checks already authenticate
	// against as root via unix_socket auth. A missing entry, or an entry
	// whose socket file doesn't exist on disk, means that instance simply
	// isn't running on this node, not an error -- mirroring StateRoots'
	// own "absent = not present here" convention exactly.
	DatabaseDumpSockets map[string]string
	// DatabaseDumpDefaults maps the same capabilities to a MariaDB option file (root-only) holding a
	// read-only backup account for that instance (SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES,
	// SHOW DATABASES). Whole-node and per-account dumps log in as it. A missing entry means root over
	// unix_socket, which is what the test instances use.
	DatabaseDumpDefaults map[string]string
	// DatabaseRestoreDefaults maps the same capabilities to the option file of the restore account
	// of that instance, used to load a whole-node dump. It has every privilege except the ones that
	// reach the server's files or processes; it keeps SET USER, because the dump recreates the
	// system schema's views with their original definers. A missing entry means root.
	DatabaseRestoreDefaults map[string]string
	// TenantRestoreDefaults and TenantRestorePort name the tenant database administrator's option
	// file and TCP port, used to load a per-account database dump. Empty means root over the socket.
	// A whole-node restore still uses root: it rewrites the system schema, which no narrower account
	// may do.
	TenantRestoreDefaults string
	TenantRestorePort     int

	// VMailRoot is mail.smtp-imap.v1's own real Dovecot virtual-mailbox root
	// (.install/services/mail/install.sh's own VMAIL_HOME, a subdirectory
	// of its StateRoot) -- the one thing on a node genuinely irreplaceable
	// from Laravel's own database (real received email), which restore.go's
	// own applyRestore puts back. Never used by create/delete/observe: this
	// capability's own archive step already sweeps it up as part of
	// mail.smtp-imap.v1's ordinary StateRoots entry, so this field exists
	// purely so restore knows where to write it back to.
	VMailRoot string
	// SudoBinary, when non-empty, routes both real mariadb-dump/mariadb
	// client invocations (dumpSocket, restoreSocket) through
	// "<SudoBinary> <resolved binary> ...". Production sets this to
	// "sudo": the real lesta-agent-daemon systemd unit runs as the
	// unprivileged lesta-agent user, confirmed directly deploying to a
	// real node -- dumpSocket's/restoreSocket's own "-u root" connects via
	// MariaDB's unix_socket auth plugin, which authenticates by checking
	// that the *OS* user making the connection is literally named "root",
	// not by any password; lesta-agent fails that check regardless of any
	// file permission. sudo lets the client process itself run as real
	// root, satisfying the plugin -- the same mechanism this project's own
	// installers already use for their own root-authenticated health
	// checks. .install/services/backups/install.sh's own sudoers rule
	// scopes exactly which two binaries this may run. Empty means invoke
	// both directly, matching this package's own disposable test harness,
	// which already runs with whatever privilege `go test` itself has.
	SudoBinary string

	// AgentBinaryPath is this same lesta-agent binary's own real installed
	// path (.install/lib/agent.sh's own AGENT_BINARY_DEST), used together
	// with SudoBinary to re-invoke this binary's own "cron-archive-state"
	// CLI mode as root when archiving scheduler.account-cron.v1:
	// StateRoot/accounts/<run_as> is deliberately root:<run_as> mode 2750,
	// never readable by the shared lesta group the real unprivileged
	// lesta-agent-daemon runs as (see cron package's own ensureAccountDir
	// doc comment on why), confirmed directly deploying to a real node --
	// a direct filepath.Walk from this process can never read real tenant
	// cron job content. Empty means archiveStateRoots falls back to
	// walking scheduler.account-cron.v1's own StateRoots entry directly,
	// matching this package's own disposable test harness, which owns its
	// own temp directories outright.
	AgentBinaryPath string

	// AccountsRoot is the chroot accounts root every per-domain site folder nests
	// under (<AccountsRoot>/<user>/domains/<resource id>/public), the same value
	// the files and nginx capabilities use. Used only by per-account backups.
	AccountsRoot string
	// MaxAccountSourceBytes bounds how much data one per-account backup may
	// hold; zero means 5 GB.
	MaxAccountSourceBytes int64
	// DumpBinary and ClientBinary override the MariaDB dump and client
	// binaries (test stand-ins); empty means the real ones.
	DumpBinary   string
	ClientBinary string
	// UploadClient overrides the HTTP client a per-account download uses
	// (tests); nil means a client with a two-minute timeout per request.
	UploadClient *http.Client
	// StorageClient overrides the HTTP client a copy to an account's own
	// storage uses (tests); nil means storageClient(AllowPrivateStorage).
	StorageClient *http.Client
	// AllowPrivateStorage lets the node send a copy to a storage endpoint on a
	// private or internal address (a MinIO inside the same network, say). Off by
	// default: an account owner chooses the endpoint, and an internal address
	// would let them reach the node's own network. Switched on by an
	// administrator creating /etc/lesta/backup-allow-private-storage.
	AllowPrivateStorage bool
	// ControlPlaneURL is the panel address this node enrolled with
	// (daemon-config.json's control_plane_url). A download's upload address and
	// an import's source address must be on its host and port: the node sends
	// a decrypted backup there, or fetches a file to seal as an account's
	// backup, so a signed payload must not be able to name another host
	// (audit A-31). Empty refuses every upload and import address.
	ControlPlaneURL string
}

// onControlPlane reports whether target is on the control plane's host and
// port. The ports are compared as used: an address without one uses its
// scheme's default.
func (c Config) onControlPlane(target *url.URL) bool {
	panel, err := url.Parse(c.ControlPlaneURL)
	if err != nil || panel.Hostname() == "" || target == nil || target.Hostname() == "" {
		return false
	}

	return strings.EqualFold(panel.Hostname(), target.Hostname()) && effectivePort(panel) == effectivePort(target)
}

func effectivePort(u *url.URL) string {
	if port := u.Port(); port != "" {
		return port
	}

	switch strings.ToLower(u.Scheme) {
	case "http":
		return "80"
	case "https":
		return "443"
	}

	return ""
}

// notOnControlPlane is the message for an address on another host.
func (c Config) notOnControlPlane(target *url.URL) string {
	panel, _ := url.Parse(c.ControlPlaneURL)
	if panel == nil || panel.Hostname() == "" {
		return "this node has no control plane address configured, so it sends and fetches backups nowhere"
	}

	return "the address " + net.JoinHostPort(target.Hostname(), effectivePort(target)) + " is not this node's control plane (" + net.JoinHostPort(panel.Hostname(), effectivePort(panel)) + ")"
}
