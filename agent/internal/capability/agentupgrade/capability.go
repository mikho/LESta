// Package agentupgrade implements node.agent-upgrade.v1: replacing the agent's own binary with a
// newer release, asked for in the panel. It runs in the "maintenance" applier (root, no sandbox).
//
// The panel is not trusted to decide what runs as root here. The operation itself is signed by
// the operation signer after an administrator confirmed it with a passkey; the binary must in
// addition be a release signed with an offline release key the node pins in
// /etc/lesta/applier/release-keys, written by the node installer from the repository. The node
// downloads the release's manifest, its signature and the binary from the panel host, and applies
// the binary only when the manifest is canonical, names the version asked for, is signed by a
// pinned key, and the binary has the manifest's size and sha256 and reports that version itself.
// After the swap the node pins the release keys the manifest lists, which is how release keys
// rotate.
//
// The swap keeps the previous binary as <binary>.previous, and a transient systemd timer restarts
// the agent's units onto the new binary after this result has been reported. The upgrade stays
// only when the new version confirms itself through the panel (see rollback.go): the panel sends a
// signed observe of this capability once the heartbeat reports the new version, and the new agent
// accepting it is the proof. Otherwise lesta-agent-rollback.timer restores the previous binary.
package agentupgrade

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/mikho/LESta/agent/internal/atomicfile"
	"github.com/mikho/LESta/agent/internal/idempotency"
	"github.com/mikho/LESta/agent/internal/protocol"
	"github.com/mikho/LESta/agent/internal/release"
)

const (
	// Component, Target and File are what this node asks a release manifest to be.
	Component = "agent"
	Target    = "linux-amd64"
	File      = "lesta-agent-linux-amd64"
)

var (
	pathPattern  = regexp.MustCompile(`^/agent/v1/agent-release$`)
	tokenPattern = regexp.MustCompile(`^[A-Za-z0-9._~+/=-]{20,200}$`)
)

// Config is the capability's configuration.
type Config struct {
	// BinaryPath is the installed agent binary (production: /var/lib/lesta/agent/bin/lesta-agent).
	BinaryPath string
	// KeysPath holds the release keys the node pins (production: release.KeysPath).
	KeysPath string
	// ControlPlaneURL is the panel's address; the download must come from its host over https.
	ControlPlaneURL string
	// CurrentVersion is the running agent's version.
	CurrentVersion string
	// LoadKeys reads the pinned release keys; nil uses release.LoadKeys, which requires a
	// root-owned file.
	LoadKeys func(path string) ([]ed25519.PublicKey, error)
	// Client fetches the release; nil means a client with a timeout that never follows redirects.
	Client *http.Client
	// AllowInsecureHTTP lets tests download from a plain http server.
	AllowInsecureHTTP bool
	// RunVersion runs a binary's "version" command; nil runs it for real.
	RunVersion func(ctx context.Context, binary string) (string, error)
	// Schedule arranges the restart onto the new binary after this result is reported; nil uses
	// systemd-run.
	Schedule func(binary, version string) error
	// MarkerPath and ConfirmPath are the upgrade marker and its confirmation (production:
	// MarkerPath and ConfirmPath).
	MarkerPath  string
	ConfirmPath string
	// UnitDir is where the rollback units are written; empty means /etc/systemd/system.
	UnitDir string
	// Systemctl runs systemctl; nil runs it for real.
	Systemctl func(args ...string) error
	// Now is the clock; nil means time.Now.
	Now func() time.Time
}

// observePayload is the panel's probe after an upgrade: the version it saw the heartbeat report.
type observePayload struct {
	Version string `json:"version"`
}

type payload struct {
	Version       string `json:"version"`
	ReleaseURL    string `json:"release_url"`
	DownloadToken string `json:"download_token"`
}

// AgentUpgradeCapability applies node.agent-upgrade.v1 operations.
type AgentUpgradeCapability struct {
	cfg      Config
	receipts *idempotency.Store
}

// New returns the capability.
func New(cfg Config) *AgentUpgradeCapability {
	if cfg.LoadKeys == nil {
		cfg.LoadKeys = release.LoadKeys
	}

	if cfg.RunVersion == nil {
		cfg.RunVersion = runVersion
	}

	if cfg.Schedule == nil {
		cfg.Schedule = func(binary, version string) error { return scheduleRestart(binary, version) }
	}

	if cfg.UnitDir == "" {
		cfg.UnitDir = rollbackUnitDir
	}

	if cfg.Systemctl == nil {
		cfg.Systemctl = runSystemctl
	}

	if cfg.Now == nil {
		cfg.Now = time.Now
	}

	return &AgentUpgradeCapability{cfg: cfg, receipts: idempotency.New()}
}

// Apply runs one update operation.
func (c *AgentUpgradeCapability) Apply(ctx context.Context, op protocol.OperationEnvelope) (protocol.ResultEnvelope, error) {
	if prior, ok := c.receipts.Lookup(op.IdempotencyKey); ok {
		if prior.Status == protocol.StatusApplied {
			prior.Status = protocol.StatusAlreadyApplied
		}

		return prior, nil
	}

	res := c.apply(ctx, op)
	c.receipts.Record(op.IdempotencyKey, res)

	return res, nil
}

// ValidationError is a well-formed payload rejection: the code and message of the rejected result.
type ValidationError struct {
	Code    string
	Message string
	Field   string
}

func (e *ValidationError) Error() string {
	return fmt.Sprintf("%s: %s (field=%s)", e.Code, e.Message, e.Field)
}

// ValidatePayload runs every check this capability makes on an operation's payload before it
// touches the system, and nothing that depends on the node: the pinned release keys, the running
// version and the download address's host and scheme are checked in Apply. The operation signer
// calls it before signing.
func ValidatePayload(operation protocol.Operation, resourceID string, raw json.RawMessage) error {
	if operation == protocol.OperationObserve {
		if _, verr := parseObserve(raw); verr != nil {
			return verr
		}

		return nil
	}

	p, verr := parsePayload(operation, raw)
	if verr != nil {
		return verr
	}

	if verr := checkShape(p); verr != nil {
		return verr
	}

	return nil
}

func parsePayload(operation protocol.Operation, raw json.RawMessage) (payload, *ValidationError) {
	if operation != protocol.OperationUpdate {
		return payload{}, &ValidationError{Code: "unsupported_operation", Message: fmt.Sprintf("operation %q is not supported; only update and observe", operation)}
	}

	var p payload

	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()

	if err := dec.Decode(&p); err != nil {
		return payload{}, &ValidationError{Code: "invalid_payload", Message: err.Error()}
	}

	return p, nil
}

func parseObserve(raw json.RawMessage) (observePayload, *ValidationError) {
	var p observePayload

	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()

	if err := dec.Decode(&p); err != nil {
		return observePayload{}, &ValidationError{Code: "invalid_payload", Message: err.Error()}
	}

	if !release.VersionPattern.MatchString(p.Version) {
		return observePayload{}, &ValidationError{Code: "invalid_version", Message: "the version must be three numbers 0 to 99999 without leading zeros"}
	}

	return p, nil
}

// observe confirms the upgrade to the running version, when one waits for it. The panel sends it
// when the heartbeat reports the new version; that this signed operation reached the new agent and
// was accepted is the proof the upgrade works.
func (c *AgentUpgradeCapability) observe(op protocol.OperationEnvelope) protocol.ResultEnvelope {
	p, verr := parseObserve(op.Payload)
	if verr != nil {
		return c.reject(op, verr.Code, verr.Message)
	}

	if p.Version != c.cfg.CurrentVersion {
		return c.reject(op, "version_mismatch", fmt.Sprintf("the running version is %s, not %s", c.cfg.CurrentVersion, p.Version))
	}

	// The daemon and this instance are evidently running; a new binary that fails in another
	// instance must not be confirmed. A failure (not a refusal) lets the panel ask again.
	if unit := UnitsRunning(c.cfg.Systemctl); unit != "" {
		return c.fail(op, "units_not_running", unit+" is not running on the new version")
	}

	confirmed, err := Confirm(c.cfg.MarkerPath, c.cfg.ConfirmPath, c.cfg.CurrentVersion)
	if err != nil {
		return c.fail(op, "confirmation_failed", err.Error())
	}

	data, _ := json.Marshal(map[string]any{"version": c.cfg.CurrentVersion, "confirmed": confirmed})

	return c.envelope(op, protocol.StatusApplied, c.cfg.CurrentVersion, nil, data)
}

// checkShape runs the checks that need no configuration: the version's form, and that the
// address is the release endpoint with no query and the token has the right form.
func checkShape(p payload) *ValidationError {
	if !release.VersionPattern.MatchString(p.Version) {
		return &ValidationError{Code: "invalid_version", Message: "the version must be three numbers 0 to 99999 without leading zeros"}
	}

	target, err := url.Parse(p.ReleaseURL)
	if err != nil || target.Host == "" || target.RawQuery != "" || target.Fragment != "" || !pathPattern.MatchString(target.Path) {
		return &ValidationError{Code: "invalid_download", Message: "the release address is not the control plane's agent release address"}
	}

	if !tokenPattern.MatchString(p.DownloadToken) {
		return &ValidationError{Code: "invalid_download", Message: "the download token is not valid"}
	}

	return nil
}

func (c *AgentUpgradeCapability) apply(ctx context.Context, op protocol.OperationEnvelope) protocol.ResultEnvelope {
	if op.Operation == protocol.OperationObserve {
		return c.observe(op)
	}

	p, verr := parsePayload(op.Operation, op.Payload)
	if verr != nil {
		return c.reject(op, verr.Code, verr.Message)
	}

	if verr := checkShape(p); verr != nil {
		return c.reject(op, verr.Code, verr.Message)
	}

	if compareVersions(p.Version, c.cfg.CurrentVersion) <= 0 {
		return c.reject(op, "not_newer", fmt.Sprintf("version %s is not newer than the running %s; downgrades are refused", p.Version, c.cfg.CurrentVersion))
	}

	if stale := outdatedApplierUnits(c.cfg.UnitDir); len(stale) > 0 {
		return c.reject(op, "applier_units_outdated", fmt.Sprintf("%s on this node still may write the upgrade marker; run the agent-daemon installer on the node once, then upgrade again", strings.Join(stale, ", ")))
	}

	pinned, err := c.cfg.LoadKeys(c.cfg.KeysPath)
	if err != nil {
		return c.reject(op, "release_keys_missing", err.Error())
	}

	source, err := c.releaseSource(p)
	if err != nil {
		return c.reject(op, "invalid_download", err.Error())
	}

	manifestBytes, err := c.fetch(ctx, source, "manifest", p.DownloadToken, release.MaxManifestBytes)
	if err != nil {
		return c.fail(op, "download_failed", err.Error())
	}

	signature, err := c.fetch(ctx, source, "manifest.sig", p.DownloadToken, release.SignatureSize)
	if err != nil {
		return c.fail(op, "download_failed", err.Error())
	}

	manifest, err := release.Verify(manifestBytes, signature, pinned, release.Expect{Component: Component, Version: p.Version, Target: Target, File: File})
	if err != nil {
		return c.reject(op, "release_rejected", err.Error())
	}

	staged, err := c.download(ctx, source, p.DownloadToken, manifest)
	if err != nil {
		return c.fail(op, "download_failed", err.Error())
	}

	defer os.Remove(staged)

	reported, err := c.cfg.RunVersion(ctx, staged)
	if err != nil || strings.TrimSpace(reported) != p.Version {
		return c.fail(op, "binary_rejected", fmt.Sprintf("the downloaded binary does not report version %s (got %q, %v)", p.Version, strings.TrimSpace(reported), err))
	}

	// Armed before the swap: if the swap fails, the binary does not have the marker's sha256 and
	// update-check drops the marker; if the restart is never scheduled, the unconfirmed upgrade is
	// rolled back.
	marker := Marker{From: c.cfg.CurrentVersion, To: p.Version, ToSHA256: manifest.SHA256, At: c.cfg.Now()}
	if err := armRollback(c.cfg.UnitDir, c.cfg.MarkerPath, c.cfg.ConfirmPath, marker, c.cfg.Systemctl); err != nil {
		return c.fail(op, "rollback_not_armed", err.Error())
	}

	if err := c.swap(staged); err != nil {
		return c.fail(op, "swap_failed", err.Error())
	}

	if err := atomicfile.Write(c.cfg.KeysPath, release.EncodeKeys(manifest.ReleaseKeys), 0o644); err != nil {
		return c.fail(op, "release_keys_not_written", err.Error())
	}

	if err := c.cfg.Schedule(c.cfg.BinaryPath, p.Version); err != nil {
		return c.fail(op, "restart_not_scheduled", err.Error())
	}

	data, _ := json.Marshal(map[string]any{"from": c.cfg.CurrentVersion, "to": p.Version, "sha256": manifest.SHA256, "commit": manifest.Commit})

	return c.envelope(op, protocol.StatusApplied, p.Version+":"+manifest.SHA256, nil, data)
}

// compareVersions compares two X.Y.Z versions numerically; an unparseable one sorts lowest.
// outdatedApplierUnits names the sandboxed applier units in unitDir whose sandbox does not keep
// the agent's folder (the binary, the upgrade marker and its confirmation) read-only. Such a unit
// was written by an installer older than 1.0.102; an upgrade is not armed beside one, since a bug
// in that instance could forge the marker and have the rollback timer put an old binary back.
// The maintenance instance has no file-system sandbox by design and writes the marker itself.
func outdatedApplierUnits(unitDir string) []string {
	units, _ := filepath.Glob(filepath.Join(unitDir, "lesta-applier*.service"))

	var stale []string

	for _, unit := range units {
		if filepath.Base(unit) == "lesta-applier-maintenance.service" {
			continue
		}

		content, err := os.ReadFile(unit)
		if err != nil {
			stale = append(stale, filepath.Base(unit))

			continue
		}

		protected := false

		for _, line := range strings.Split(string(content), "\n") {
			if strings.HasPrefix(line, "ReadOnlyPaths=") && strings.Contains(line+" ", "/var/lib/lesta/agent ") {
				protected = true
			}
		}

		if !protected {
			stale = append(stale, filepath.Base(unit))
		}
	}

	return stale
}

func compareVersions(a, b string) int {
	pa, pb := parseVersion(a), parseVersion(b)

	for i := range pa {
		if pa[i] != pb[i] {
			if pa[i] < pb[i] {
				return -1
			}

			return 1
		}
	}

	return 0
}

func parseVersion(v string) [3]int {
	var out [3]int

	for i, part := range strings.SplitN(v, ".", 3) {
		n, err := strconv.Atoi(part)
		if err != nil {
			return [3]int{}
		}

		out[i] = n
	}

	return out
}

// releaseSource checks the address is the panel's own release endpoint over https.
func (c *AgentUpgradeCapability) releaseSource(p payload) (*url.URL, error) {
	target, err := url.Parse(p.ReleaseURL)
	control, cpErr := url.Parse(c.cfg.ControlPlaneURL)

	if err != nil || cpErr != nil || target.Host == "" || target.Host != control.Host {
		return nil, errors.New("the release address is not on the control plane's host")
	}

	if target.Scheme != "https" && !(c.cfg.AllowInsecureHTTP && target.Scheme == "http") {
		return nil, errors.New("the release address must use https")
	}

	return target, nil
}

func (c *AgentUpgradeCapability) get(ctx context.Context, source *url.URL, name, token string) (*http.Response, error) {
	client := c.cfg.Client
	if client == nil {
		client = &http.Client{Timeout: 10 * time.Minute}
	}

	noRedirects := *client
	noRedirects.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }

	req, err := http.NewRequestWithContext(ctx, http.MethodGet, source.JoinPath(name).String(), nil)
	if err != nil {
		return nil, err
	}

	req.Header.Set("Authorization", "Bearer "+token)

	resp, err := noRedirects.Do(req)
	if err != nil {
		return nil, err
	}

	if resp.StatusCode != http.StatusOK {
		resp.Body.Close()

		return nil, fmt.Errorf("the control plane answered %d for the release's %s", resp.StatusCode, name)
	}

	return resp, nil
}

// fetch reads one small release file: at most limit bytes, and exactly limit when it is the
// signature.
func (c *AgentUpgradeCapability) fetch(ctx context.Context, source *url.URL, name, token string, limit int) ([]byte, error) {
	resp, err := c.get(ctx, source, name, token)
	if err != nil {
		return nil, err
	}

	defer resp.Body.Close()

	raw, err := io.ReadAll(io.LimitReader(resp.Body, int64(limit)+1))
	if err != nil {
		return nil, err
	}

	if len(raw) > limit {
		return nil, fmt.Errorf("the release's %s is larger than %d bytes", name, limit)
	}

	return raw, nil
}

// download fetches the binary into the binary's own (root-owned) directory and checks it has the
// manifest's size and sha256.
func (c *AgentUpgradeCapability) download(ctx context.Context, source *url.URL, token string, manifest release.Manifest) (string, error) {
	resp, err := c.get(ctx, source, "binary", token)
	if err != nil {
		return "", err
	}

	defer resp.Body.Close()

	file, err := os.CreateTemp(filepath.Dir(c.cfg.BinaryPath), ".upgrade-*.tmp")
	if err != nil {
		return "", err
	}

	hash := sha256.New()
	written, copyErr := io.Copy(io.MultiWriter(file, hash), io.LimitReader(resp.Body, manifest.Size+1))
	closeErr := file.Close()

	fail := func(err error) (string, error) {
		os.Remove(file.Name())

		return "", err
	}

	if copyErr != nil {
		return fail(copyErr)
	}

	if closeErr != nil {
		return fail(closeErr)
	}

	if written != manifest.Size {
		return fail(fmt.Errorf("the binary is not the manifest's %d bytes", manifest.Size))
	}

	if hex.EncodeToString(hash.Sum(nil)) != manifest.SHA256 {
		return fail(errors.New("the downloaded binary does not match the manifest's sha256"))
	}

	if err := os.Chmod(file.Name(), 0o755); err != nil {
		return fail(err)
	}

	return file.Name(), nil
}

// swap keeps the running binary as .previous and moves the staged one into place.
func (c *AgentUpgradeCapability) swap(staged string) error {
	current, err := os.ReadFile(c.cfg.BinaryPath)
	if err != nil {
		return fmt.Errorf("reading the running binary: %w", err)
	}

	if err := atomicfile.Write(c.cfg.BinaryPath+".previous", current, 0o755); err != nil {
		return fmt.Errorf("backing up the running binary: %w", err)
	}

	return os.Rename(staged, c.cfg.BinaryPath)
}

func runVersion(ctx context.Context, binary string) (string, error) {
	runCtx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()

	out, err := exec.CommandContext(runCtx, binary, "version").Output() //nolint:gosec // the staged, checksum-verified binary
	if err != nil {
		return "", err
	}

	return string(out), nil
}

// restartScript runs a few seconds after the result is reported (so this applier is not killed
// before the daemon has it) and restarts the agent's units onto the new binary. Whether the upgrade
// stays is decided by lesta-agent-rollback.timer. The script's arguments are not used.
const restartScript = `
for u in lesta-service-helper lesta-applier lesta-applier-identity lesta-applier-tenant lesta-applier-backup lesta-agent-daemon lesta-applier-maintenance; do
  if systemctl is-enabled "$u" >/dev/null 2>&1; then systemctl restart "$u" >/dev/null 2>&1 || true; fi
done
`

func scheduleRestart(binary, version string) error {
	args := []string{"--unit=lesta-agent-upgrade", "--on-active=3s", "--collect", "/bin/sh", "-c", restartScript, "lesta-upgrade", binary, version}

	if out, err := exec.Command("systemd-run", args...).CombinedOutput(); err != nil { //nolint:gosec // fixed script
		return fmt.Errorf("systemd-run: %v: %s", err, strings.TrimSpace(string(out)))
	}

	return nil
}

func (c *AgentUpgradeCapability) reject(op protocol.OperationEnvelope, code, message string) protocol.ResultEnvelope {
	return c.envelope(op, protocol.StatusRejected, "", []protocol.ResultError{{Code: code, Message: message}}, nil)
}

func (c *AgentUpgradeCapability) fail(op protocol.OperationEnvelope, code, message string) protocol.ResultEnvelope {
	return c.envelope(op, protocol.StatusFailed, "", []protocol.ResultError{{Code: code, Message: message}}, nil)
}

func (c *AgentUpgradeCapability) envelope(op protocol.OperationEnvelope, status protocol.Status, observed string, errs []protocol.ResultError, data json.RawMessage) protocol.ResultEnvelope {
	if errs == nil {
		errs = []protocol.ResultError{}
	}

	sum := sha256.Sum256([]byte(observed))

	return protocol.ResultEnvelope{
		ProtocolVersion:      op.ProtocolVersion,
		Capability:           op.Capability,
		ResourceID:           op.ResourceID,
		IdempotencyKey:       op.IdempotencyKey,
		CorrelationID:        op.CorrelationID,
		Status:               status,
		ObservedStateVersion: op.DesiredStateVersion,
		ObservedStateDigest:  "sha256:" + hex.EncodeToString(sum[:]),
		GenerationID:         "none",
		Errors:               errs,
		CompletedAt:          time.Now().UTC(),
		Data:                 data,
	}
}
