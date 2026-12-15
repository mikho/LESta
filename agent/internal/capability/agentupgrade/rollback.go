package agentupgrade

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"time"

	"github.com/mikho/LESta/agent/internal/atomicfile"
)

// An upgrade stays only when the new version proves it can still work with the panel. At the switch
// the running (old) version writes MarkerPath and arms lesta-agent-rollback.timer. The new version
// writes ConfirmPath when it accepts the panel's signed observe of the upgrade, which shows that the
// heartbeat, the operation keys and the replay store work, and only while every enabled agent unit
// is running. Five minutes after the switch, and five minutes after every boot, the timer runs
// "<binary>.previous update-check": the previous binary, so the check works when the new one does
// not start at all. It rolls back an upgrade that was not confirmed. While a marker waits the timer
// runs the check again every minute (a check that came too early or failed); once the marker is
// gone it stops itself.
const (
	// MarkerPath and ConfirmPath are in the agent's root-owned state directory, which the daemon's
	// user cannot write and every sandboxed applier sees read-only (lib/applier.sh), so neither can
	// forge a marker or a confirmation. Only the unsandboxed maintenance instance writes them.
	MarkerPath  = "/var/lib/lesta/agent/upgrade-pending"
	ConfirmPath = "/var/lib/lesta/agent/upgrade-confirmed"

	// RollbackDelay is how long the new version has to confirm itself.
	RollbackDelay = 5 * time.Minute

	// markerMinAge is how old a marker must be before update-check acts on it: the run at boot can
	// come right after a switch, and the run the switch armed covers that upgrade.
	markerMinAge = 290 * time.Second

	// attemptsSuffix names the file beside the marker that counts failed rollbacks.
	attemptsSuffix = ".rollback-attempts"

	rollbackUnitDir = "/etc/systemd/system"
	rollbackService = "lesta-agent-rollback.service"
	rollbackTimer   = "lesta-agent-rollback.timer"
)

// rollbackBackoff is how long update-check waits after the first, second, third and every later
// failed rollback before it stops and starts the agent units again. The timer still runs each
// minute; the checks in between do nothing.
var rollbackBackoff = []time.Duration{time.Minute, 5 * time.Minute, 15 * time.Minute, time.Hour}

// agentUnits are restarted onto a new binary and stopped and started around a rollback, in order.
var agentUnits = []string{"lesta-service-helper", "lesta-applier", "lesta-applier-identity", "lesta-applier-tenant", "lesta-applier-backup", "lesta-agent-daemon", "lesta-applier-maintenance"}

const rollbackServiceUnit = `[Unit]
Description=LESta agent upgrade check (rolls back an upgrade the new agent did not confirm)

[Service]
Type=oneshot
ExecStart=/bin/sh -c 'if [ -f ` + MarkerPath + ` ] && [ -x /var/lib/lesta/agent/bin/lesta-agent.previous ]; then exec /var/lib/lesta/agent/bin/lesta-agent.previous update-check; fi; exec systemctl --no-block stop ` + rollbackTimer + `'
`

const rollbackTimerUnit = `[Unit]
Description=LESta agent upgrade check, five minutes after an upgrade and after every boot

# OnUnitInactiveSec repeats a check that found the marker too young or failed; the check stops the
# timer once no marker waits.
[Timer]
OnBootSec=5min
OnActiveSec=5min
OnUnitInactiveSec=1min
AccuracySec=5s

[Install]
WantedBy=timers.target
`

// Marker is an upgrade waiting for its confirmation.
type Marker struct {
	From     string
	To       string
	ToSHA256 string
	At       time.Time
}

// Encode writes the marker's lines.
func (m Marker) Encode() []byte {
	return []byte(fmt.Sprintf("from=%s\nto=%s\nto_sha256=%s\nat=%d\n", m.From, m.To, m.ToSHA256, m.At.UnixMilli()))
}

// ParseMarker reads a marker; anything but its four lines is an error.
func ParseMarker(raw []byte) (Marker, error) {
	values := map[string]string{}

	for _, line := range strings.Split(strings.TrimSuffix(string(raw), "\n"), "\n") {
		key, value, ok := strings.Cut(line, "=")
		if !ok {
			return Marker{}, fmt.Errorf("unreadable marker line %q", line)
		}

		values[key] = value
	}

	at, err := strconv.ParseInt(values["at"], 10, 64)
	if err != nil || len(values) != 4 || !versionPatternLoose(values["from"]) || !versionPatternLoose(values["to"]) || !isSHA256Hex(values["to_sha256"]) {
		return Marker{}, errors.New("the upgrade marker is not valid")
	}

	return Marker{From: values["from"], To: values["to"], ToSHA256: values["to_sha256"], At: time.UnixMilli(at)}, nil
}

func versionPatternLoose(v string) bool {
	parts := strings.Split(v, ".")
	if len(parts) != 3 {
		return false
	}

	for _, part := range parts {
		if _, err := strconv.Atoi(part); err != nil || part == "" || len(part) > 5 {
			return false
		}
	}

	return true
}

func isSHA256Hex(s string) bool {
	if len(s) != 64 {
		return false
	}

	_, err := hex.DecodeString(s)

	return err == nil && strings.ToLower(s) == s
}

// confirmationText is what ConfirmPath holds once version has confirmed itself.
func confirmationText(version string) []byte {
	return []byte("version=" + version + "\n")
}

// Confirm writes the confirmation when a marker waits for version; it reports whether it did.
func Confirm(markerPath, confirmPath, version string) (bool, error) {
	raw, err := os.ReadFile(markerPath)
	if errors.Is(err, os.ErrNotExist) {
		return false, nil
	}

	if err != nil {
		return false, err
	}

	marker, err := ParseMarker(raw)
	if err != nil || marker.To != version {
		return false, err
	}

	return true, atomicfile.Write(confirmPath, confirmationText(version), 0o644)
}

// Checker is update-check: it confirms or rolls back the upgrade a marker describes.
type Checker struct {
	BinaryPath  string
	MarkerPath  string
	ConfirmPath string
	Now         func() time.Time
	// Systemctl runs systemctl; nil runs it for real.
	Systemctl func(args ...string) error
	// Log writes one event line; nil writes to standard output (the journal).
	Log func(line string)
}

// Outcomes of Run.
const (
	OutcomeNone       = "none"
	OutcomeTooEarly   = "too_early"
	OutcomeConfirmed  = "upgrade_confirmed"
	OutcomeRolledBack = "upgrade_rolled_back"
	OutcomeReplaced   = "upgrade_replaced"
)

// Run checks the marker once. Every outcome but too_early and an error ends the marker's wait,
// so it stops the timer; those two leave it running, and the check runs again a minute later.
func (c Checker) Run() (string, error) {
	c.defaults()

	outcome, err := c.check()
	if err == nil && outcome != OutcomeTooEarly {
		_ = c.Systemctl("--no-block", "stop", rollbackTimer)
	}

	return outcome, err
}

func (c *Checker) defaults() {
	if c.Now == nil {
		c.Now = time.Now
	}

	if c.Systemctl == nil {
		c.Systemctl = func(args ...string) error { return exec.Command("systemctl", args...).Run() } //nolint:gosec // fixed unit names
	}

	if c.Log == nil {
		c.Log = func(line string) { fmt.Println(line) }
	}
}

func (c Checker) check() (string, error) {
	raw, err := os.ReadFile(c.MarkerPath)
	if errors.Is(err, os.ErrNotExist) {
		return OutcomeNone, nil
	}

	if err != nil {
		return "", err
	}

	marker, err := ParseMarker(raw)
	if err != nil {
		// A marker nobody can read decides nothing; dropping it keeps the next boot quiet.
		_ = os.Remove(c.MarkerPath)
		c.Log("event=upgrade_marker_dropped reason=unreadable")

		return OutcomeNone, nil
	}

	if c.Now().Sub(marker.At) < markerMinAge {
		return OutcomeTooEarly, nil
	}

	fields := fmt.Sprintf("from=%s to=%s", marker.From, marker.To)

	// The confirmation counts only when it was written after this marker: one left by an earlier
	// upgrade to the same version says nothing about this one.
	if confirmed, _ := os.ReadFile(c.ConfirmPath); bytes.Equal(confirmed, confirmationText(marker.To)) && c.confirmedSince(marker.At) {
		c.clear()
		c.Log("event=" + OutcomeConfirmed + " " + fields)

		return OutcomeConfirmed, nil
	}

	// Something else has replaced the binary since the switch (an installer run): this upgrade is
	// no longer the one installed, so there is nothing to roll back. A binary that is missing or
	// cannot be read is no replacement: that is the broken upgrade the rollback is for.
	if sum, err := fileSHA256(c.BinaryPath); err == nil && sum != marker.ToSHA256 {
		c.clear()
		c.Log("event=" + OutcomeReplaced + " " + fields)

		return OutcomeReplaced, nil
	}

	if c.rollbackMustWait() {
		return OutcomeTooEarly, nil
	}

	if err := c.rollBack(); err != nil {
		c.noteFailedRollback()
		c.Log("event=upgrade_rollback_failed " + fields + " error=" + strconv.Quote(err.Error()))

		return "", err
	}

	c.Log("event=" + OutcomeRolledBack + " " + fields)

	return OutcomeRolledBack, nil
}

// rollBack stops the enabled agent units, puts the previous binary back and starts them again.
// They are started again even when the binary could not be written, so a failed rollback leaves the
// node as it was rather than without its agent; the marker stays and the next check tries again.
func (c Checker) rollBack() error {
	previous, err := os.ReadFile(c.BinaryPath + ".previous")
	if err != nil {
		return fmt.Errorf("reading the previous binary: %w", err)
	}

	enabled := []string{}

	for _, unit := range agentUnits {
		if c.Systemctl("is-enabled", "--quiet", unit) == nil {
			enabled = append(enabled, unit)
		}
	}

	defer func() {
		for _, unit := range enabled {
			_ = c.Systemctl("start", unit)
		}
	}()

	for i := len(enabled) - 1; i >= 0; i-- {
		_ = c.Systemctl("stop", enabled[i])
	}

	if err := atomicfile.Write(c.BinaryPath, previous, 0o755); err != nil {
		return fmt.Errorf("putting the previous binary back: %w", err)
	}

	c.clear()

	return nil
}

// UnitsRunning reports the first enabled agent unit that is not active, or "" when all are.
func UnitsRunning(systemctl func(args ...string) error) string {
	for _, unit := range agentUnits {
		if systemctl("is-enabled", "--quiet", unit) == nil && systemctl("is-active", "--quiet", unit) != nil {
			return unit
		}
	}

	return ""
}

func (c Checker) clear() {
	_ = os.Remove(c.MarkerPath)
	_ = os.Remove(c.ConfirmPath)
	_ = os.Remove(c.MarkerPath + attemptsSuffix)
}

// confirmedSince reports whether the confirmation file was written at or after at (to the
// second, which is what every file system keeps).
func (c Checker) confirmedSince(at time.Time) bool {
	info, err := os.Stat(c.ConfirmPath)

	return err == nil && !info.ModTime().Before(at.Truncate(time.Second))
}

// failedRollbacks reads how many rollbacks have failed for this marker and when the last one did.
func (c Checker) failedRollbacks() (int, time.Time) {
	raw, err := os.ReadFile(c.MarkerPath + attemptsSuffix)
	if err != nil {
		return 0, time.Time{}
	}

	count, at, ok := strings.Cut(strings.TrimSpace(string(raw)), " ")
	n, errCount := strconv.Atoi(count)
	ms, errAt := strconv.ParseInt(at, 10, 64)

	if !ok || errCount != nil || errAt != nil || n < 1 {
		return 0, time.Time{}
	}

	return n, time.UnixMilli(ms)
}

// rollbackMustWait reports whether the last failed rollback is too recent to try again.
func (c Checker) rollbackMustWait() bool {
	count, at := c.failedRollbacks()
	if count == 0 {
		return false
	}

	wait := rollbackBackoff[min(count, len(rollbackBackoff))-1]

	return c.Now().Sub(at) < wait
}

func (c Checker) noteFailedRollback() {
	count, _ := c.failedRollbacks()

	_ = atomicfile.Write(c.MarkerPath+attemptsSuffix, []byte(fmt.Sprintf("%d %d\n", count+1, c.Now().UnixMilli())), 0o644)
}

func fileSHA256(path string) (string, error) {
	f, err := os.Open(path)
	if err != nil {
		return "", err
	}

	defer f.Close()

	hash := sha256.New()
	if _, err := io.Copy(hash, f); err != nil {
		return "", err
	}

	return hex.EncodeToString(hash.Sum(nil)), nil
}

// EnsureRollbackUnits writes lesta-agent-rollback.service and .timer when they differ from this
// version's, reloads systemd and enables the timer. The installer runs it ("lesta-agent
// rollback-units"), and so does an upgrade before it arms the timer. An empty unitDir means
// /etc/systemd/system and a nil systemctl runs it for real.
func EnsureRollbackUnits(unitDir string, systemctl func(args ...string) error) error {
	if unitDir == "" {
		unitDir = rollbackUnitDir
	}

	if systemctl == nil {
		systemctl = runSystemctl
	}

	changed := false

	for name, content := range map[string]string{rollbackService: rollbackServiceUnit, rollbackTimer: rollbackTimerUnit} {
		path := unitDir + "/" + name

		if current, err := os.ReadFile(path); err == nil && string(current) == content {
			continue
		}

		if err := atomicfile.Write(path, []byte(content), 0o644); err != nil {
			return err
		}

		changed = true
	}

	if changed {
		if err := systemctl("daemon-reload"); err != nil {
			return fmt.Errorf("systemctl daemon-reload: %w", err)
		}
	}

	if err := systemctl("enable", rollbackTimer); err != nil {
		return fmt.Errorf("systemctl enable %s: %w", rollbackTimer, err)
	}

	return nil
}

// armRollback writes the marker and (re)starts the timer, so update-check runs five minutes from
// now. What an earlier upgrade left (its confirmation, its count of failed rollbacks) is removed
// first: it belongs to another marker.
func armRollback(unitDir, markerPath, confirmPath string, marker Marker, systemctl func(args ...string) error) error {
	if err := EnsureRollbackUnits(unitDir, systemctl); err != nil {
		return err
	}

	for _, stale := range []string{confirmPath, markerPath + attemptsSuffix} {
		if err := os.Remove(stale); err != nil && !errors.Is(err, os.ErrNotExist) {
			return fmt.Errorf("removing %s: %w", stale, err)
		}
	}

	if err := atomicfile.Write(markerPath, marker.Encode(), 0o644); err != nil {
		return fmt.Errorf("writing the upgrade marker: %w", err)
	}

	if err := systemctl("restart", rollbackTimer); err != nil {
		return fmt.Errorf("systemctl restart %s: %w", rollbackTimer, err)
	}

	return nil
}

func runSystemctl(args ...string) error {
	out, err := exec.Command("systemctl", args...).CombinedOutput() //nolint:gosec // fixed unit names
	if err != nil {
		return fmt.Errorf("%v: %s", err, strings.TrimSpace(string(out)))
	}

	return nil
}
