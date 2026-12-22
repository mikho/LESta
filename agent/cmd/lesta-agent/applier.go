package main

import (
	"context"
	"crypto/ed25519"
	"errors"
	"fmt"
	"log"
	"net"
	"os"
	"os/exec"
	"os/signal"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/mikho/LESta/agent/internal/applier"
	"github.com/mikho/LESta/agent/internal/capability/acme"
	"github.com/mikho/LESta/agent/internal/capability/agentupgrade"
	"github.com/mikho/LESta/agent/internal/capability/apache"
	"github.com/mikho/LESta/agent/internal/capability/backup"
	"github.com/mikho/LESta/agent/internal/capability/bind9"
	"github.com/mikho/LESta/agent/internal/capability/cron"
	"github.com/mikho/LESta/agent/internal/capability/files"
	"github.com/mikho/LESta/agent/internal/capability/identity"
	"github.com/mikho/LESta/agent/internal/capability/mail"
	"github.com/mikho/LESta/agent/internal/capability/mariadb"
	"github.com/mikho/LESta/agent/internal/capability/metrics"
	"github.com/mikho/LESta/agent/internal/capability/nginx"
	"github.com/mikho/LESta/agent/internal/capability/operationkeys"
	"github.com/mikho/LESta/agent/internal/capability/phpfpm"
	"github.com/mikho/LESta/agent/internal/capability/servicecontrol"
	"github.com/mikho/LESta/agent/internal/capability/serviceuninstall"
	"github.com/mikho/LESta/agent/internal/capability/sshaccess"
	"github.com/mikho/LESta/agent/internal/catalog"
	"github.com/mikho/LESta/agent/internal/idempotency"
	"github.com/mikho/LESta/agent/internal/peercred"
	"github.com/mikho/LESta/agent/internal/protocol"
	"github.com/mikho/LESta/agent/internal/registry"
	"github.com/mikho/LESta/agent/internal/release"
	"github.com/mikho/LESta/agent/internal/replay"
	"github.com/mikho/LESta/agent/internal/servicehelper"
)

// This file is the root applier's wiring: which capabilities it applies, which of its instances
// hosts each, and the production configuration each has when it runs as root. See
// internal/applier and the vault's "Privileged Applier Split Plan".
//
// An instance is one applier process with its own socket and its own sandbox. The default instance
// hosts the capabilities that write configuration files; the "identity" instance hosts the one that
// edits the account database (/etc/passwd and friends), which needs write access to all of /etc and
// would otherwise widen the sandbox of every other capability. The "tenant" instance applies what
// works on the tenants' own data (the file manager, cron, usage measurement), and "backup" the
// one that can also reach the network, so a process that reads all tenant data is not the one
// that can send it out.

const (
	// applierUser is the only non-root user an applier serves.
	applierUser = "lesta-agent"
	// applierSocketDir holds the instances' sockets.
	applierSocketDir = "/run/lesta"
)

// applierInstance is one applier process.
type applierInstance struct {
	// name is the argument to "lesta-agent applier"; the default instance has none.
	name string
	// socket is where it listens.
	socket string
	// hosted is the capabilities it applies.
	hosted map[string]bool
	// timeout bounds one operation; zero means the applier's default.
	timeout time.Duration
}

// applierInstances is built from internal/registry, the one list of capabilities and instances.
var applierInstances = func() []applierInstance {
	instances := make([]applierInstance, 0, len(registry.Instances))

	for _, instance := range registry.Instances {
		name, socket := instance.Name, applierSocketDir+"/applier-"+instance.Name+".sock"
		if name == "default" {
			name, socket = "", applierSocketDir+"/applier.sock"
		}

		instances = append(instances, applierInstance{
			name:    name,
			socket:  socket,
			hosted:  registry.Hosted(instance.Name),
			timeout: effectiveTimeout(instance.Timeout()),
		})
	}

	return instances
}()

// replayStorePath is where an applier instance records the operation IDs it ran: its own
// StateDirectory (lib/applier.sh), /var/lib/lesta/applier/<instance>, "default" for the unnamed one.
func replayStorePath(instance string) string {
	if instance == "" {
		instance = "default"
	}

	return "/var/lib/lesta/applier/" + instance + "/operation-ids"
}

// sshAccessConfig is the ssh port capability's configuration: the firewall's own directory keeps
// the closed state next to the rest of the node's firewall.
func sshAccessConfig() sshaccess.Config {
	return sshaccess.Config{ClosedPath: "/etc/lesta/firewall/ssh-closed.nft", Port: 22}
}

// agentUpgradeConfig reads the panel address the same way the daemon does.
func agentUpgradeConfig() agentupgrade.Config {
	controlPlaneURL, _, _, _ := readDaemonConfig(daemonConfigPath)

	return agentupgrade.Config{
		BinaryPath:      agentBinaryPath,
		KeysPath:        release.KeysPath,
		ControlPlaneURL: controlPlaneURL,
		CurrentVersion:  agentVersion,
		MarkerPath:      agentupgrade.MarkerPath,
		ConfirmPath:     agentupgrade.ConfirmPath,
	}
}

// agentBinaryPath is the installed agent binary.
const agentBinaryPath = "/var/lib/lesta/agent/bin/lesta-agent"

// installerScript is the node's installer orchestrator: the .install directory recorded by the
// agent-daemon installer in /etc/lesta/installer-root (an install fetched to another --dest), or
// the default /opt/lesta/.install.
func installerScript() string {
	root := "/opt/lesta/.install"

	if raw, err := os.ReadFile("/etc/lesta/installer-root"); err == nil && strings.TrimSpace(string(raw)) != "" {
		root = strings.TrimSpace(string(raw))
	}

	return filepath.Join(root, "scripts", "install-selected.sh")
}

// applierInstanceFor returns the instance that hosts capability.
func applierInstanceFor(capability string) (applierInstance, bool) {
	for _, instance := range applierInstances {
		if instance.hosted[capability] {
			return instance, true
		}
	}

	return applierInstance{}, false
}

// applierInstanceNamed returns the instance an applier process was started as.
func applierInstanceNamed(name string) (applierInstance, bool) {
	for _, instance := range applierInstances {
		if instance.name == name {
			return instance, true
		}
	}

	return applierInstance{}, false
}

// hostedResourceIDPattern is the only resource_id an applier accepts: a lower-case UUID, which is
// what the panel and every self-test send. Capabilities build paths and names from it, so it is
// checked once here for all of them, before any capability sees the operation.
var hostedResourceIDPattern = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)

var (
	hostedMu sync.Mutex
	// hostedInstances keeps one instance per capability for the life of the applier, so its
	// idempotency receipts survive between operations: a redelivered operation (its result was
	// lost on the way back) is answered from the receipt instead of being applied again.
	hostedInstances = map[string]protocol.Capability{}
	// hostedLocks applies one operation per capability at a time: two operations rendering,
	// activating and reloading the same server at once would undo each other.
	hostedLocks = map[string]*sync.Mutex{}
)

// dispatchHosted applies op inside an applier, as root, for a capability that instance hosts. Each
// capability gets the production configuration it has when it runs as root, so it runs its tools
// directly rather than through sudo. The file manager is not serialized: a person waits on it, and
// each of its operations is contained on its own.
func dispatchHosted(ctx context.Context, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
	if !hostedResourceIDPattern.MatchString(op.ResourceID) {
		return protocol.ResultEnvelope{}, fmt.Errorf("resource_id %q is not a lower-case UUID", op.ResourceID)
	}

	hostedMu.Lock()
	capability, ok := hostedInstances[op.Capability]
	if !ok {
		var err error
		if capability, err = newHostedCapability(op.Capability); err != nil {
			hostedMu.Unlock()

			return protocol.ResultEnvelope{}, err
		}
		hostedInstances[op.Capability] = capability
		hostedLocks[op.Capability] = &sync.Mutex{}
	}
	lock := hostedLocks[op.Capability]
	hostedMu.Unlock()

	if op.Capability != filesManagerCapability {
		lock.Lock()
		defer lock.Unlock()
	}

	// Receipts on disk answer an operation redelivered after the applier
	// restarted, which the capability's in-memory receipts no longer know. Only
	// an applied operation keeps one: a failed one is tried again. Observe
	// changes nothing and the file manager's operations are a person's own
	// clicks, so neither keeps one.
	remember := op.Operation != protocol.OperationObserve && op.Capability != filesManagerCapability
	receipts := idempotency.NewDir(receiptsDir(op.Capability), appliedReceiptMaxAge)

	// A receipt answers only the request it was recorded for: a key reused with another payload
	// runs (RF-4).
	request := fmt.Sprintf("%s %s %d %s", op.Operation, op.ResourceID, op.DesiredStateVersion, op.RequestDigest)

	if remember {
		prior, ok := receipts.LookupRequest(op.IdempotencyKey, request)
		if !ok && appliedReceiptsRoot == "" {
			prior, ok = idempotency.NewDir(filepath.Join(legacyReceiptsRoot, op.Capability), appliedReceiptMaxAge).Lookup(op.IdempotencyKey)
		}

		if ok && prior.Capability == op.Capability && prior.ResourceID == op.ResourceID {
			if prior.Status == protocol.StatusApplied || prior.Status == protocol.StatusAlreadyApplied {
				prior.Status = protocol.StatusAlreadyApplied
			}

			return prior, nil
		}
	}

	result, err := capability.Apply(ctx, op)
	if err == nil && remember && (result.Status == protocol.StatusApplied || result.Status == protocol.StatusAlreadyApplied) {
		if recordErr := receipts.RecordRequest(op.IdempotencyKey, request, result); recordErr != nil {
			log.Printf("applier: keeping the receipt of %s %s: %v", op.Capability, op.IdempotencyKey, recordErr)
		}
	}

	return result, err
}

// appliedReceiptsRoot, when set, holds every capability's receipts (tests only). Empty means
// receiptsDir's per-instance folders.
var appliedReceiptsRoot = ""

// legacyReceiptsRoot is where receipts were kept before 1.0.102, shared by every instance. It is
// now read-only to the sandboxed instances and only read, so a redelivery across the upgrade is
// still answered; its receipts expire on their own.
const legacyReceiptsRoot = "/var/lib/lesta/agent/applier-receipts"

// receiptsDir is the capability's receipt folder, in the state directory of the instance that
// applies it (/var/lib/lesta/applier/<instance>/receipts/<capability>): a sandboxed instance
// writes only its own state, so it cannot forge or remove another's receipts.
func receiptsDir(capability string) string {
	if appliedReceiptsRoot != "" {
		return filepath.Join(appliedReceiptsRoot, capability)
	}

	instance, _ := applierInstanceFor(capability)

	return filepath.Join(filepath.Dir(replayStorePath(instance.name)), "receipts", capability)
}

// appliedReceiptMaxAge is how long a receipt is kept: far longer than the
// panel ever redelivers an operation.
const appliedReceiptMaxAge = 30 * 24 * time.Hour

// newHostedCapability builds a capability with the configuration it has as root.
func newHostedCapability(name string) (protocol.Capability, error) {
	switch name {
	case dnsBind9Capability:
		return bind9.New(bind9AppliedConfig()), nil
	case webNginxCapability:
		return nginx.New(nginxAppliedConfig()), nil
	case webPhpFpmCapability:
		return phpfpm.New(phpFpmAppliedConfig()), nil
	case webApacheCapability:
		return apache.New(apacheAppliedConfig()), nil
	case mailSmtpImapCapability:
		return mail.New(mailAppliedConfig()), nil
	case databaseTenantCapability:
		// The tenant database administrator's credential is read here, as root: it is a root-only
		// file, and the unprivileged daemon never holds it.
		cfg := mariadbProductionConfig()
		cfg.RestartCommand = serviceCommand("restart", "mariadb@tenant.service")

		return mariadb.New(cfg), nil
	case tlsAcmeCapability:
		return acme.New(acmeProductionConfig()), nil
	case serviceUninstallCapability:
		return serviceuninstall.New(serviceuninstall.Config{Installer: installerScript()}), nil
	case agentUpgradeCapability:
		return agentupgrade.New(agentUpgradeConfig()), nil
	case sshAccessCapability:
		return sshaccess.New(sshAccessConfig()), nil
	case operationKeysCapability:
		return operationkeys.New(operationkeys.Config{}), nil
	case serviceControlCapability:
		return servicecontrol.New(servicecontrol.Config{AllowedUnits: servicecontrol.DefaultAllowedUnits, ServiceCommand: serviceCommand()}), nil
	case systemAccountIdentityCapability:
		return identity.New(identityAppliedConfig()), nil
	case filesManagerCapability:
		return files.New(filesAppliedConfig()), nil
	case schedulerCronCapability:
		return cron.New(cronAppliedConfig()), nil
	case metricsUsageCapability:
		return metrics.New(metricsProductionConfig()), nil
	case backupEncryptedArtifactsCapability:
		return backup.New(backupAppliedConfig()), nil
	default:
		return nil, fmt.Errorf("capability %q is not hosted by the applier", name)
	}
}

// filesAppliedConfig is the file manager's configuration for the applier: requests are applied in
// this process, as the account (DropToAccount), where the sudo helper used to do the same.
func filesAppliedConfig() files.Config {
	cfg := filesManagerProductionConfig()
	cfg.SudoBinary = ""
	cfg.AgentBinaryPath = ""
	cfg.DropToAccount = true

	return cfg
}

// cronAppliedConfig is the cron configuration for the applier: the fragments, sidecars and account
// directories are written in this process. AgentBinaryPath stays: it is written into the crontab
// lines, which run the agent as the tenant's own user.
func cronAppliedConfig() cron.Config {
	cfg := cronProductionConfig()
	cfg.SudoBinary = ""

	return cfg
}

// backupAppliedConfig is the backup configuration for the applier: the databases are dumped and
// loaded, and the tenants' files, mailboxes and cron state read and written, by this process
// directly, because it already is root.
func backupAppliedConfig() backup.Config {
	cfg := backupProductionConfig()
	cfg.SudoBinary = ""
	cfg.AgentBinaryPath = ""

	return cfg
}

// identityAppliedConfig is the identity configuration for the applier: accounts are created and
// removed, the chroot trees made and the key files written in this process, and sshd is checked
// and reloaded directly, because the applier already is root.
func identityAppliedConfig() identity.Config {
	cfg := identityProductionConfig()
	cfg.SudoBinary = ""
	cfg.AgentBinaryPath = ""
	cfg.ReloadCommand = serviceCommand("reload", "ssh")

	return cfg
}

// serviceCommand is how a sandboxed applier has systemd do something to a service: through the
// service helper (internal/servicehelper), because its own unit cannot reach systemd. With no
// arguments it is the prefix a capability adds an action and a unit to.
func serviceCommand(args ...string) []string {
	return append([]string{agentBinaryPath, "service"}, args...)
}

// nginxAppliedConfig is the nginx configuration for the applier: the same paths, with no sudo and
// no helper binary, because the applier already is root. The configuration nginx tests and loads is
// rendered here from validated fields, so no path the daemon chooses is ever tested or loaded.
func nginxAppliedConfig() nginx.Config {
	cfg := nginxProductionConfig()
	cfg.SudoBinary = ""
	cfg.AgentBinaryPath = ""

	return cfg
}

// phpFpmAppliedConfig is the php-fpm configuration for the applier: no sudo, because the applier
// already is root. The pool files it writes are what the root php-fpm master loads, so they are
// rendered here from validated fields and never taken from the daemon.
func phpFpmAppliedConfig() phpfpm.Config {
	cfg := phpFpmProductionConfig()
	cfg.SudoBinary = ""
	cfg.ServiceCommand = serviceCommand()

	return cfg
}

// apacheAppliedConfig is the apache configuration for the applier: the reload runs directly and
// the document roots are made in this process.
func apacheAppliedConfig() apache.Config {
	cfg := apacheProductionConfig()
	cfg.ReloadCommand = serviceCommand("reload", "apache2")
	cfg.EnsureDocroot = func(username, resourceID string) error {
		return nginx.EnsureDocrootPrivileged(nginxAppliedConfig(), username, resourceID)
	}

	return cfg
}

// mailAppliedConfig is the mail configuration for the applier: reloads run directly, and what Exim
// and Dovecot must read but others must not (DKIM keys, the password file) goes to lesta-mail, the
// group only the mail services belong to (the mail installer's MAIL_SECRET_GROUP), since a file
// written as root would otherwise be root's alone.
func mailAppliedConfig() mail.Config {
	cfg := mailProductionConfig()
	cfg.EximReloadCommand = serviceCommand("reload", "exim4")
	cfg.DovecotReloadCommand = serviceCommand("reload", "dovecot")
	cfg.SecretGroup = "lesta-mail"

	return cfg
}

// bind9AppliedConfig is the bind9 configuration for the applier: the same paths, with no sudo,
// because the applier already is root.
func bind9AppliedConfig() bind9.Config {
	cfg := bind9ProductionConfig()
	cfg.SudoBinary = ""

	return cfg
}

// runApplier listens on the instance's socket and applies the operations the daemon sends until it
// is told to stop. It returns the process exit code.
func runApplier(instanceName string) int {
	instance, ok := applierInstanceNamed(instanceName)
	if !ok {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: unknown instance %q\n", instanceName)

		return 1
	}

	if os.Geteuid() != 0 {
		fmt.Fprintln(os.Stderr, "lesta-agent applier: must run as root")

		return 1
	}

	agent, err := user.Lookup(applierUser)
	if err != nil {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: looking up %s: %v\n", applierUser, err)

		return 1
	}

	uid, err := strconv.ParseUint(agent.Uid, 10, 32)
	if err != nil {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: user id %q: %v\n", agent.Uid, err)

		return 1
	}

	// Files the capabilities create are world-readable like the ones the daemon creates, so a
	// capability can be moved between the two without a state file becoming unreadable.
	syscall.Umask(0o022)

	// A closed ssh port is closed again after a reboot. A failure is logged and never stops the
	// applier: the other capabilities it hosts must still work.
	if instance.hosted[sshAccessCapability] {
		if err := sshaccess.Restore(context.Background(), sshAccessConfig()); err != nil {
			log.Printf("applier: closing the ssh port again: %v", err)
		}
	}

	if err := os.Remove(instance.socket); err != nil && !errors.Is(err, os.ErrNotExist) {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: removing the old socket: %v\n", err)

		return 1
	}

	listener, err := net.Listen("unix", instance.socket)
	if err != nil {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: listening on %s: %v\n", instance.socket, err)

		return 1
	}

	// The socket is the daemon's alone; the peer credentials are checked on every connection too.
	if err := os.Chmod(instance.socket, 0o600); err != nil {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: socket mode: %v\n", err)

		return 1
	}

	if err := os.Chown(instance.socket, int(uid), -1); err != nil {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: socket owner: %v\n", err)

		return 1
	}

	// A node not enrolled since signed operations exist has no keys yet and refuses every signed
	// operation (root's unsigned self-tests still work); a keys file that is there but wrong stops
	// the applier, so it is noticed instead of quietly refusing everything.
	if _, err := protocol.LoadOperationKeys(protocol.OperationKeysPath); err != nil && !errors.Is(err, protocol.ErrNoOperationKeys) {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: %v\n", err)

		return 1
	}

	// The same for the result key: without one every signed operation is refused, a broken one
	// stops the applier.
	if _, err := protocol.LoadResultKey(protocol.ResultKeyPath); err != nil && !errors.Is(err, protocol.ErrNoResultKey) {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: %v\n", err)

		return 1
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	server := &applier.Server{
		Handler:          dispatchHosted,
		Hosted:           instance.hosted,
		AllowedUIDs:      []uint32{uint32(uid)},
		OperationTimeout: instance.timeout,
		ResultKey: func() (ed25519.PrivateKey, error) {
			return protocol.LoadResultKey(protocol.ResultKeyPath)
		},
		Verifier: &applier.Verifier{
			Keys: func() (protocol.OperationKeys, error) {
				return protocol.LoadOperationKeys(protocol.OperationKeysPath)
			},
			NodeID: func() (string, error) {
				_, nodeUUID, _, _ := readDaemonConfig(daemonConfigPath)

				return nodeUUID, nil
			},
			Replay:   &replay.Store{Path: replayStorePath(instance.name)},
			Validate: catalog.ValidatePayload,
		},
		Logf: func(format string, args ...any) {
			fmt.Fprintf(os.Stderr, format+"\n", args...)
		},
	}

	if err := server.Serve(ctx, listener); err != nil {
		fmt.Fprintf(os.Stderr, "lesta-agent applier: %v\n", err)

		return 1
	}

	return 0
}

// runServiceHelper serves the service helper's socket until it is told to stop: the one process
// the sandboxed appliers ask to reload or restart a service (internal/servicehelper). It returns
// the process exit code.
func runServiceHelper() int {
	if os.Geteuid() != 0 {
		fmt.Fprintln(os.Stderr, "lesta-agent service-helper: must run as root")

		return 1
	}

	if err := os.Remove(servicehelper.SocketPath); err != nil && !errors.Is(err, os.ErrNotExist) {
		fmt.Fprintf(os.Stderr, "lesta-agent service-helper: removing the old socket: %v\n", err)

		return 1
	}

	// Root alone may connect: the socket is made 0600 from the start.
	old := syscall.Umask(0o177)
	l, err := net.Listen("unix", servicehelper.SocketPath)
	syscall.Umask(old)

	if err != nil {
		fmt.Fprintf(os.Stderr, "lesta-agent service-helper: listening on %s: %v\n", servicehelper.SocketPath, err)

		return 1
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()

	server := &servicehelper.Server{PeerUID: peercred.UID, Logf: log.Printf}

	if err := server.Serve(ctx, l); err != nil {
		fmt.Fprintf(os.Stderr, "lesta-agent service-helper: %v\n", err)

		return 1
	}

	return 0
}

// runServiceClient is "lesta-agent service <action> <unit>": what a capability in a sandboxed
// applier runs where it used to run systemctl. It asks the service helper, prints what systemctl
// printed and returns its exit code. On a node whose installer has not set the helper up yet (the
// binary was upgraded from the panel, the units are still the old ones and can reach systemd) it
// runs systemctl itself, as before.
func runServiceClient(args []string) int {
	if len(args) != 2 {
		fmt.Fprintln(os.Stderr, "usage: lesta-agent service <action> <unit>")

		return 2
	}

	action, unit := args[0], args[1]

	if !servicehelper.Allowed(action, unit) {
		fmt.Fprintf(os.Stderr, "lesta-agent service: %s on %s is not allowed\n", action, unit)

		return 126
	}

	ctx, cancel := context.WithTimeout(context.Background(), servicehelper.ActionTimeout+15*time.Second)
	defer cancel()

	res, err := servicehelper.Ask(ctx, servicehelper.SocketPath, servicehelper.Request{Action: action, Unit: unit})
	if errors.Is(err, servicehelper.ErrNoHelper) {
		return runSystemctlDirectly(ctx, action, unit)
	}

	if err != nil {
		fmt.Fprintf(os.Stderr, "lesta-agent service: %v\n", err)

		return 1
	}

	_, _ = os.Stdout.WriteString(res.Output)

	if res.Error != "" {
		fmt.Fprintf(os.Stderr, "lesta-agent service: %s\n", res.Error)
	}

	return res.Code
}

// runSystemctlDirectly is the client's way on a node without the helper.
func runSystemctlDirectly(ctx context.Context, action, unit string) int {
	args := []string{action, "--", unit}
	if action == "state" {
		args = []string{"show", "--property=ActiveState", "--value", "--", unit}
	}

	cmd := exec.CommandContext(ctx, "/usr/bin/systemctl", args...) //nolint:gosec // allow-listed action and unit
	cmd.Stdout, cmd.Stderr = os.Stdout, os.Stderr

	var exit *exec.ExitError

	switch err := cmd.Run(); {
	case errors.As(err, &exit):
		return exit.ExitCode()
	case err != nil:
		fmt.Fprintf(os.Stderr, "lesta-agent service: %v\n", err)

		return 127
	}

	return 0
}

// effectiveTimeout is how long an instance works on one operation: its own timeout, or the
// applier's default when the registry gives none. The daemon waits a minute longer than this, so a
// zero here once meant it gave up after one minute on work allowed to take ten (audit A-38).
func effectiveTimeout(configured time.Duration) time.Duration {
	if configured <= 0 {
		return applier.DefaultOperationTimeout
	}

	return configured
}
