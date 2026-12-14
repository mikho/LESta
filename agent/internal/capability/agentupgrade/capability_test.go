package agentupgrade

import (
	"context"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
	"github.com/mikho/LESta/agent/internal/release"
)

const token = "abcdefghijklmnopqrstuvwxyz012345"

type fixture struct {
	t         *testing.T
	dir       string
	priv      ed25519.PrivateKey
	pub       ed25519.PublicKey
	newBinary []byte
	manifest  []byte
	signature []byte
	server    *httptest.Server
	scheduled []string
	cap       *AgentUpgradeCapability
	reported  string
	nextKeys  []string
	systemctl []string
	// inactive is a unit systemctl reports as enabled but not active.
	inactive string
}

func newFixture(t *testing.T) *fixture {
	t.Helper()

	f := &fixture{t: t, dir: t.TempDir(), newBinary: []byte("the new agent binary"), reported: "1.0.90"}
	f.pub, f.priv, _ = ed25519.GenerateKey(nil)
	f.nextKeys = []string{hex.EncodeToString(f.pub), strings.Repeat("c", 64)}
	f.sign(nil)

	f.server = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer "+token {
			http.Error(w, "no", http.StatusForbidden)

			return
		}

		switch r.URL.Path {
		case "/agent/v1/agent-release/manifest":
			_, _ = w.Write(f.manifest)
		case "/agent/v1/agent-release/manifest.sig":
			_, _ = w.Write(f.signature)
		case "/agent/v1/agent-release/binary":
			_, _ = w.Write(f.newBinary)
		default:
			http.NotFound(w, r)
		}
	}))
	t.Cleanup(f.server.Close)

	must(t, os.WriteFile(filepath.Join(f.dir, "lesta-agent"), []byte("the old agent binary"), 0o755))
	must(t, os.WriteFile(filepath.Join(f.dir, "release-keys"), release.EncodeKeys([]string{hex.EncodeToString(f.pub)}), 0o644))

	f.cap = New(Config{
		BinaryPath: filepath.Join(f.dir, "lesta-agent"), KeysPath: filepath.Join(f.dir, "release-keys"),
		ControlPlaneURL: f.server.URL, CurrentVersion: "1.0.89", AllowInsecureHTTP: true,
		LoadKeys: func(path string) ([]ed25519.PublicKey, error) {
			raw, err := os.ReadFile(path)
			if err != nil {
				return nil, release.ErrNoKeys
			}

			return release.ParseKeys(raw)
		},
		RunVersion: func(context.Context, string) (string, error) { return f.reported, nil },
		Schedule:   func(binary, version string) error { f.scheduled = append(f.scheduled, binary+" "+version); return nil },
		MarkerPath: filepath.Join(f.dir, "upgrade-pending"), ConfirmPath: filepath.Join(f.dir, "upgrade-confirmed"),
		UnitDir: f.dir,
		Systemctl: func(args ...string) error {
			f.systemctl = append(f.systemctl, strings.Join(args, " "))
			if args[0] == "is-active" && args[len(args)-1] == f.inactive {
				return os.ErrNotExist
			}

			return nil
		},
		Now: func() time.Time { return time.UnixMilli(1_800_000_000_000) },
	})

	return f
}

func must(t *testing.T, err error) {
	t.Helper()

	if err != nil {
		t.Fatal(err)
	}
}

// sign writes the release's manifest for the current binary, changed by mutate, and signs it.
func (f *fixture) sign(mutate func(*release.Manifest)) {
	sum := sha256.Sum256(f.newBinary)
	m := release.Manifest{
		Component: "agent", Version: "1.0.90", Target: "linux-amd64", Commit: strings.Repeat("ab", 20),
		File: "lesta-agent-linux-amd64", Size: int64(len(f.newBinary)), SHA256: hex.EncodeToString(sum[:]), ReleaseKeys: f.nextKeys,
	}

	if mutate != nil {
		mutate(&m)
	}

	f.manifest = m.Encode()
	f.signature = ed25519.Sign(f.priv, f.manifest)
}

func (f *fixture) request(mutate func(*payload)) protocol.OperationEnvelope {
	p := payload{Version: "1.0.90", ReleaseURL: f.server.URL + "/agent/v1/agent-release", DownloadToken: token}

	if mutate != nil {
		mutate(&p)
	}

	raw, _ := json.Marshal(p)

	return protocol.OperationEnvelope{
		ProtocolVersion: "1", Capability: "node.agent-upgrade.v1", Operation: protocol.OperationUpdate,
		ResourceID: "00000000-0000-4000-8000-000000000001", DesiredStateVersion: 1, IdempotencyKey: "k" + string(raw[:12]) + time.Now().String(),
		CorrelationID: "00000000-0000-4000-8000-000000000002", Payload: raw,
	}
}

func (f *fixture) apply(op protocol.OperationEnvelope) protocol.ResultEnvelope {
	res, _ := f.cap.Apply(context.Background(), op)

	return res
}

func (f *fixture) binary() string {
	raw, _ := os.ReadFile(filepath.Join(f.dir, "lesta-agent"))

	return string(raw)
}

func (f *fixture) pins() string {
	raw, _ := os.ReadFile(filepath.Join(f.dir, "release-keys"))

	return string(raw)
}

// assertUnchanged checks a refused or failed upgrade left the binary, the pins and the schedule
// alone.
func (f *fixture) assertUnchanged(res protocol.ResultEnvelope, status protocol.Status, code string) {
	f.t.Helper()

	if res.Status != status || len(res.Errors) != 1 || res.Errors[0].Code != code {
		f.t.Fatalf("got %s %+v, want %s %s", res.Status, res.Errors, status, code)
	}

	if f.binary() != "the old agent binary" || len(f.scheduled) != 0 || f.pins() != hex.EncodeToString(f.pub)+"\n" {
		f.t.Fatalf("changed something: binary %q scheduled %v pins %q", f.binary(), f.scheduled, f.pins())
	}

	if _, err := os.Stat(filepath.Join(f.dir, "lesta-agent.previous")); err == nil {
		f.t.Fatal("a .previous was written")
	}

	if _, err := os.Stat(filepath.Join(f.dir, "upgrade-pending")); err == nil || len(f.systemctl) != 0 {
		f.t.Fatalf("rollback was armed: %v", f.systemctl)
	}
}

func TestASignedReleaseSwapsTheBinaryKeepsThePreviousPinsItsKeysAndSchedulesTheRestart(t *testing.T) {
	f := newFixture(t)

	res := f.apply(f.request(nil))
	if res.Status != protocol.StatusApplied {
		t.Fatalf("status %s errors %+v", res.Status, res.Errors)
	}

	if f.binary() != "the new agent binary" {
		t.Fatalf("binary is %q", f.binary())
	}

	previous, _ := os.ReadFile(filepath.Join(f.dir, "lesta-agent.previous"))
	if string(previous) != "the old agent binary" {
		t.Fatalf("previous is %q", previous)
	}

	if f.pins() != strings.Join(f.nextKeys, "\n")+"\n" {
		t.Fatalf("pins are %q", f.pins())
	}

	if len(f.scheduled) != 1 || !strings.HasSuffix(f.scheduled[0], " 1.0.90") {
		t.Fatalf("scheduled %v", f.scheduled)
	}

	var data map[string]any
	_ = json.Unmarshal(res.Data, &data)

	if data["from"] != "1.0.89" || data["to"] != "1.0.90" || data["commit"] != strings.Repeat("ab", 20) {
		t.Fatalf("data %s", res.Data)
	}

	marker, err := os.ReadFile(filepath.Join(f.dir, "upgrade-pending"))
	sum := sha256.Sum256([]byte("the new agent binary"))

	if err != nil || string(marker) != "from=1.0.89\nto=1.0.90\nto_sha256="+hex.EncodeToString(sum[:])+"\nat=1800000000000\n" {
		t.Fatalf("marker %q, %v", marker, err)
	}

	if strings.Join(f.systemctl, ";") != "daemon-reload;enable lesta-agent-rollback.timer;restart lesta-agent-rollback.timer" {
		t.Fatalf("systemctl %v", f.systemctl)
	}

	matches, _ := filepath.Glob(filepath.Join(f.dir, ".upgrade-*"))
	if len(matches) != 0 {
		t.Fatalf("staged files left: %v", matches)
	}
}

func TestAReplayDoesNotUpgradeTwice(t *testing.T) {
	f := newFixture(t)
	op := f.request(nil)

	f.apply(op)

	if res := f.apply(op); res.Status != protocol.StatusAlreadyApplied || len(f.scheduled) != 1 {
		t.Fatalf("replay gave %s with %d schedules", res.Status, len(f.scheduled))
	}
}

func TestARefusedManifestChangesNothing(t *testing.T) {
	_, otherPriv, _ := ed25519.GenerateKey(nil)

	for _, tc := range []struct {
		name  string
		spoil func(*fixture)
	}{
		{"one byte changed after signing", func(f *fixture) { f.manifest[len(f.manifest)-2] ^= 1 }},
		{"signed by an unpinned key", func(f *fixture) { f.signature = ed25519.Sign(otherPriv, f.manifest) }},
		{"carriage return", func(f *fixture) {
			f.manifest = []byte(strings.ReplaceAll(string(f.manifest), "\n", "\r\n"))
			f.signature = ed25519.Sign(f.priv, f.manifest)
		}},
		{"extra line", func(f *fixture) {
			f.manifest = append(f.manifest, []byte("note=x\n")...)
			f.signature = ed25519.Sign(f.priv, f.manifest)
		}},
		{"another version", func(f *fixture) { f.sign(func(m *release.Manifest) { m.Version = "1.0.91" }) }},
		{"another file", func(f *fixture) { f.sign(func(m *release.Manifest) { m.File = "lesta-signer-linux-amd64" }) }},
		{"another target", func(f *fixture) { f.sign(func(m *release.Manifest) { m.Target = "linux-arm64" }) }},
		{"five release keys", func(f *fixture) {
			f.sign(func(m *release.Manifest) {
				m.ReleaseKeys = []string{strings.Repeat("1", 64), strings.Repeat("2", 64), strings.Repeat("3", 64), strings.Repeat("4", 64), strings.Repeat("5", 64)}
			})
		}},
		{"63-byte signature", func(f *fixture) { f.signature = f.signature[:63] }},
	} {
		t.Run(tc.name, func(t *testing.T) {
			f := newFixture(t)
			tc.spoil(f)

			res := f.apply(f.request(nil))
			if res.Status == protocol.StatusRejected {
				f.assertUnchanged(res, protocol.StatusRejected, "release_rejected")
			} else {
				f.assertUnchanged(res, protocol.StatusFailed, "download_failed")
			}
		})
	}
}

func TestABinaryThatDoesNotMatchTheManifestIsNotInstalled(t *testing.T) {
	for name, spoil := range map[string]func(*fixture){
		"one byte longer": func(f *fixture) { f.newBinary = append(f.newBinary, 'x') },
		"other bytes":     func(f *fixture) { f.newBinary = []byte("the new agent binarY") },
		"shorter":         func(f *fixture) { f.newBinary = f.newBinary[:5] },
	} {
		t.Run(name, func(t *testing.T) {
			f := newFixture(t)
			spoil(f)

			f.assertUnchanged(f.apply(f.request(nil)), protocol.StatusFailed, "download_failed")
		})
	}
}

func TestABinaryThatReportsAnotherVersionIsNotInstalled(t *testing.T) {
	f := newFixture(t)
	f.reported = "1.0.89"

	f.assertUnchanged(f.apply(f.request(nil)), protocol.StatusFailed, "binary_rejected")
}

func TestANodeWithoutPinnedKeysRefuses(t *testing.T) {
	f := newFixture(t)
	must(t, os.Remove(filepath.Join(f.dir, "release-keys")))

	res := f.apply(f.request(nil))
	if res.Status != protocol.StatusRejected || res.Errors[0].Code != "release_keys_missing" || f.binary() != "the old agent binary" {
		t.Fatalf("got %s %+v", res.Status, res.Errors)
	}
}

func TestADowngradeOrTheSameVersionIsRefused(t *testing.T) {
	for _, version := range []string{"1.0.89", "1.0.9"} {
		f := newFixture(t)
		f.sign(func(m *release.Manifest) { m.Version = version })

		f.assertUnchanged(f.apply(f.request(func(p *payload) { p.Version = version })), protocol.StatusRejected, "not_newer")
	}
}

func TestAReleaseFromAnotherHostOrOverHTTPIsRefused(t *testing.T) {
	f := newFixture(t)

	f.assertUnchanged(f.apply(f.request(func(p *payload) { p.ReleaseURL = "https://elsewhere.example/agent/v1/agent-release" })), protocol.StatusRejected, "invalid_download")

	f.cap.cfg.AllowInsecureHTTP = false
	f.assertUnchanged(f.apply(f.request(nil)), protocol.StatusRejected, "invalid_download")
}

func TestAWrongDownloadTokenFailsWithoutChangingAnything(t *testing.T) {
	f := newFixture(t)

	f.assertUnchanged(f.apply(f.request(func(p *payload) { p.DownloadToken = strings.Repeat("z", 32) })), protocol.StatusFailed, "download_failed")
}

func TestVersionsCompareNumerically(t *testing.T) {
	if compareVersions("1.0.10", "1.0.9") != 1 || compareVersions("1.0.9", "1.0.10") != -1 || compareVersions("1.2.0", "1.2.0") != 0 || compareVersions("2.0.0", "1.99.99") != 1 {
		t.Error("versions are not compared as numbers")
	}
}
