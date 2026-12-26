// Command lesta-agent is a one-shot stdin/stdout envelope pipe, not a daemon:
// it reads exactly one OperationEnvelope from stdin, applies it, and writes
// exactly one ResultEnvelope to stdout, then exits. This matches the phase's
// explicit scope: no network transport (HTTP/gRPC server, mTLS enrollment)
// exists yet between Laravel and a running agent; that is out of scope for
// this phase.
//
// Eleven capabilities are wired up: web.nginx.v1, dns.bind9.v1,
// web.apache.v1, web.php-fpm.v1, tls.acme.v1, database.tenant.v1,
// scheduler.account-cron.v1, system.account-identity.v1, mail.smtp-imap.v1,
// backup.encrypted-artifacts.v1, and metrics.usage.v1.
//
// A third CLI mode, "daemon", is a genuinely long-running process (unlike
// the one-shot envelope pipe and the "cron-run" wrapper mode): it heartbeats
// this node's own liveness and capability presence to the control plane and
// reports cron execution history, over plain bearer-token auth against
// Laravel's own already-terminated HTTPS. See internal/daemon's own package
// doc comment.
package main

import (
	"context"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"strings"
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
	"github.com/mikho/LESta/agent/internal/capability/phpfpm"
	"github.com/mikho/LESta/agent/internal/daemon"
	"github.com/mikho/LESta/agent/internal/protocol"
	"github.com/mikho/LESta/agent/internal/registry"
)

const (
	webNginxCapability       = "web.nginx.v1"
	dnsBind9Capability       = "dns.bind9.v1"
	webApacheCapability      = "web.apache.v1"
	webPhpFpmCapability      = "web.php-fpm.v1"
	tlsAcmeCapability        = "tls.acme.v1"
	serviceControlCapability = "node.service-control.v1"
	// serviceUninstallCapability removes one LESta service from the node (the maintenance applier).
	serviceUninstallCapability = "node.service-uninstall.v1"

	// sshAccessCapability opens and closes the node's ssh port (the maintenance applier).
	sshAccessCapability = "node.ssh-access.v1"

	// agentUpgradeCapability replaces this binary with a newer release signed by a pinned release key
	// (the maintenance applier).
	agentUpgradeCapability = "node.agent-upgrade.v1"

	// operationKeysCapability replaces the operation keys the node pins, signed by one it already
	// pins (the maintenance applier).
	operationKeysCapability = "node.operation-keys.v1"

	// daemonConfigPath is the node's identity and panel address, written at enrollment.
	daemonConfigPath         = "/etc/lesta/agent/daemon-config.json"
	databaseTenantCapability = "database.tenant.v1"
	// databaseControlPlaneCapability has no Go capability dispatch case at
	// all (it is this application's own database, not a capability the
	// agent manages on a tenant's behalf, per mariadb/install.sh's own doc
	// comment) -- named here only so backupProductionConfig's own
	// DatabaseDumpSockets map never inlines a bare string literal, matching
	// every other capability name in this block.
	databaseControlPlaneCapability     = "database.control-plane.v1"
	schedulerCronCapability            = "scheduler.account-cron.v1"
	systemAccountIdentityCapability    = "system.account-identity.v1"
	mailSmtpImapCapability             = "mail.smtp-imap.v1"
	backupEncryptedArtifactsCapability = "backup.encrypted-artifacts.v1"
	metricsUsageCapability             = "metrics.usage.v1"
	filesManagerCapability             = "files.manager.v1"
	// adminerCapability has no Go capability dispatch case at all, the same
	// reasoning as nginx/php-fpm/mariadb's own OS-level package installs:
	// .install/services/adminer/install.sh IS the install step (vendoring
	// adminer.php plus a first-party login plugin, a dedicated system user,
	// and a dedicated node-wide PHP-FPM pool), never something dispatched
	// via OperationEnvelope. Named here only so CapabilityStateRoots below
	// never inlines a bare string literal, matching every other capability.
	adminerCapability = "tools.adminer.v1"
	// webmailCapability has no Go dispatch case either, for the identical
	// reason as adminerCapability: .install/services/webmail/install.sh is
	// the whole install step (vendored Roundcube plus a dedicated pool).
	webmailCapability = "mail.webmail.v1"

	// mailAntivirusCapability and mailAntispamCapability are the optional
	// scanners .install/services/mail/install.sh adds with --antivirus and
	// --antispam (ClamAV alone is about 1 GB of memory, so neither is on by
	// default). No dispatch case: the mail capability already renders the
	// per-domain lists Exim reads; these only report that the scanner is
	// there, so the panel offers the per-domain switch where it works.
	mailAntivirusCapability = "mail.antivirus.v1"
	mailAntispamCapability  = "mail.antispam.v1"

	// webProfilePath is the one shared artifact both apache/install.sh and
	// nginx/install.sh's own --web-server both orchestration write: a single
	// trimmed line ("apache" or "both"). apacheProductionConfig reads it at
	// process start to pick Apache's own rendered-vhost listen port.
	webProfilePath = "/etc/lesta/web-profile"

	// agentVersion is this binary's own build version, reported verbatim in
	// every enrollment and heartbeat request. Bumped by hand alongside a
	// real release, together with the artifact version in
	// .install/services/node-health/manifest.json; not derived from git
	// describe or similar, matching this project's own preference for
	// explicit, reviewable literals over build-time magic.
	agentVersion = "1.0.105"
)

func main() {
	// "cron-run <resource_id> <run_as>" is a distinct CLI invocation shape,
	// never an OperationEnvelope read from stdin: this is the wrapper cron
	// itself execs on schedule (see internal/capability/cron's own package
	// doc comment), not a call from the Laravel-facing provisioning
	// pipeline. It must be checked before the normal run(os.Stdin,
	// os.Stdout) path, which never looks at os.Args at all. run_as is the
	// same value already named in the crontab line's own user-column (see
	// internal/capability/cron/capability.go's own renderFragment doc
	// comment on why it is repeated here as an explicit argument).
	if len(os.Args) >= 4 && os.Args[1] == "cron-run" {
		os.Exit(cron.RunJob(cronProductionConfig(), os.Args[2], os.Args[3]))
	}

	// There are no root-only helper modes here. The root-only work they used to do, run through
	// sudo, is done by the root applier (see applier.go); the unprivileged daemon has no sudo rule
	// and the binary no mode that would use one.

	// "capabilities" prints the registry as docs/protocol/capabilities.json holds it.
	if len(os.Args) == 2 && os.Args[1] == "capabilities" {
		_, _ = os.Stdout.Write(registry.JSON())

		return
	}

	// "version" prints the build version and exits: the upgrade capability runs a downloaded binary
	// with it before installing that binary.
	if len(os.Args) == 2 && os.Args[1] == "version" {
		fmt.Println(agentVersion)
		os.Exit(0)
	}

	// "result-key" creates the node's result key when it has none and prints its public half in
	// hex; the installer runs it as root and sends that to the panel at enrollment.
	if len(os.Args) == 2 && os.Args[1] == "result-key" {
		publicKey, err := protocol.EnsureResultKey(protocol.ResultKeyPath)
		if err != nil {
			fmt.Fprintln(os.Stderr, "lesta-agent result-key:", err)
			os.Exit(1)
		}

		fmt.Println(hex.EncodeToString(publicKey))
		os.Exit(0)
	}

	// "rollback-units" writes and enables lesta-agent-rollback.timer and its service; the installer
	// runs it as root after installing the binary.
	if len(os.Args) == 2 && os.Args[1] == "rollback-units" {
		if err := agentupgrade.EnsureRollbackUnits("", nil); err != nil {
			fmt.Fprintln(os.Stderr, "lesta-agent rollback-units:", err)
			os.Exit(1)
		}

		os.Exit(0)
	}

	// "update-check" keeps or rolls back an upgrade waiting for its confirmation. The rollback
	// timer runs it from the previous binary, as root.
	if len(os.Args) == 2 && os.Args[1] == "update-check" {
		checker := agentupgrade.Checker{BinaryPath: agentBinaryPath, MarkerPath: agentupgrade.MarkerPath, ConfirmPath: agentupgrade.ConfirmPath}
		if _, err := checker.Run(); err != nil {
			fmt.Fprintln(os.Stderr, "lesta-agent update-check:", err)
			os.Exit(1)
		}

		os.Exit(0)
	}

	// "daemon" is a distinct, genuinely long-running CLI invocation shape,
	// never an OperationEnvelope read from stdin: this is the process
	// .install/lib/daemon.sh's own systemd unit execs and supervises, not a
	// call from the Laravel-facing provisioning pipeline.
	if len(os.Args) >= 2 && os.Args[1] == "daemon" {
		os.Exit(daemon.Run(daemonProductionConfig()))
	}

	// "applier" is the root process the daemon hands privileged capabilities to over a unix
	// socket (see internal/applier); the lesta-applier systemd unit execs it.
	if len(os.Args) >= 2 && os.Args[1] == "applier" {
		instance := ""
		if len(os.Args) >= 3 {
			instance = os.Args[2]
		}

		os.Exit(runApplier(instance))
	}

	// "service-helper" is the small root service that reloads and restarts services for the
	// sandboxed appliers, and "service <action> <unit>" is how they ask it (applier.go).
	if len(os.Args) == 2 && os.Args[1] == "service-helper" {
		os.Exit(runServiceHelper())
	}

	if len(os.Args) >= 2 && os.Args[1] == "service" {
		os.Exit(runServiceClient(os.Args[2:]))
	}

	if err := run(os.Stdin, os.Stdout); err != nil {
		fmt.Fprintln(os.Stderr, "lesta-agent:", err)
		os.Exit(1)
	}
}

func run(stdin *os.File, stdout *os.File) error {
	var op protocol.OperationEnvelope

	dec := json.NewDecoder(stdin)
	dec.DisallowUnknownFields()

	if err := dec.Decode(&op); err != nil {
		return fmt.Errorf("decoding operation envelope from stdin: %w", err)
	}

	// The installers' self-tests build their envelopes in shell, which cannot write the canonical
	// serialization the digest covers, so this one-shot mode fills in a missing digest. The
	// daemon's own path never does: an operation from the panel without a matching digest is
	// rejected in dispatchOperation.
	if op.RequestDigest == "" {
		digest, err := protocol.RequestDigest(op)
		if err != nil {
			return fmt.Errorf("computing request_digest: %w", err)
		}

		op.RequestDigest = digest
	}

	result, err := dispatchOperation(context.Background(), op)
	if err != nil {
		return err
	}

	enc := json.NewEncoder(stdout)
	enc.SetIndent("", "  ")

	if err := enc.Encode(result); err != nil {
		return fmt.Errorf("encoding result envelope to stdout: %w", err)
	}

	return nil
}

// dispatchOperation selects the one capability op.Capability names and applies op against
// it. Shared by run's own one-shot stdin/stdout path and the daemon's own operations.go,
// so both routes to applying an OperationEnvelope pick a capability identically.
func dispatchOperation(ctx context.Context, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
	// An operation damaged on its way here is refused before anything is changed on the node. The
	// panel sees a rejected result and issues a fresh operation.
	if err := protocol.VerifyRequestDigest(op); err != nil {
		return requestDigestRejected(op, err), nil
	}

	// A capability an applier instance hosts is applied there, as root, and never in this process:
	// the daemon has no sudo rule and no write access to what the capability changes. The one-shot
	// stdin mode (run), which the installers' self-tests use, goes the same way, so a self-test proves
	// the path the daemon really takes.
	if instance, hosted := applierInstanceFor(op.Capability); hosted {
		// The client waits a little longer than the instance works, so the instance's own timeout
		// is the one that fires and reports.
		return applier.Remote{SocketPath: instance.socket, Timeout: instance.timeout + time.Minute}.Apply(ctx, op)
	}

	return dispatchDirect(ctx, op)
}

// dispatchSigned hands a signed operation to the applier instance that hosts capability, read
// from the unverified operation only to route it, and returns the result that instance signed.
// The instance checks everything, request_digest included, before anything runs. A capability no
// instance hosts goes to the default instance, which signs the rejection.
func dispatchSigned(ctx context.Context, signed protocol.SignedOperation, capability string) (protocol.SignedResult, error) {
	instance, hosted := applierInstanceFor(capability)
	if !hosted {
		instance = applierInstances[0]
	}

	return applier.Remote{SocketPath: instance.socket, Timeout: instance.timeout + time.Minute}.ApplySigned(ctx, signed)
}

// requestDigestRejected is the result for an operation whose request_digest does not match it.
func requestDigestRejected(op protocol.OperationEnvelope, err error) protocol.ResultEnvelope {
	field := "request_digest"

	return protocol.ResultEnvelope{
		ProtocolVersion:      op.ProtocolVersion,
		Capability:           op.Capability,
		ResourceID:           op.ResourceID,
		IdempotencyKey:       op.IdempotencyKey,
		CorrelationID:        op.CorrelationID,
		Status:               protocol.StatusRejected,
		ObservedStateVersion: 0,
		ObservedStateDigest:  "sha256:" + strings.Repeat("0", 64),
		GenerationID:         "none",
		Errors:               []protocol.ResultError{{Code: "request_digest_mismatch", Message: err.Error(), Field: &field}},
		CompletedAt:          time.Now().UTC(),
	}
}

// dispatchDirect applies op in this process, with this process's own privileges.
func dispatchDirect(ctx context.Context, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
	var capability protocol.Capability

	switch op.Capability {
	case webNginxCapability:
		capability = nginx.New(nginxProductionConfig())
	case dnsBind9Capability:
		capability = bind9.New(bind9ProductionConfig())
	case webApacheCapability:
		capability = apache.New(apacheProductionConfig())
	case webPhpFpmCapability:
		capability = phpfpm.New(phpFpmProductionConfig())
	case tlsAcmeCapability:
		capability = acme.New(acmeProductionConfig())
	case databaseTenantCapability:
		capability = mariadb.New(mariadbProductionConfig())
	case schedulerCronCapability:
		capability = cron.New(cronProductionConfig())
	case systemAccountIdentityCapability:
		capability = identity.New(identityProductionConfig())
	case mailSmtpImapCapability:
		capability = mail.New(mailProductionConfig())
	case backupEncryptedArtifactsCapability:
		capability = backup.New(backupProductionConfig())
	case metricsUsageCapability:
		capability = metrics.New(metricsProductionConfig())
	case filesManagerCapability:
		capability = files.New(filesManagerProductionConfig())
	default:
		return protocol.ResultEnvelope{}, fmt.Errorf("unsupported capability %q; this build only implements %q, %q, %q, %q, %q, %q, %q, %q, %q, %q, %q, and %q", op.Capability, webNginxCapability, dnsBind9Capability, webApacheCapability, webPhpFpmCapability, tlsAcmeCapability, databaseTenantCapability, schedulerCronCapability, systemAccountIdentityCapability, mailSmtpImapCapability, backupEncryptedArtifactsCapability, metricsUsageCapability, filesManagerCapability)
	}

	result, err := capability.Apply(ctx, op)
	if err != nil {
		return protocol.ResultEnvelope{}, fmt.Errorf("applying operation: %w", err)
	}

	return result, nil
}

// nginxProductionConfig points at the real, fixed host paths this phase's own
// ADR reconciliation settled on. Creating these paths (and nginx.conf's own
// `include /etc/nginx/lesta.d/*.conf;` line) is a bootstrap-installer
// precondition this phase's code requires, not something it creates itself.
//
// This is deliberately not configurable via environment variables or flags:
// NginxBinary is passed straight into an exec.Command call (see
// internal/capability/nginx/validate.go and reload.go), so making it
// externally overridable would let anything able to set this process's
// environment redirect a privileged exec to an arbitrary executable. The
// bootstrap installer's own self-test (.install/services/nginx/install.sh's
// bootstrap_node_health phase) proves this exact, unmodified binary works by
// running it against the real production paths after install_nginx has
// created them, using a disposable resource it creates and then deletes, not
// by parameterizing the binary itself.
func nginxProductionConfig() nginx.Config {
	return nginx.Config{
		LiveDir:        "/etc/nginx/lesta.d",
		AuthDir:        "/etc/lesta/nginx-auth",
		LogOwner:       "www-data",
		DocrootWebUser: "www-data",
		LogGroup:       "lesta",
		WafLogDir:      "/var/log/lesta/waf",
		StateRoot:      "/var/lib/lesta/nginx",
		NginxConfPath:  "/etc/nginx/nginx.conf",
		NginxBinary:    "nginx",
		// The real lesta-agent-daemon systemd unit runs as the
		// unprivileged lesta-agent user, confirmed directly deploying to
		// a real node: nginx -t/-s reload both refuse to open any real,
		// correctly root-protected TLS private key referenced anywhere
		// in the whole merged config -- not just this capability's own
		// fragment -- unless run as root. sudo routes both through this
		// same binary, scoped by .install/services/nginx/install.sh's
		// own sudoers rule.
		SudoBinary: "sudo",
		Port:       80,
		// AccountsRoot mirrors identityProductionConfig's own AccountsRoot
		// exactly (system.account-identity.v1's own chroot accounts
		// root): this capability computes each PHP-enabled domain's own
		// docroot from it, and also creates that one leaf directory
		// itself (see docroot.go), routed through AgentBinaryPath below
		// for the same root-requirement reason identityProductionConfig
		// already documents.
		AccountsRoot:    "/var/lib/lesta/web/accounts",
		AgentBinaryPath: "/var/lib/lesta/agent/bin/lesta-agent",
		// ProxyBackend: the fixed loopback address+port Apache listens on in
		// the "both" web profile (see apacheProductionConfig's own
		// apachePortForProfile), matching
		// .install/profiles/schema.json's own hardcoded backend port.
		// Harmless when unused (every web_template other than "apache-proxy"
		// never references it).
		ProxyBackend: "127.0.0.1:8080",
		// AcmeChallengeDir: the exact same path acmeProductionConfig's own
		// StateRoot+"/http-01" resolves to. Both this process's own
		// tls.acme.v1 dispatch (when invoked separately, for that
		// capability) and this nginx dispatch read this literal string
		// independently; there is no runtime negotiation between the two
		// capabilities, only this shared, hardcoded convention, the same
		// way apache/install.sh and nginx/install.sh coordinate over
		// /etc/lesta/web-profile.
		AcmeChallengeDir: "/var/lib/lesta/acme/http-01",
		// SSLPort: 443, the standard HTTPS port. Only ever referenced by a
		// rendered vhost once WebDomain has a real issued certificate (see
		// payload.go's own SSL.CertificatePath doc comment).
		SSLPort: 443,
		// LogDir: a dedicated LESta-owned directory, never the stock
		// /var/log/nginx (which combines every vhost's own traffic into one
		// file with no per-domain attribution). metrics.usage.v1 reads these
		// read-only (offset-tracked, never truncated by the agent itself;
		// logrotate's own copytruncate handles unbounded growth, see
		// nginx/install.sh's own logrotate.d fragment).
		LogDir: "/var/log/lesta/nginx",
	}
}

// bind9ProductionConfig points at the real, fixed host paths and binaries
// this phase's own ADR reconciliation settled on for dns.bind9.v1, mirroring
// nginxProductionConfig's own non-configurability rationale exactly:
// NamedCheckconfBinary and RndcBinary are passed straight into exec.Command
// calls (see internal/capability/bind9/validate.go and reload.go), so making
// them externally overridable would let anything able to set this process's
// environment redirect a privileged exec to an arbitrary executable.
//
// Nameservers is a real, production-meaningful default: these are the fixed,
// out-of-bailiwick nameserver FQDNs this node advertises as every zone's own
// NS set. The placeholder values below are structurally correct but not a
// real, resolvable pair of nameservers; an operator deploying this build for
// real DNS service must change them (and this build must be rebuilt to
// change them, per the same no-env-var-configurability principle as
// everything else in this file).
func bind9ProductionConfig() bind9.Config {
	return bind9.Config{
		LiveDir:              "/etc/bind/lesta.d",
		StateRoot:            "/var/lib/lesta/bind",
		NamedConfPath:        "/etc/bind/named.conf",
		NamedCheckconfBinary: "named-checkconf",
		RndcBinary:           "rndc",
		// The real lesta-agent-daemon systemd unit runs as the
		// unprivileged lesta-agent user, confirmed directly deploying
		// to a real node: rndc always needs to read
		// /etc/bind/rndc.key (bind:bind 0640) to authenticate its own
		// reload request, and lesta-agent is deliberately never added
		// to the bind group. sudo routes rndc through this same
		// binary, scoped by .install/services/bind9/install.sh's own
		// sudoers rule.
		SudoBinary:  "sudo",
		Port:        53,
		Nameservers: []string{"ns1.lesta-hosting.example.", "ns2.lesta-hosting.example."},
	}
}

// readWebProfile reads and trims webProfilePath's content, returning "" if
// the file is missing or unreadable -- the safe default, per
// apachePortForProfile: a node that was never bootstrapped through the
// "both" profile (or whose web-profile file is absent for any other reason)
// must never be treated as one.
func readWebProfile(path string) string {
	raw, err := os.ReadFile(path)
	if err != nil {
		return ""
	}

	return strings.TrimSpace(string(raw))
}

// apachePortForProfile maps a web-profile file's trimmed content to the port
// Apache's own rendered vhosts should listen on: "both" (Apache is a
// loopback-only backend behind nginx) gets 8080; anything else, including a
// missing/unreadable file's empty string, keeps the safe default of 80
// (Apache is the public listener, matching a bare, non-"both" install).
func apachePortForProfile(profile string) int {
	if profile == "both" {
		return 8080
	}

	return 80
}

// apacheListenIPForProfile returns the address Apache's vhosts bind: loopback in the "both"
// profile (apache/install.sh writes "Listen 127.0.0.1:8080" there and nginx proxies to it),
// otherwise empty, which means the address the panel sends.
func apacheListenIPForProfile(profile string) string {
	if profile == "both" {
		return "127.0.0.1"
	}

	return ""
}

// apacheSSLPortForProfile maps a web-profile file's trimmed content to the
// port Apache's own rendered SSL vhosts should listen on: "both" (Apache is a
// loopback-only backend behind nginx, which owns the public 443 listener
// itself) gets 0 -- suppressing the SSL vhost's Listen entirely, since Apache
// must never bind 443 itself in that profile -- anything else, including a
// missing/unreadable file's empty string, keeps the safe default of 443
// (Apache is the public listener, matching a bare, non-"both" install).
func apacheSSLPortForProfile(profile string) int {
	if profile == "both" {
		return 0
	}

	return 443
}

// apacheProductionConfig points at the real, fixed host paths and binary
// this phase's own plan settled on for web.apache.v1, mirroring
// nginxProductionConfig's and bind9ProductionConfig's own
// non-configurability rationale exactly: ApacheBinary is passed straight
// into exec.Command calls (see internal/capability/apache/validate.go and
// reload.go), so making it externally overridable would let anything able to
// set this process's environment redirect a privileged exec to an arbitrary
// executable.
//
// Port is read from webProfilePath at call time via
// apachePortForProfile(readWebProfile(...)): "both" (the loopback-backend
// profile) selects 8080, matching nginxProductionConfig's own hardcoded
// ProxyBackend; anything else (including a missing file, the safe default)
// keeps 80, Apache as the public listener. apache/install.sh and
// nginx/install.sh's own --web-server both orchestration are the only
// writers of that file; this function is the one and only place the
// profile-to-port mapping lives, and it is re-read on every process start
// (this binary is a one-shot stdin/stdout pipe, not a daemon, so "at call
// time" means "at every invocation").
//
// SSLPort is read the same way, via apacheSSLPortForProfile: 443 for a
// standalone apache profile, 0 (suppressing the SSL vhost's Listen
// entirely) for "both", where Apache must never bind 443 itself --
// nginx's own SSLPort in nginxProductionConfig owns that in the "both"
// profile. AcmeChallengeDir is the exact same literal path
// nginxProductionConfig's own AcmeChallengeDir resolves to (and
// acmeProductionConfig's own StateRoot+"/http-01" produces); both
// capabilities read this shared, hardcoded convention independently, the
// same way apache/install.sh and nginx/install.sh coordinate over
// /etc/lesta/web-profile.
//
// Env's six values are a researched reconstruction of Ubuntu/Debian's real
// /etc/apache2/envvars defaults (APACHE_RUN_USER/APACHE_RUN_GROUP=www-data,
// the standard pid/run/lock/log directories under /var/run and /var/log),
// which apache2ctl normally sources before exec'ing the real apache2 binary.
// Since this package execs apache2 directly, bypassing that wrapper script
// entirely (the same bypass nginxProductionConfig already makes for nginx's
// own service script), it must supply the same fixed values itself. These
// six literals are NOT yet hands-on-confirmed against a real Ubuntu box by
// this phase's own work (only researched against Debian/Ubuntu apache2
// packaging convention); the disposable test harness this phase's own test
// suite actually exercises never uses this function at all (it builds its
// own apache.Config with an empty Env, since its from-scratch synthetic
// config never references ${APACHE_...}), so CI's real-apache2 job is the
// first real exercise of these exact values and should be treated as the
// verification of this comment's own claim, not this comment itself.
func apacheProductionConfig() apache.Config {
	return apache.Config{
		LiveDir:          "/etc/apache2/lesta.d",
		StateRoot:        "/var/lib/lesta/apache",
		ApacheConfPath:   "/etc/apache2/apache2.conf",
		ApacheBinary:     "apache2",
		Port:             apachePortForProfile(readWebProfile(webProfilePath)),
		ListenIP:         apacheListenIPForProfile(readWebProfile(webProfilePath)),
		SSLPort:          apacheSSLPortForProfile(readWebProfile(webProfilePath)),
		AcmeChallengeDir: "/var/lib/lesta/acme/http-01",
		// LogDir: mirrors nginxProductionConfig's own LogDir exactly (see
		// that field's doc comment): a dedicated LESta-owned directory,
		// never Apache's own combined access.log.
		LogDir: "/var/log/lesta/apache",
		// The daemon runs as lesta-agent, which cannot signal the root-owned
		// apache2 master: an unprivileged `apache2 -k graceful` concludes
		// apache isn't running and tries to start a second instance
		// (AH00072, address already in use). Exactly the command
		// /etc/sudoers.d/lesta-apache allows.
		ReloadCommand: []string{"sudo", "/usr/bin/systemctl", "reload", "apache2"},
		// A PHP domain's docroot, created exactly as nginx creates it
		// (the same "nginx-ensure-docroot" sudo mode, which
		// /etc/sudoers.d/lesta-apache also allows): both web servers serve
		// the same AccountsRoot/<user>/domains/<id>/public.
		AccountsRoot: nginxProductionConfig().AccountsRoot,
		EnsureDocroot: func(username, resourceID string) error {
			return nginx.EnsureDocrootPrivileged(nginxProductionConfig(), username, resourceID)
		},
		Env: []string{
			"APACHE_RUN_USER=www-data",
			"APACHE_RUN_GROUP=www-data",
			"APACHE_PID_FILE=/var/run/apache2/apache2.pid",
			"APACHE_RUN_DIR=/var/run/apache2",
			"APACHE_LOCK_DIR=/var/lock/apache2",
			"APACHE_LOG_DIR=/var/log/apache2",
		},
	}
}

// phpFpmProductionConfig points at the real, fixed host paths
// .install/services/php-fpm/install.sh establishes: PoolBaseDir mirrors
// Ubuntu/ondrej packaging's own layout (/etc/php/<version>/fpm/pool.d,
// /etc/php/<version>/fpm/php-fpm.conf); SocketRoot must stay in lockstep
// with WebDomain::phpSocketPath()'s own identical, independently-computed
// formula on the Laravel side (see phpfpm.Config's own SocketRoot doc
// comment); AccountsRoot mirrors identityProductionConfig's own
// AccountsRoot exactly (system.account-identity.v1's own chroot accounts
// root -- this capability never writes there, only reads the convention
// to compute each domain's own open_basedir).
func phpFpmProductionConfig() phpfpm.Config {
	return phpfpm.Config{
		PoolBaseDir:  "/etc/php",
		AccountsRoot: "/var/lib/lesta/web/accounts",
		SocketRoot:   "/run/lesta-php",
		StateRoot:    "/var/lib/lesta/php-fpm",
		// The real lesta-agent-daemon systemd unit runs as the
		// unprivileged lesta-agent user: validate's own `php-fpm -t`
		// needs to read every other tenant's own pool config on this
		// node (not a secret this process should be trusted with
		// directly), and reload's own `systemctl reload php<version>-fpm`
		// needs root the same way every other systemd-unit mutation
		// this project execs does. sudo routes both through this same
		// binary, scoped by .install/services/php-fpm/install.sh's own
		// sudoers rule.
		SudoBinary: "sudo",
	}
}

// filesManagerProductionConfig points at the real, fixed AccountsRoot every
// per-domain docroot nests under, mirroring identityProductionConfig's own
// AccountsRoot exactly. AgentBinaryPath/SudoBinary route every real
// filesystem mutation through this same binary's own
// "files-manager-apply" CLI mode as root, scoped by
// .install/services/agent-daemon/install.sh's own sudoers rule.
func filesManagerProductionConfig() files.Config {
	return files.Config{
		AccountsRoot:    "/var/lib/lesta/web/accounts",
		SudoBinary:      "sudo",
		AgentBinaryPath: "/var/lib/lesta/agent/bin/lesta-agent",
		LogDirs:         []string{"/var/log/lesta/nginx", "/var/log/lesta/apache"},
	}
}

// acmeProductionConfig points at the real, fixed host path
// .install/services/acme/manifest.json's own owned_roots declares
// (/var/lib/lesta/acme). Unlike nginxProductionConfig/bind9ProductionConfig/
// apacheProductionConfig, there is no binary or env list to guard here at
// all: tls.acme.v1 never execs anything (see internal/capability/acme's own
// package doc comment), it only ever reads and writes plain files under this
// one root, so StateRoot is the only production value this capability needs.
func acmeProductionConfig() acme.Config {
	return acme.Config{
		StateRoot:        "/var/lib/lesta/acme",
		MailHostnamePath: "/etc/lesta/mail-hostname",
		MailKeyGroup:     "Debian-exim",
	}
}

// mariadbProductionConfig points at the real, fixed connection details and
// paths .install/services/mariadb/install.sh establishes for the tenant
// MariaDB instance (port 3307; control-plane MariaDB on 3306 is a separate,
// out-of-scope instance this capability never touches). MariaDBBinary is
// passed straight into an exec.Command call (see
// internal/capability/mariadb/exec.go's own runSQL), so -- mirroring every
// other capability's own *Binary field -- it is not configurable via
// environment variables or flags.
//
// DefaultsExtraFile points at the root-owned, 0600 ini install.sh writes
// carrying this capability's own dedicated admin account's credentials (see
// internal/capability/mariadb/config.go's own Config.DefaultsExtraFile doc
// comment for why this is the standard MariaDB mechanism for keeping
// credentials out of argv/env/`ps`, not a convenience). StateRoot is this
// capability's own generation-history bookkeeping root, deliberately
// distinct from the MariaDB server's own datadir (/var/lib/lesta/mariadb/
// tenant, owned and written by mariadbd itself as the `mysql` system user,
// never by this capability).
func mariadbProductionConfig() mariadb.Config {
	return mariadb.Config{
		Host:              "127.0.0.1",
		Port:              3307,
		MariaDBBinary:     "mariadb",
		DefaultsExtraFile: "/etc/lesta/mariadb-tenant-admin.cnf",
		StateRoot:         "/var/lib/lesta/mariadb/tenant-agent-state",
		// Remote access: the node hostname's certificate is copied from
		// tls.acme.v1's root into the files the tenant instance presents,
		// and the firewall's allow sets live in their own nft script, which
		// lesta-firewall.service loads again at boot. All three paths are
		// mariadb/install.sh's (TENANT_TLS_DIR) and lib/firewall.sh's
		// (FIREWALL_DB_REMOTE_PATH).
		AcmeCertsRoot:        "/var/lib/lesta/acme/certs",
		TLSDir:               "/var/lib/lesta/mariadb/tenant-tls",
		TLSGroup:             "mysql",
		FirewallElementsPath: "/etc/lesta/firewall/db-remote.nft",
		NftBinary:            "/usr/sbin/nft",
		// The tenant instance listens on loopback until a database user has
		// a remote host (mariadb/install.sh's TENANT_BIND_CONF).
		BindConfPath: "/var/lib/lesta/mariadb/tenant-conf/bind.cnf",
		// No SudoBinary: the defaults file is root:lesta 0640, so the daemon
		// runs the client as itself. The client can run shell commands, so it
		// must never be run as root.
	}
}

// cronProductionConfig points at the real, fixed host paths and identities
// .install/services/cron/install.sh establishes for scheduler.account-cron.v1,
// mirroring every other *ProductionConfig function's own non-configurability
// rationale: AgentBinaryPath is embedded verbatim into every crontab
// fragment's own scheduled line (see internal/capability/cron/capability.go's
// own renderFragment), so making it externally overridable would let
// anything able to set this process's environment redirect every future
// cron-run invocation to an arbitrary executable.
//
// AgentBinaryPath's literal value must stay in lockstep with
// .install/lib/agent.sh's own AGENT_BINARY_DEST and RunnerUser's literal
// value with .install/services/cron/install.sh's own creation of the
// lesta-cron system user.
func cronProductionConfig() cron.Config {
	return cron.Config{
		FragmentDir:     "/etc/cron.d",
		StateRoot:       "/var/lib/lesta/cron",
		RunnerUser:      "lesta-cron",
		AgentBinaryPath: "/var/lib/lesta/agent/bin/lesta-agent",
		// The real lesta-agent-daemon systemd unit runs as the
		// unprivileged lesta-agent user, confirmed directly deploying to
		// a real node: /etc/cron.d refuses to honor any fragment not
		// owned by root, and ensureAccountDir's own chown to a
		// tenant-specific group requires root too. sudo routes both
		// through this same binary's own cron-install-fragment/
		// cron-remove-fragment/cron-ensure-account-dir/cron-archive-state
		// CLI modes, scoped by .install/services/cron/install.sh's own
		// sudoers rule.
		SudoBinary:      "sudo",
		ExecutionsGroup: "lesta",
	}
}

// mailProductionConfig points at the real, fixed host paths and binaries
// this phase's own Mail Threat Model settled on for mail.smtp-imap.v1,
// mirroring every other capability's own non-configurability rationale:
// EximBinary/DoveadmBinary/DoveconfBinary/SievecBinary/OpensslBinary are
// each passed straight into an exec.Command call, so making any of them
// externally overridable would let anything able to set this process's
// environment redirect a privileged exec to an arbitrary executable.
//
// DovecotConfPath is the main `/etc/dovecot/dovecot.conf`, into which LESta's own
// `/etc/dovecot/lesta.conf` is `!include`d (mirroring nginx.conf's/named.conf's own real,
// operator-added include-line prerequisite). It is only used for `sievec -c`, which needs a
// complete config: Dovecot 2.4 requires dovecot_config_version and dovecot_storage_version,
// which only the package's own dovecot.conf sets (and refuses to have set a second time).
//
// EximStaticConfPath is NOT the same shape, despite looking parallel: it
// points straight at `/etc/exim4/exim4.conf` itself, not a separate
// LESta-owned file `.include`d from it. Exim's config format has exactly
// one `begin acl`/`begin routers`/`begin transports`/`begin authenticators`
// section each; Debian's default split-config assembly
// (`/etc/exim4/conf.d/*` -> `update-exim4.conf` -> `/var/lib/exim4/
// config.autogenerated`) already defines all four, so `.include`ing a
// second, separate ACL/router/transport/authenticator file into that would
// produce duplicate-section errors, not a working config. The mail
// installer (.install/services/mail/install.sh) resolves this by setting
// `dc_use_split_config='false'` and writing the complete config directly
// to exim4.conf itself -- confirmed by validate.go's own `exim -C
// EximStaticConfPath -bV` self-check, which validates a COMPLETE,
// self-contained config, exactly matching this shape (and exactly
// matching harness_test.go's own disposable-Exim proof, which was always a
// single combined file, not two).
//
// Reload is deliberately left at its own default (SIGHUP to EximPIDFile;
// `doveadm reload` for Dovecot) rather than a `systemctl reload` override:
// the mail installer enables real systemd units for both, but SIGHUP/
// doveadm reload work identically whether or not a unit file exists,
// matching every other capability's own reload-is-orthogonal-to-install
// precedent.
func mailProductionConfig() mail.Config {
	return mail.Config{
		EximStaticConfPath: "/etc/exim4/exim4.conf",
		VmailRoot:          "/var/lib/lesta/mail/vmail",
		EximDataDir:        "/etc/exim4/lesta.d/data",
		EximBinary:         "exim",
		EximPIDFile:        "/var/run/exim4/exim.pid",
		EximListenPort:     25,
		// Both reloads need root (the pid file sits in a Debian-exim-only
		// directory, and an unprivileged process can't signal a root-owned
		// Exim anyway), so the real unprivileged daemon routes them through
		// exactly the two commands .install/services/mail/install.sh's own
		// /etc/sudoers.d/lesta-mail grants.
		EximReloadCommand:    []string{"sudo", "/usr/bin/systemctl", "reload", "exim4"},
		DovecotReloadCommand: []string{"sudo", "/usr/bin/systemctl", "reload", "dovecot"},

		DovecotConfPath:   "/etc/dovecot/dovecot.conf",
		DovecotPasswdPath: "/etc/dovecot/lesta.d/passwd",
		DoveadmBinary:     "doveadm",
		DoveconfBinary:    "doveconf",

		SieveDir:     "/var/lib/lesta/mail/sieve",
		SievecBinary: "sievec",

		DKIMKeyRoot:   "/var/lib/lesta/mail/dkim",
		OpensslBinary: "openssl",

		StateRoot: "/var/lib/lesta/mail",
	}
}

// backupProductionConfig points at the real, fixed host paths this phase's
// own Backups design decision settled on for backup.encrypted-artifacts.v1.
// ArtifactsRoot is .install/services/backups/manifest.json's own owned
// root. StateRoots covers rendered config-plane state (nginx/apache/bind9/
// mail/cron) plus database.tenant.v1's own small, redacted generation-
// history bookkeeping directory, each mirroring that capability's own
// *ProductionConfig StateRoot literal exactly -- deliberately never either
// database capability's own live MariaDB data directory, since a raw
// filesystem copy of a running InnoDB data directory, taken with no FLUSH
// TABLES WITH READ LOCK / consistent snapshot / mysqldump step around it, is
// not a safe backup (ongoing writes can leave it internally inconsistent on
// restore). DatabaseDumpSockets is the real, safe mechanism for those two
// instead: a real mysqldump/mariadb-dump against each instance's own real
// unix socket (root-authenticated via unix_socket auth, the same mechanism
// this project's own installer health checks already use), matching the
// exact real socket paths mariadb/install.sh's own TENANT_SOCKET/
// CONTROL_PLANE_SOCKET constants define.
func backupProductionConfig() backup.Config {
	return backup.Config{
		ArtifactsRoot: "/var/lib/lesta/backups",
		StateRoots: map[string]string{
			webNginxCapability:       "/var/lib/lesta/nginx",
			webApacheCapability:      "/var/lib/lesta/apache",
			dnsBind9Capability:       "/var/lib/lesta/bind",
			mailSmtpImapCapability:   "/var/lib/lesta/mail",
			schedulerCronCapability:  "/var/lib/lesta/cron",
			databaseTenantCapability: "/var/lib/lesta/mariadb/tenant-agent-state",
		},
		DatabaseDumpSockets: map[string]string{
			databaseTenantCapability:       "/run/mysqld/mysqld.tenant.sock",
			databaseControlPlaneCapability: "/run/mysqld/mysqld.sock",
		},
		// The read-only backup accounts the mariadb installer creates on each instance, and the
		// tenant administrator used to load a per-account database. A whole-node restore logs in as
		// the restore account.
		DatabaseDumpDefaults: map[string]string{
			databaseTenantCapability:       "/etc/lesta/mariadb-backup-tenant.cnf",
			databaseControlPlaneCapability: "/etc/lesta/mariadb-backup-control-plane.cnf",
		},
		DatabaseRestoreDefaults: map[string]string{
			databaseTenantCapability:       "/etc/lesta/mariadb-restore-tenant.cnf",
			databaseControlPlaneCapability: "/etc/lesta/mariadb-restore-control-plane.cnf",
		},
		TenantRestoreDefaults: "/etc/lesta/mariadb-tenant-admin.cnf",
		TenantRestorePort:     3307,
		VMailRoot:             "/var/lib/lesta/mail/vmail",
		// AccountsRoot backs per-account backups (the same chroot accounts
		// root the files and nginx capabilities use).
		AccountsRoot: "/var/lib/lesta/web/accounts",
		// A storage endpoint on a private address is only allowed when an
		// administrator has opted in (see backup.Config.AllowPrivateStorage).
		AllowPrivateStorage: fileExists("/etc/lesta/backup-allow-private-storage"),
		// A download's upload address and an import's source address must be on the panel
		// this node enrolled with (daemon-config.json), whatever host a payload names.
		ControlPlaneURL: backupControlPlaneURL(),
		// The real lesta-agent-daemon systemd unit runs as the
		// unprivileged lesta-agent user, confirmed directly
		// deploying to a real node: dumpSocket's/restoreSocket's own
		// unix_socket auth authenticates by checking the *OS* user
		// is literally "root", which lesta-agent never is. sudo
		// routes both through this same binary, scoped by
		// .install/services/backups/install.sh's own sudoers rule.
		SudoBinary: "sudo",
		// AgentBinaryPath, used together with SudoBinary, lets the
		// archive step re-invoke this same binary's own
		// "cron-archive-state" CLI mode as root when archiving
		// scheduler.account-cron.v1: found directly deploying to a
		// real node -- StateRoot/accounts/<run_as> is deliberately
		// root:<run_as> mode 2750 (see cron package's own
		// ensureAccountDir doc comment), never readable by the
		// shared lesta group lesta-agent itself runs as, so a direct
		// walk from this process can never read real tenant cron job
		// content. Must stay in lockstep with .install/lib/agent.sh's
		// own AGENT_BINARY_DEST.
		AgentBinaryPath: "/var/lib/lesta/agent/bin/lesta-agent",
	}
}

// metricsProductionConfig points at the real, fixed host paths this phase's
// own statistics design settled on for metrics.usage.v1: the exact same
// NginxLogDir/ApacheLogDir literals nginxProductionConfig's/
// apacheProductionConfig's own LogDir fields resolve to, the exact same
// VmailRoot mailProductionConfig's own SieveDir/DKIMKeyRoot sibling
// directory resolves to (see .install/services/mail/install.sh's own
// VMAIL_HOME), and the exact same MariaDBHost/MariaDBPort
// mariadbProductionConfig's own tenant instance targets -- but connected to
// with each request's own per-database stats_user/stats_password (see
// dbsize.go), never mariadbProductionConfig's own tenant-admin
// DefaultsExtraFile.
func metricsProductionConfig() metrics.Config {
	return metrics.Config{
		NginxLogDir:     "/var/log/lesta/nginx",
		ApacheLogDir:    "/var/log/lesta/apache",
		VmailRoot:       "/var/lib/lesta/mail/vmail",
		MariaDBHost:     "127.0.0.1",
		MariaDBPort:     3307,
		MariaDBBinary:   "mariadb",
		OffsetStateRoot: "/var/lib/lesta/statistics/offsets",
	}
}

// identityProductionConfig points at the real useradd/userdel/id/sshd
// binaries and paths system.account-identity.v1 execs against and renders
// into. Mirroring every other capability's own *Binary field: these are
// fixed, non-configurable literals, not environment overrides.
//
// SftpConfigDir sits one level below /etc/ssh/sshd_config.d itself (rather
// than directly in it, the way nginx's LiveDir sits directly under
// /etc/nginx): Ubuntu 24.04/26.04's own stock sshd_config already ships
// `Include /etc/ssh/sshd_config.d/*.conf`, so a one-time, LESta-owned static
// file at /etc/ssh/sshd_config.d/00-lesta.conf (written once by this node's
// own agent-daemon installer, not by this capability) is what actually
// nests a second `Include .../lesta.d/*.conf` beneath it -- unlike nginx/
// bind9/apache, no manual operator edit to a file LESta doesn't own is ever
// needed, since dropping a brand-new file under an already-included
// directory requires no edit to sshd_config itself at all. SshdConfigPath
// deliberately does NOT point at the real top-level /etc/ssh/sshd_config
// (that file only Includes /etc/ssh/sshd_config.d/*.conf, matching every
// dropped-in *.conf generically, not specifically SftpConfigDir) -- it
// points at 00-lesta.conf itself instead, the one file that actually
// carries the `Include <SftpConfigDir>/*.conf` line validate.go's own
// buildSyntheticConfig scans for and rewrites. Found deploying to a real
// node: pointing this at the real top-level file, as its own name
// suggests, made every real create/update fail with "has no Include ...
// line" -- see Config's own SshdConfigPath doc comment for the full story.
func identityProductionConfig() identity.Config {
	return identity.Config{
		UseraddBinary:     "useradd",
		UserdelBinary:     "userdel",
		IDBinary:          "id",
		AccountsRoot:      "/var/lib/lesta/web/accounts",
		SftpConfigDir:     "/etc/ssh/sshd_config.d/lesta.d",
		AuthorizedKeysDir: "/etc/lesta/sftp/authorized_keys",
		StateRoot:         "/var/lib/lesta/identity",
		SshdBinary:        "sshd",
		SshdConfigPath:    "/etc/ssh/sshd_config.d/00-lesta.conf",
		Port:              22,
		ReloadCommand:     []string{"systemctl", "reload", "ssh"},
		// The real lesta-agent-daemon systemd unit runs as the
		// unprivileged lesta-agent user, confirmed directly deploying to
		// a real node: useradd/userdel always require root (they write
		// /etc/passwd/etc/shadow/etc/group directly; there is no
		// file-permission fix, only running the process itself as root).
		// sudo routes both through this same binary, scoped by
		// .install/services/agent-daemon/install.sh's own sudoers rule.
		SudoBinary: "sudo",
		// AgentBinaryPath, used together with SudoBinary, lets
		// ensureChrootTreePrivileged re-invoke this same binary's own
		// "identity-ensure-chroot-tree" CLI mode as root: found directly
		// deploying to a real node -- ensureChrootTree's own
		// os.MkdirAll/os.Chown calls (privileged.go) require real root
		// too, the same way useradd/userdel do, but sudo can only wrap a
		// separate exec.Command invocation, never an in-process Go
		// syscall. Must stay in lockstep with .install/lib/agent.sh's own
		// AGENT_BINARY_DEST.
		AgentBinaryPath: "/var/lib/lesta/agent/bin/lesta-agent",
	}
}

// daemonProductionConfig points at the real, fixed host paths
// .install/services/agent-daemon/install.sh establishes for agent.daemon.v1.
// Unlike every capability's own *ProductionConfig function, there is no
// binary to guard against an environment-driven exec-target hijack here:
// this mode makes only outbound HTTP requests. What IS fixed for the same
// underlying reason (nothing about this daemon's own identity or reporting
// targets should be attacker-adjustable via environment) is ConfigPath and
// CredentialPath: both are root-owned, fixed locations the installer alone
// writes, read once at process start.
//
// ControlPlaneURL/NodeUUID/HeartbeatInterval/ProtocolVersion are read from
// ConfigPath (a small JSON file .install/lib/daemon.sh's own
// daemon_write_config writes at enrollment time), not hardcoded here,
// because unlike every other *ProductionConfig function's own literals
// (binaries, filesystem paths fixed by this project's own packaging
// convention), the control-plane URL and node identity are inherently
// per-deployment, per-node values with no single correct compiled-in
// default.
//
// CapabilityStateRoots's fourteen literal values must stay in lockstep with
// nginxProductionConfig's/bind9ProductionConfig's/apacheProductionConfig's/
// phpfpmProductionConfig's/acmeProductionConfig's/mariadbProductionConfig's/
// cronProductionConfig's/mailProductionConfig's own StateRoot fields,
// backupProductionConfig's own ArtifactsRoot field above, and
// filesManagerProductionConfig's own StateRoot field (files.manager.v1 has
// no config to generate, so /var/lib/lesta/files-manager exists purely as
// a presence marker, created by agent-daemon/install.sh's own apply step
// rather than a dedicated leaf-service installer -- found missing from
// this map entirely during a real node's first files.manager.v1 deploy,
// the exact same class of gap webPhpFpmCapability was already silently
// carrying since web.php-fpm.v1 shipped). adminerCapability carries the
// identical "no config to generate" shape: /var/lib/lesta/adminer exists
// purely as a presence marker too, created by its own dedicated
// .install/services/adminer/install.sh (unlike files.manager.v1, Adminer
// does have a leaf-service installer of its own, since it vendors real
// artifacts and owns a dedicated system user/pool nothing else shares).
// webmailCapability (/var/lib/lesta/webmail) is the same shape, created by
// .install/services/webmail/install.sh. mailAntivirusCapability and
// mailAntispamCapability (/var/lib/lesta/mail-antivirus, -antispam) are
// markers the mail installer creates only with --antivirus/--antispam.
// This function never invokes those capabilities, it only os.Stats their
// fixed StateRoot to report presence. metricsUsageCapability and
// systemAccountIdentityCapability are
// deliberately absent: neither has a singular, node-wide "installed" state
// root at all (metrics has no standalone install.sh, built entirely into
// nginx/apache/mariadb's own installers; identity is created lazily per
// tenant account, never a single node-wide install) -- see
// App\Enums\NodeCapabilityType::supportsStatusTracking() on the Laravel
// side, which this map's own coverage must stay in sync with.
func daemonProductionConfig() daemon.Config {
	const (
		configPath     = daemonConfigPath
		credentialPath = "/etc/lesta/agent/node-credential"
	)

	controlPlaneURL, nodeUUID, protocolVersion, heartbeatSeconds := readDaemonConfig(configPath)

	return daemon.Config{
		ControlPlaneURL:   controlPlaneURL,
		NodeUUID:          nodeUUID,
		CredentialPath:    credentialPath,
		ConfigPath:        configPath,
		HeartbeatInterval: time.Duration(heartbeatSeconds) * time.Second,
		// FileOpsPollInterval: 2 seconds, a fixed production value never
		// read from daemon-config.json (unlike HeartbeatInterval, this
		// lane is never adjusted by a server response) -- tight enough
		// for an interactive file browser to feel responsive, loose
		// enough not to meaningfully compete with the general heartbeat
		// loop's own traffic.
		FileOpsPollInterval: 2 * time.Second,
		ProtocolVersion:     protocolVersion,
		AgentVersion:        agentVersion,
		Dispatch:            dispatchSigned,
		// Both from internal/registry: a backup or restore runs for up to its instance's three
		// hours while the heartbeat keeps going, and the upgrade restarts this daemon three
		// seconds after it answers.
		LongRunning:  registry.LongRunning(),
		ReportAtOnce: registry.ReportAtOnce(),
		OperationKeys: func() (protocol.OperationKeys, error) {
			return protocol.LoadOperationKeys(protocol.OperationKeysPath)
		},
		CronStateRoot: "/var/lib/lesta/cron",
		// /var/lib/lesta/agent itself is 0750 root:lesta; the daemon's own
		// lesta-agent identity is only ever a group member there, never the
		// owner, so its own writable watermark file must live in the nested
		// daemon-state subdirectory the installer creates specifically for
		// this (see .install/services/agent-daemon/install.sh).
		WatermarkPath: "/var/lib/lesta/agent/daemon-state/cron-execution-watermark.json",
		CapabilityStateRoots: map[string]string{
			webNginxCapability:                 "/var/lib/lesta/nginx",
			dnsBind9Capability:                 "/var/lib/lesta/bind",
			webApacheCapability:                "/var/lib/lesta/apache",
			webPhpFpmCapability:                "/var/lib/lesta/php-fpm",
			tlsAcmeCapability:                  "/var/lib/lesta/acme",
			databaseTenantCapability:           "/var/lib/lesta/mariadb/tenant-agent-state",
			schedulerCronCapability:            "/var/lib/lesta/cron",
			mailSmtpImapCapability:             "/var/lib/lesta/mail",
			backupEncryptedArtifactsCapability: "/var/lib/lesta/backups",
			filesManagerCapability:             "/var/lib/lesta/files-manager",
			adminerCapability:                  "/var/lib/lesta/adminer",
			webmailCapability:                  "/var/lib/lesta/webmail",
			mailAntivirusCapability:            "/var/lib/lesta/mail-antivirus",
			mailAntispamCapability:             "/var/lib/lesta/mail-antispam",
		},
		// The services behind each capability, reported up or down on the admin dashboard. A unit
		// that does not exist on this node (an unused PHP version, Apache on an nginx node) is
		// left out.
		CapabilityUnits: map[string][]string{
			webNginxCapability:       {"nginx"},
			webApacheCapability:      {"apache2"},
			dnsBind9Capability:       {"named"},
			webPhpFpmCapability:      {"php8.1-fpm", "php8.2-fpm", "php8.3-fpm", "php8.4-fpm", "php8.5-fpm"},
			databaseTenantCapability: {"mariadb@tenant"},
			schedulerCronCapability:  {"cron"},
			mailSmtpImapCapability:   {"exim4", "dovecot"},
			mailAntivirusCapability:  {"clamav-daemon", "clamav-freshclam"},
			mailAntispamCapability:   {"spamd", "spamassassin"},
		},
		PhpPoolBase: "/etc/php",
		CoreUnits:   []string{"lesta-applier", "lesta-applier-identity", "lesta-applier-tenant", "lesta-applier-backup", "lesta-firewall", "mariadb", "ssh"},
	}
}

// readDaemonConfig reads and parses daemon-config.json, written once by
// .install/services/agent-daemon/install.sh's own daemon_write_config at
// enrollment time. Falls back to a 60 second heartbeat interval if the
// file's own value is missing or non-positive, the same safe default the
// installer itself writes.
func readDaemonConfig(path string) (controlPlaneURL, nodeUUID, protocolVersion string, heartbeatSeconds int) {
	heartbeatSeconds = 60

	raw, err := os.ReadFile(path)
	if err != nil {
		return "", "", "1", heartbeatSeconds
	}

	var parsed struct {
		ControlPlaneURL          string `json:"control_plane_url"`
		NodeUUID                 string `json:"node_uuid"`
		ProtocolVersion          string `json:"protocol_version"`
		HeartbeatIntervalSeconds int    `json:"heartbeat_interval_seconds"`
	}

	if err := json.Unmarshal(raw, &parsed); err != nil {
		return "", "", "1", heartbeatSeconds
	}

	if parsed.HeartbeatIntervalSeconds > 0 {
		heartbeatSeconds = parsed.HeartbeatIntervalSeconds
	}

	protocolVersion = parsed.ProtocolVersion
	if protocolVersion == "" {
		protocolVersion = "1"
	}

	return parsed.ControlPlaneURL, parsed.NodeUUID, protocolVersion, heartbeatSeconds
}

// backupControlPlaneURL is the panel address from daemon-config.json, read the way the daemon
// reads it; empty when the file is missing, which makes the backup capability refuse every upload
// and import address.
func backupControlPlaneURL() string {
	controlPlaneURL, _, _, _ := readDaemonConfig(daemonConfigPath)

	return controlPlaneURL
}

// fileExists reports whether path exists.
func fileExists(path string) bool {
	_, err := os.Stat(path)

	return err == nil
}
