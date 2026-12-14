package nginx_test

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"math/big"
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/capability/nginx"
	"github.com/mikho/LESta/agent/internal/contract"
	"github.com/mikho/LESta/agent/internal/protocol"
)

// TestNginxCapabilitySatisfiesContract runs the exact same shared contract
// suite internal/capability/fake's stub must also pass, against a real
// NginxCapability backed by a fresh, fully disposable nginx process per case.
func TestNginxCapabilitySatisfiesContract(t *testing.T) {
	requireRealNginx(t)

	contract.RunAgainst(t, func(t *testing.T) protocol.Capability {
		d := newDisposableNginx(t)

		return nginx.New(d.Config)
	})
}

// TestCreateSuspendUnsuspendServesRealHTTPContent independently re-verifies,
// with its own plain HTTP requests (not trusting NginxCapability's own
// internal health check), that create/suspend/unsuspend really do change what
// a real nginx process serves on a real port.
func TestCreateSuspendUnsuspendServesRealHTTPContent(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "real-http.contract.test"

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayload(domain, "127.0.0.1", false)))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	body := getVhost(t, d.Port, domain)
	if !strings.Contains(body, "LESTA-MARKER") || !strings.Contains(body, resourceID) {
		t.Fatalf("expected the default vhost's own real HTTP response to contain its LESTA-MARKER and resource id, got: %q", body)
	}
	t.Logf("confirmed real HTTP 200 from the created vhost, body: %q", strings.TrimSpace(body))

	suspended, err := capability.Apply(ctx, newOp(protocol.OperationSuspend, resourceID, newTestUUID(), 2, nginxPayload(domain, "127.0.0.1", true)))
	if err != nil || suspended.Status != protocol.StatusApplied {
		t.Fatalf("suspend: status=%s err=%v errors=%+v", suspended.Status, err, suspended.Errors)
	}

	body = getVhost(t, d.Port, domain)
	if !strings.Contains(body, "LESTA-SUSPENDED-MARKER") {
		t.Fatalf("expected the suspended vhost's real HTTP response to contain the maintenance page marker, got: %q", body)
	}
	if strings.Contains(body, "LESTA-MARKER resource=") {
		t.Fatalf("expected the suspended response to NOT contain the default-template marker, got: %q", body)
	}
	t.Logf("confirmed real HTTP 200 with the maintenance page after suspend, body: %q", strings.TrimSpace(body))

	unsuspended, err := capability.Apply(ctx, newOp(protocol.OperationUnsuspend, resourceID, newTestUUID(), 3, nginxPayload(domain, "127.0.0.1", false)))
	if err != nil || unsuspended.Status != protocol.StatusApplied {
		t.Fatalf("unsuspend: status=%s err=%v errors=%+v", unsuspended.Status, err, unsuspended.Errors)
	}

	body = getVhost(t, d.Port, domain)
	if !strings.Contains(body, "LESTA-MARKER") || !strings.Contains(body, resourceID) {
		t.Fatalf("expected unsuspend to restore the original vhost's real HTTP response, got: %q", body)
	}
	t.Logf("confirmed real HTTP 200 with the original page restored after unsuspend, body: %q", strings.TrimSpace(body))

	if unsuspended.ObservedStateDigest != created.ObservedStateDigest {
		t.Fatalf("expected unsuspend's digest to match create's: create=%s unsuspend=%s", created.ObservedStateDigest, unsuspended.ObservedStateDigest)
	}
}

// TestDeleteRemovesLiveFragmentAndNginxStaysHealthy independently confirms,
// via a real filesystem check and a real HTTP request, that delete actually
// removes the live fragment and that nginx is still serving other vhosts
// afterwards.
func TestDeleteRemovesLiveFragmentAndNginxStaysHealthy(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)
	ctx := context.Background()

	survivorID := newTestUUID()
	survivorDomain := "survivor.contract.test"
	survivorResult, err := capability.Apply(ctx, newOp(protocol.OperationCreate, survivorID, newTestUUID(), 1, nginxPayload(survivorDomain, "127.0.0.1", false)))
	if err != nil || survivorResult.Status != protocol.StatusApplied {
		t.Fatalf("creating survivor: status=%s err=%v", survivorResult.Status, err)
	}

	victimID := newTestUUID()
	victimDomain := "victim.contract.test"
	victimResult, err := capability.Apply(ctx, newOp(protocol.OperationCreate, victimID, newTestUUID(), 1, nginxPayload(victimDomain, "127.0.0.1", false)))
	if err != nil || victimResult.Status != protocol.StatusApplied {
		t.Fatalf("creating victim: status=%s err=%v", victimResult.Status, err)
	}

	liveFragment := filepath.Join(d.Config.LiveDir, victimID+".conf")
	if _, err := os.Stat(liveFragment); err != nil {
		t.Fatalf("expected the victim's live fragment to exist before delete: %v", err)
	}

	deleted, err := capability.Apply(ctx, newOp(protocol.OperationDelete, victimID, newTestUUID(), 2, nginxPayload(victimDomain, "127.0.0.1", false)))
	if err != nil || deleted.Status != protocol.StatusApplied {
		t.Fatalf("delete: status=%s err=%v errors=%+v", deleted.Status, err, deleted.Errors)
	}

	if _, err := os.Stat(liveFragment); !os.IsNotExist(err) {
		t.Fatalf("expected the victim's live fragment to be gone after delete, stat err=%v", err)
	}
	t.Logf("confirmed the live fragment %s no longer exists on disk after delete", liveFragment)

	// nginx itself must still be healthy, serving the surviving vhost, a real
	// HTTP request away.
	body := getVhost(t, d.Port, survivorDomain)
	if !strings.Contains(body, survivorID) {
		t.Fatalf("expected the surviving vhost to still serve its own marker after the victim's delete, got: %q", body)
	}
	t.Logf("confirmed nginx is still healthy and serving the surviving vhost after delete, body: %q", strings.TrimSpace(body))
}

// TestCreateFailureIsFailedNeverDegraded forces a real reload failure (via
// Config.ReloadCommand, the seam this phase's Config exposes for exactly this
// kind of substitution) for a brand-new resource. Since create has no prior
// generation to fall back to, the ADR's own table says this must be `failed`,
// never `degraded`, with no rollback attempted.
func TestCreateFailureIsFailedNeverDegraded(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.ReloadCommand = []string{"false"} // always fails, deterministically, no real reload ever happens

	capability := nginx.New(cfg)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "create-failure.contract.test"

	result, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayload(domain, "127.0.0.1", false)))
	if err != nil {
		t.Fatalf("Apply returned an error (no verdict reached): %v", err)
	}
	if result.Status != protocol.StatusFailed {
		t.Fatalf("expected create's reload failure to be reported as failed, got %s (errors=%+v)", result.Status, result.Errors)
	}
	t.Logf("confirmed a real reload failure on create reports failed (never degraded): status=%s errors=%+v", result.Status, result.Errors)
}

// TestUpdateFailureWithFailingRollbackReportsFailed forces every reload call
// to fail (via Config.ReloadCommand), including the rollback's own. The ADR's
// table says failed is reported only when even the rollback's own health
// check (which here never gets the chance to run: rollback's reload itself
// fails first) also fails.
func TestUpdateFailureWithFailingRollbackReportsFailed(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "update-double-failure.contract.test"

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayload(domain, "127.0.0.1", false)))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	// Now break reload entirely, for the update AND for its own rollback
	// attempt.
	cfg := d.Config
	cfg.ReloadCommand = []string{"false"}
	brokenCapability := nginx.New(cfg)

	updated, err := brokenCapability.Apply(ctx, newOp(protocol.OperationUpdate, resourceID, newTestUUID(), 2, nginxPayload(domain, "127.0.0.1", false)))
	if err != nil {
		t.Fatalf("Apply returned an error (no verdict reached): %v", err)
	}
	if updated.Status != protocol.StatusFailed {
		t.Fatalf("expected a doubly-failing rollback to report failed, got %s (errors=%+v)", updated.Status, updated.Errors)
	}
	t.Logf("confirmed a real reload failure whose rollback also fails to reload reports failed: status=%s errors=%+v", updated.Status, updated.Errors)
}

// TestUpdateFailureWithSuccessfulRollbackReportsDegraded uses a tiny counting
// shell wrapper as Config.ReloadCommand: it fails exactly once (simulating a
// transient real reload failure for the update), then delegates to the real
// `nginx -s reload` for every subsequent call, including the rollback's own.
// Real nginx still does the actual validating, activating, reloading, and
// serving throughout; only the *signal that would fail* is deterministically
// scripted, since a genuinely differential real nginx failure (reload fails
// for the new content specifically, but would succeed for the restored
// content) turned out not to be constructible portably from payload content
// alone (nginx's own `-t` reliably predicts real reload failures for content
// reasons, so the only real failures reachable this way are environmental —
// e.g. no master process to signal — which are not selectively recoverable).
func TestUpdateFailureWithSuccessfulRollbackReportsDegraded(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "update-degraded.contract.test"

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayload(domain, "127.0.0.1", false)))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	body := getVhost(t, d.Port, domain)
	if !strings.Contains(body, resourceID) {
		t.Fatalf("expected the created vhost to serve its own marker before the forced failure, got: %q", body)
	}

	script := writeFailOnceReloadScript(t)
	cfg := d.Config
	cfg.ReloadCommand = []string{
		"sh", script, filepath.Join(t.TempDir(), "counter"), "1",
		"-p", d.Prefix, "-c", d.Config.NginxConfPath, "-s", "reload",
	}
	flakyCapability := nginx.New(cfg)

	updated, err := flakyCapability.Apply(ctx, newOp(protocol.OperationUpdate, resourceID, newTestUUID(), 2, nginxPayload("changed-"+domain, "127.0.0.1", false)))
	if err != nil {
		t.Fatalf("Apply returned an error (no verdict reached): %v", err)
	}
	if updated.Status != protocol.StatusDegraded {
		t.Fatalf("expected a recoverable reload failure to report degraded, got %s (errors=%+v)", updated.Status, updated.Errors)
	}
	if updated.ObservedStateDigest != created.ObservedStateDigest {
		t.Fatalf("expected the degraded result's digest to match the restored (original) generation: created=%s degraded=%s", created.ObservedStateDigest, updated.ObservedStateDigest)
	}
	t.Logf("confirmed a real, recoverable reload failure reports degraded: status=%s errors=%+v", updated.Status, updated.Errors)

	// Independently re-confirm, with our own real HTTP request, that the
	// ORIGINAL domain is still being served (last-known-good), not the
	// attempted (and rolled back) new one.
	body = getVhost(t, d.Port, domain)
	if !strings.Contains(body, resourceID) {
		t.Fatalf("expected the original vhost to still be served for real after a degraded rollback, got: %q", body)
	}
	t.Logf("confirmed via a real HTTP request that the original vhost is still being served after the degraded rollback, body: %q", strings.TrimSpace(body))
}

// TestParsePayloadAcceptsApacheProxyWebTemplate is a pure unit test (no real
// nginx needed) proving ParsePayload's own allow-list accepts "apache-proxy"
// alongside "default", per payload.go's supportedWebTemplates map.
func TestParsePayloadAcceptsApacheProxyWebTemplate(t *testing.T) {
	raw, err := json.Marshal(nginxPayloadWithTemplate("proxy.example.test", "127.0.0.1", "apache-proxy", false))
	if err != nil {
		t.Fatalf("marshaling payload: %v", err)
	}

	payload, err := nginx.ParsePayload(raw)
	if err != nil {
		t.Fatalf("expected apache-proxy to be accepted, got error: %v", err)
	}
	if payload.WebTemplate != "apache-proxy" {
		t.Fatalf("expected WebTemplate to round-trip as apache-proxy, got %q", payload.WebTemplate)
	}
}

// TestParsePayloadRejectsUnknownWebTemplate proves the allow-list still
// rejects anything outside {"default", "apache-proxy"}, with the same
// unsupported_web_template error code the shared contract suite's own
// caseUnsupportedWebTemplateIsRejected exercises.
func TestParsePayloadRejectsUnknownWebTemplate(t *testing.T) {
	raw, err := json.Marshal(nginxPayloadWithTemplate("proxy.example.test", "127.0.0.1", "apache-classic", false))
	if err != nil {
		t.Fatalf("marshaling payload: %v", err)
	}

	_, err = nginx.ParsePayload(raw)

	var verr *nginx.ValidationError
	if !errors.As(err, &verr) {
		t.Fatalf("expected a *nginx.ValidationError, got %v", err)
	}
	if verr.Code != "unsupported_web_template" {
		t.Fatalf("expected code unsupported_web_template, got %q", verr.Code)
	}
}

func TestParsePayloadRejectsPhpSocketWithoutAccountUsername(t *testing.T) {
	payload := nginxPayloadWithTemplate("php.example.test", "127.0.0.1", "default", false)
	payload["php_socket"] = "/run/lesta-php/8.3/res-123.sock"

	raw, err := json.Marshal(payload)
	if err != nil {
		t.Fatalf("marshaling payload: %v", err)
	}

	_, err = nginx.ParsePayload(raw)

	var verr *nginx.ValidationError
	if !errors.As(err, &verr) {
		t.Fatalf("expected a *nginx.ValidationError, got %v", err)
	}
	if verr.Code != "invalid_account_username" {
		t.Fatalf("expected code invalid_account_username, got %q", verr.Code)
	}
}

func TestParsePayloadAcceptsPhpSocketWithAccountUsername(t *testing.T) {
	payload := nginxPayloadWithTemplate("php.example.test", "127.0.0.1", "default", false)
	payload["php_socket"] = "/run/lesta-php/8.3/res-123.sock"
	payload["account_username"] = "lesta-t1"

	raw, err := json.Marshal(payload)
	if err != nil {
		t.Fatalf("marshaling payload: %v", err)
	}

	if _, err := nginx.ParsePayload(raw); err != nil {
		t.Fatalf("expected no error, got %v", err)
	}
}

func TestParsePayloadRejectsRelativeAdminerSocket(t *testing.T) {
	payload := nginxPayloadWithTemplate("adminer.example.test", "127.0.0.1", "default", false)
	payload["adminer_socket"] = "run/lesta-adminer/adminer.sock"

	raw, err := json.Marshal(payload)
	if err != nil {
		t.Fatalf("marshaling payload: %v", err)
	}

	_, err = nginx.ParsePayload(raw)

	var verr *nginx.ValidationError
	if !errors.As(err, &verr) {
		t.Fatalf("expected a *nginx.ValidationError, got %v", err)
	}
	if verr.Code != "invalid_adminer_socket" {
		t.Fatalf("expected code invalid_adminer_socket, got %q", verr.Code)
	}
}

func TestParsePayloadAcceptsAbsoluteAdminerSocket(t *testing.T) {
	payload := nginxPayloadWithTemplate("adminer.example.test", "127.0.0.1", "default", false)
	payload["adminer_socket"] = "/run/lesta-adminer/adminer.sock"

	raw, err := json.Marshal(payload)
	if err != nil {
		t.Fatalf("marshaling payload: %v", err)
	}

	if _, err := nginx.ParsePayload(raw); err != nil {
		t.Fatalf("expected no error, got %v", err)
	}
}

func TestParsePayloadAcceptsEmptyAdminerSocket(t *testing.T) {
	payload := nginxPayloadWithTemplate("no-adminer.example.test", "127.0.0.1", "default", false)

	raw, err := json.Marshal(payload)
	if err != nil {
		t.Fatalf("marshaling payload: %v", err)
	}

	parsed, err := nginx.ParsePayload(raw)
	if err != nil {
		t.Fatalf("expected no error, got %v", err)
	}
	if parsed.AdminerSocket != "" {
		t.Fatalf("expected AdminerSocket to default to empty, got %q", parsed.AdminerSocket)
	}
}

// requireRootAndPhpPayload skips unless running as root: any payload setting
// php_socket triggers ensureDocrootPrivileged's own real os.Chown to an
// arbitrary uid/gid (see docroot_test.go's identical gate), which every test
// in this file that creates a PHP-enabled vhost -- including the two
// PHP+SSL/Adminer tests below -- transitively depends on.
func requireRootAndPhpPayload(t *testing.T) {
	t.Helper()

	if os.Geteuid() != 0 {
		t.Skip("not running as root; skipping the real PHP-enabled vhost contract test")
	}
}

// phpPayload builds a create payload with php_socket/account_username set,
// the minimum needed to select php.conf.tmpl (see renderVhost). phpSocket is
// never actually dialed by these tests: each one places a real static file
// directly in the docroot and requests it via the "/" location's own
// try_files, which resolves to the real file before nginx ever needs to
// reach PHP-FPM at all -- proving the vhost's own structure (both server
// blocks, the right docroot, the right location blocks) without needing a
// real php-fpm process in this package's own disposable test harness.
func phpPayload(domain, ip, accountUsername string) map[string]any {
	p := nginxPayloadWithTemplate(domain, ip, "default", false)
	p["php_socket"] = "/run/lesta-php/8.3/unused-in-this-test.sock"
	p["account_username"] = accountUsername

	return p
}

// TestPhpTemplateServesOverBothHttpAndHttpsWhenCertificatePresent proves the
// PHP+SSL fix this phase adds: a PHP-enabled domain with a certificate now
// serves real content on both its HTTP and HTTPS listeners, not HTTP-only --
// the gap tools.adminer.v1 forced a decision on (Adminer rides on a tenant
// domain's own existing certificate, which only works if php.conf.tmpl
// actually terminates TLS).
func TestPhpTemplateServesOverBothHttpAndHttpsWhenCertificatePresent(t *testing.T) {
	requireRealNginx(t)
	requireRootAndPhpPayload(t)

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.AccountsRoot = t.TempDir()
	capability := nginx.New(cfg)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "php-ssl.contract.test"
	accountUsername := "lesta-t-phpssl"

	certPath, keyPath, pool := selfSignedTestCertificate(t, t.TempDir(), domain)

	payload := phpPayload(domain, "127.0.0.1", accountUsername)
	payload["ssl"] = map[string]any{
		"mode":             "lets_encrypt",
		"certificate_path": certPath,
		"private_key_path": keyPath,
	}

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, payload))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	docroot := filepath.Join(cfg.AccountsRoot, accountUsername, "domains", resourceID, "public")
	staticContent := "PHP-SSL-STATIC-MARKER " + resourceID

	if err := os.WriteFile(filepath.Join(docroot, "index.html"), []byte(staticContent), 0o644); err != nil {
		t.Fatalf("writing static file into real docroot: %v", err)
	}

	httpBody := getVhost(t, d.Port, domain)
	if !strings.Contains(httpBody, staticContent) {
		t.Fatalf("expected plain HTTP to serve the real static file, got: %q", httpBody)
	}
	t.Logf("confirmed plain HTTP still serves real content: %q", strings.TrimSpace(httpBody))

	httpsClient := &http.Client{
		Timeout: 5 * time.Second,
		Transport: &http.Transport{
			TLSClientConfig: &tls.Config{RootCAs: pool, ServerName: domain},
		},
	}

	httpsURL := fmt.Sprintf("https://127.0.0.1:%d/", cfg.SSLPort)

	req, err := http.NewRequest(http.MethodGet, httpsURL, nil)
	if err != nil {
		t.Fatalf("building HTTPS request: %v", err)
	}
	req.Host = domain

	var (
		httpsBody []byte
		lastErr   error
	)

	for deadline := time.Now().Add(5 * time.Second); time.Now().Before(deadline); {
		resp, err := httpsClient.Do(req)
		if err != nil {
			lastErr = err
			time.Sleep(50 * time.Millisecond)

			continue
		}

		httpsBody, err = io.ReadAll(resp.Body)
		_ = resp.Body.Close()
		if err != nil {
			t.Fatalf("reading HTTPS response body: %v", err)
		}
		if resp.StatusCode != http.StatusOK {
			t.Fatalf("expected 200 from %s, got %d: %s", httpsURL, resp.StatusCode, httpsBody)
		}

		break
	}

	if len(httpsBody) == 0 {
		t.Fatalf("never got a real HTTPS response from %s: %v", httpsURL, lastErr)
	}
	if !strings.Contains(string(httpsBody), staticContent) {
		t.Fatalf("expected the real HTTPS response to serve the identical static content, got: %q", string(httpsBody))
	}
	t.Logf("confirmed a real HTTPS request against a PHP-enabled vhost serves real content too: %q", strings.TrimSpace(string(httpsBody)))
}

// TestPhpTemplateRendersAdminerLocationOnlyWhenSocketSet proves
// AdminerSocket's own conditional location block: present and pointing at
// the right fixed script path when set, entirely absent from the rendered
// config when empty (every existing PHP-enabled domain today has
// AdminerSocket == "", so this also guards against the new block leaking
// into output that previously never carried one).
func TestPhpTemplateRendersAdminerLocationOnlyWhenSocketSet(t *testing.T) {
	requireRealNginx(t)
	requireRootAndPhpPayload(t)

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.AccountsRoot = t.TempDir()
	capability := nginx.New(cfg)
	ctx := context.Background()

	withoutAdminer := newTestUUID()
	domainWithout := "no-adminer.contract.test"

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, withoutAdminer, newTestUUID(), 1, phpPayload(domainWithout, "127.0.0.1", "lesta-t-noadminer")))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create (no adminer): status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	withoutConf, err := os.ReadFile(filepath.Join(cfg.LiveDir, withoutAdminer+".conf"))
	if err != nil {
		t.Fatalf("reading live conf (no adminer): %v", err)
	}
	if strings.Contains(string(withoutConf), "__lesta-adminer__") {
		t.Fatalf("expected no Adminer location when adminer_socket is unset, got:\n%s", withoutConf)
	}

	withAdminer := newTestUUID()
	domainWith := "with-adminer.contract.test"

	payload := phpPayload(domainWith, "127.0.0.1", "lesta-t-withadminer")
	payload["adminer_socket"] = "/run/lesta-adminer/adminer.sock"

	created, err = capability.Apply(ctx, newOp(protocol.OperationCreate, withAdminer, newTestUUID(), 1, payload))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create (with adminer): status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	withConf, err := os.ReadFile(filepath.Join(cfg.LiveDir, withAdminer+".conf"))
	if err != nil {
		t.Fatalf("reading live conf (with adminer): %v", err)
	}
	if !strings.Contains(string(withConf), "location = /__lesta-adminer__") {
		t.Fatalf("expected the Adminer location block when adminer_socket is set, got:\n%s", withConf)
	}
	if !strings.Contains(string(withConf), "fastcgi_pass unix:/run/lesta-adminer/adminer.sock") {
		t.Fatalf("expected the Adminer location to proxy to the configured socket, got:\n%s", withConf)
	}
	t.Logf("confirmed the Adminer location block is present only when adminer_socket is set")
}

// TestPhpTemplateSuspendedNeverExposesAdminerOrSsl proves suspended still
// wins over everything else for a PHP-enabled domain too, even with both
// AdminerSocket and a certificate present: a suspended resource must serve
// nginx's ordinary suspended page directly, never the real PHP vhost (and
// therefore never the Adminer location either).
func TestPhpTemplateSuspendedNeverExposesAdminerOrSsl(t *testing.T) {
	requireRealNginx(t)
	requireRootAndPhpPayload(t)

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.AccountsRoot = t.TempDir()
	capability := nginx.New(cfg)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "suspended-php-adminer.contract.test"

	certPath, keyPath, _ := selfSignedTestCertificate(t, t.TempDir(), domain)

	payload := phpPayload(domain, "127.0.0.1", "lesta-t-suspended")
	payload["adminer_socket"] = "/run/lesta-adminer/adminer.sock"
	payload["ssl"] = map[string]any{
		"mode":             "lets_encrypt",
		"certificate_path": certPath,
		"private_key_path": keyPath,
	}
	payload["suspended"] = true

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, payload))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	body := getVhost(t, d.Port, domain)
	if !strings.Contains(body, "LESTA-SUSPENDED-MARKER") {
		t.Fatalf("expected a suspended PHP+Adminer+SSL resource to serve the ordinary suspended page, got: %q", body)
	}
	t.Logf("confirmed suspended still wins over PHP+Adminer+SSL: %q", strings.TrimSpace(body))
}

// TestApacheProxyTemplateProxiesToBackend proves apache_proxy.conf.tmpl
// actually works as a reverse proxy against a real backend: a plain
// httptest.Server stands in for Apache here (this file's own suite has no
// need for a real disposable Apache just to prove nginx's own template
// renders a working proxy_pass; the cross-capability proof against a real
// disposable Apache lives in a separate top-level test).
func TestApacheProxyTemplateProxiesToBackend(t *testing.T) {
	requireRealNginx(t)

	backend := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		fmt.Fprintf(w, "BACKEND-MARKER host=%s", r.Host)
	}))
	defer backend.Close()

	backendURL, err := url.Parse(backend.URL)
	if err != nil {
		t.Fatalf("parsing backend URL: %v", err)
	}

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.ProxyBackend = backendURL.Host
	capability := nginx.New(cfg)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "apache-proxy.contract.test"

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayloadWithTemplate(domain, "127.0.0.1", "apache-proxy", false)))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	body := getVhost(t, d.Port, domain)
	if !strings.Contains(body, "BACKEND-MARKER") {
		t.Fatalf("expected the apache-proxy vhost to proxy through to the backend, got: %q", body)
	}
	t.Logf("confirmed the apache-proxy template really proxies a real HTTP request to its configured backend: %q", body)
}

// TestApacheProxyTemplateYieldsToSuspendedPage proves suspended always wins
// over WebTemplate: a suspended apache-proxy resource must serve nginx's
// ordinary suspended page directly, never attempting to reach Apache at all.
// ProxyBackend deliberately points at nothing reachable to prove it is never
// even contacted.
func TestApacheProxyTemplateYieldsToSuspendedPage(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.ProxyBackend = "127.0.0.1:1" // nothing listens here; must never be hit
	capability := nginx.New(cfg)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "apache-proxy-suspended.contract.test"

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayloadWithTemplate(domain, "127.0.0.1", "apache-proxy", true)))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	body := getVhost(t, d.Port, domain)
	if !strings.Contains(body, "LESTA-SUSPENDED-MARKER") {
		t.Fatalf("expected a suspended apache-proxy resource to serve the ordinary suspended page, got: %q", body)
	}
	t.Logf("confirmed a suspended apache-proxy resource serves the suspended page directly, never reaching the (unreachable) backend: %q", strings.TrimSpace(body))
}

// TestApacheProxyCreateSucceedsEvenWithUnreachableBackend proves the
// deliberate, documented health-check limitation: nginx's own apache-proxy
// health check (waitHealthyGeneric) only proves nginx itself accepted and is
// running the new proxy config, never that the configured backend is
// actually reachable. A marker-checked health check (waitHealthy) would
// instead make this create fail against an unreachable backend, which is
// exactly the flakiness capability.go's own comment says this is avoiding.
func TestApacheProxyCreateSucceedsEvenWithUnreachableBackend(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.ProxyBackend = "127.0.0.1:1" // nothing listens here
	capability := nginx.New(cfg)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "apache-proxy-no-backend.contract.test"

	result, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayloadWithTemplate(domain, "127.0.0.1", "apache-proxy", false)))
	if err != nil {
		t.Fatalf("Apply returned an error (no verdict reached): %v", err)
	}
	if result.Status != protocol.StatusApplied {
		t.Fatalf("expected create to succeed via the generic (nginx-only) health check even with an unreachable backend, got %s (errors=%+v)", result.Status, result.Errors)
	}
	t.Logf("confirmed nginx's own apache-proxy health check only proves nginx itself is healthy, not the backend: status=%s", result.Status)

	req, err := http.NewRequest(http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d/", d.Port), nil)
	if err != nil {
		t.Fatalf("building request: %v", err)
	}
	req.Host = domain

	resp, err := (&http.Client{Timeout: 5 * time.Second}).Do(req)
	if err != nil {
		t.Fatalf("expected nginx itself to accept the connection even though its backend is unreachable: %v", err)
	}
	defer func() { _ = resp.Body.Close() }()

	if resp.StatusCode < http.StatusInternalServerError {
		t.Fatalf("expected a 5xx from nginx's own proxy failure against an unreachable backend, got %d", resp.StatusCode)
	}
}

// TestApacheProxyRollbackUsesGenericHealthCheck exercises the matching
// branch inside recoverFromFailure: a forced, recoverable reload failure on
// an apache-proxy resource must roll back and report degraded using the
// generic health check too, never blocking on the (here, deliberately
// unreachable) backend during rollback.
func TestApacheProxyRollbackUsesGenericHealthCheck(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.ProxyBackend = "127.0.0.1:1" // unreachable throughout
	capability := nginx.New(cfg)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "apache-proxy-rollback.contract.test"

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayloadWithTemplate(domain, "127.0.0.1", "apache-proxy", false)))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	script := writeFailOnceReloadScript(t)
	flakyCfg := cfg
	flakyCfg.ReloadCommand = []string{
		"sh", script, filepath.Join(t.TempDir(), "counter"), "1",
		"-p", d.Prefix, "-c", d.Config.NginxConfPath, "-s", "reload",
	}
	flakyCapability := nginx.New(flakyCfg)

	updated, err := flakyCapability.Apply(ctx, newOp(protocol.OperationUpdate, resourceID, newTestUUID(), 2, nginxPayloadWithTemplate("changed-"+domain, "127.0.0.1", "apache-proxy", false)))
	if err != nil {
		t.Fatalf("Apply returned an error (no verdict reached): %v", err)
	}
	if updated.Status != protocol.StatusDegraded {
		t.Fatalf("expected a recoverable reload failure on an apache-proxy resource to report degraded, got %s (errors=%+v)", updated.Status, updated.Errors)
	}
	t.Logf("confirmed a rolled-back apache-proxy update reports degraded using the generic health check, never blocking on the unreachable backend: status=%s", updated.Status)
}

func writeFailOnceReloadScript(t *testing.T) string {
	t.Helper()

	path := filepath.Join(t.TempDir(), "flaky-reload.sh")
	script := `#!/bin/sh
COUNTER_FILE="$1"
FAIL_COUNT="$2"
shift 2
N=0
if [ -f "$COUNTER_FILE" ]; then
  N=$(cat "$COUNTER_FILE")
fi
N=$((N + 1))
echo "$N" > "$COUNTER_FILE"
if [ "$N" -le "$FAIL_COUNT" ]; then
  echo "simulated reload failure #$N (fail_count=$FAIL_COUNT)" >&2
  exit 1
fi
exec nginx "$@"
`
	if err := os.WriteFile(path, []byte(script), 0o755); err != nil {
		t.Fatalf("writing flaky reload script: %v", err)
	}

	return path
}

// getVhost issues a real HTTP GET to the disposable instance's port, with the
// Host header set to domain, and returns the response body. It fails the test
// if the request doesn't succeed with 200.
func getVhost(t *testing.T, port int, domain string) string {
	t.Helper()

	url := fmt.Sprintf("http://127.0.0.1:%d/__lesta-health__", port)

	req, err := http.NewRequest(http.MethodGet, url, nil)
	if err != nil {
		t.Fatalf("building request: %v", err)
	}
	req.Host = domain

	client := &http.Client{Timeout: 5 * time.Second}

	var lastErr error

	for deadline := time.Now().Add(5 * time.Second); time.Now().Before(deadline); {
		resp, err := client.Do(req)
		if err != nil {
			lastErr = err
			time.Sleep(50 * time.Millisecond)

			continue
		}

		body, err := io.ReadAll(resp.Body)
		_ = resp.Body.Close()

		if err != nil {
			t.Fatalf("reading response body: %v", err)
		}

		if resp.StatusCode != http.StatusOK {
			t.Fatalf("expected 200 from %s (Host: %s), got %d: %s", url, domain, resp.StatusCode, body)
		}

		return string(body)
	}

	t.Fatalf("never got a response from %s (Host: %s): %v", url, domain, lastErr)

	return ""
}

func newOp(operation protocol.Operation, resourceID, idempotencyKey string, desiredStateVersion int, payload map[string]any) protocol.OperationEnvelope {
	raw, err := json.Marshal(payload)
	if err != nil {
		panic(fmt.Sprintf("marshaling test payload: %v", err))
	}

	now := time.Now().UTC()

	return protocol.OperationEnvelope{
		ProtocolVersion:     "1",
		Capability:          "web.nginx.v1",
		Operation:           operation,
		ResourceID:          resourceID,
		DesiredStateVersion: desiredStateVersion,
		IdempotencyKey:      idempotencyKey,
		CorrelationID:       newTestUUID(),
		Deadline:            now.Add(10 * time.Second),
		IssuedAt:            now,
		RequestDigest:       "sha256:" + strings.Repeat("0", 64),
		Payload:             raw,
	}
}

func nginxPayload(domain, ip string, suspended bool) map[string]any {
	return nginxPayloadWithTemplate(domain, ip, "default", suspended)
}

// nginxPayloadWithTemplate is nginxPayload's own more general form, letting
// callers exercise a web_template other than "default" (e.g. "apache-proxy",
// or a deliberately unsupported value for a rejection test).
func nginxPayloadWithTemplate(domain, ip, webTemplate string, suspended bool) map[string]any {
	return map[string]any{
		"domain":       domain,
		"aliases":      []string{},
		"ip_address":   ip,
		"web_template": webTemplate,
		"account_id":   1,
		"php_socket":   "",
		"ssl":          map[string]any{"mode": "off"},
		"suspended":    suspended,
	}
}

func newTestUUID() string {
	var b [16]byte
	if _, err := rand.Read(b[:]); err != nil {
		panic(fmt.Sprintf("generating test UUID: %v", err))
	}

	b[6] = (b[6] & 0x0f) | 0x40
	b[8] = (b[8] & 0x3f) | 0x80

	return fmt.Sprintf("%x-%x-%x-%x-%x", b[0:4], b[4:6], b[6:8], b[8:10], b[10:16])
}

// TestAcmeChallengeLocationServesRealFile proves the new, always-present
// `.well-known/acme-challenge/` location block actually serves a file placed
// under Config.AcmeChallengeDir, via a real HTTP GET against a real
// disposable nginx instance -- the exact mechanism tls.acme.v1's own
// http01_challenge writes are meant to satisfy (see
// internal/capability/acme's own package doc comment).
func TestAcmeChallengeLocationServesRealFile(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "acme-challenge.contract.test"

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayload(domain, "127.0.0.1", false)))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	token := "test-token-123"
	keyAuthorization := "test-token-123.thumbprint-placeholder"

	if err := os.WriteFile(filepath.Join(d.Config.AcmeChallengeDir, token), []byte(keyAuthorization), 0o644); err != nil {
		t.Fatalf("writing challenge file: %v", err)
	}

	url := fmt.Sprintf("http://127.0.0.1:%d/.well-known/acme-challenge/%s", d.Port, token)

	req, err := http.NewRequest(http.MethodGet, url, nil)
	if err != nil {
		t.Fatalf("building request: %v", err)
	}
	req.Host = domain

	client := &http.Client{Timeout: 5 * time.Second}

	var (
		body    []byte
		lastErr error
	)

	for deadline := time.Now().Add(5 * time.Second); time.Now().Before(deadline); {
		resp, err := client.Do(req)
		if err != nil {
			lastErr = err
			time.Sleep(50 * time.Millisecond)

			continue
		}

		body, err = io.ReadAll(resp.Body)
		_ = resp.Body.Close()
		if err != nil {
			t.Fatalf("reading response body: %v", err)
		}
		if resp.StatusCode != http.StatusOK {
			t.Fatalf("expected 200 from %s, got %d: %s", url, resp.StatusCode, body)
		}

		break
	}

	if len(body) == 0 && lastErr != nil {
		t.Fatalf("never got a response from %s: %v", url, lastErr)
	}
	if string(body) != keyAuthorization {
		t.Fatalf("expected the acme-challenge location to serve %q, got %q", keyAuthorization, string(body))
	}
	t.Logf("confirmed a real HTTP 200 from the .well-known/acme-challenge/ location block, body: %q", string(body))
}

// selfSignedTestCertificate generates, entirely on the fly via Go's own
// crypto/tls and crypto/x509 (never fetching or vendoring a real Let's
// Encrypt certificate), a minimal self-signed ECDSA certificate valid for
// domain, writing cert.pem/key.pem under dir and returning their paths plus
// an *x509.CertPool a test HTTPS client can use to trust it.
func selfSignedTestCertificate(t *testing.T, dir, domain string) (certPath, keyPath string, pool *x509.CertPool) {
	t.Helper()

	priv, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatalf("generating test certificate key: %v", err)
	}

	serial, err := rand.Int(rand.Reader, new(big.Int).Lsh(big.NewInt(1), 128))
	if err != nil {
		t.Fatalf("generating test certificate serial number: %v", err)
	}

	template := x509.Certificate{
		SerialNumber:          serial,
		Subject:               pkix.Name{CommonName: domain},
		DNSNames:              []string{domain},
		NotBefore:             time.Now().Add(-time.Hour),
		NotAfter:              time.Now().Add(time.Hour),
		KeyUsage:              x509.KeyUsageDigitalSignature | x509.KeyUsageCertSign,
		ExtKeyUsage:           []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
		BasicConstraintsValid: true,
		IsCA:                  true,
	}

	derBytes, err := x509.CreateCertificate(rand.Reader, &template, &template, &priv.PublicKey, priv)
	if err != nil {
		t.Fatalf("creating self-signed test certificate: %v", err)
	}

	// Laid out as tls.acme.v1 keeps them: <root>/<domain>/{fullchain,privkey}.pem.
	if err := os.MkdirAll(filepath.Join(dir, domain), 0o755); err != nil {
		t.Fatalf("creating the certificate directory: %v", err)
	}
	certPath = filepath.Join(dir, domain, "fullchain.pem")
	keyPath = filepath.Join(dir, domain, "privkey.pem")

	certPEM := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: derBytes})
	if err := os.WriteFile(certPath, certPEM, 0o644); err != nil {
		t.Fatalf("writing test certificate: %v", err)
	}

	keyBytes, err := x509.MarshalECPrivateKey(priv)
	if err != nil {
		t.Fatalf("marshaling test private key: %v", err)
	}

	keyPEM := pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: keyBytes})
	if err := os.WriteFile(keyPath, keyPEM, 0o600); err != nil {
		t.Fatalf("writing test private key: %v", err)
	}

	pool = x509.NewCertPool()
	pool.AppendCertsFromPEM(certPEM)

	return certPath, keyPath, pool
}

// TestDefaultSslTemplateServesRealHTTPSContent proves default_ssl.conf.tmpl's
// selection path (CertificatePath != "") actually terminates real TLS: a
// real disposable nginx instance is configured with a real self-signed test
// certificate generated on the fly, then a real HTTPS GET against its own
// SSLPort must succeed and carry the vhost's own marker, while a plain HTTP
// GET against Port must still work unmodified (no forced redirect this
// phase, per the plan).
func TestDefaultSslTemplateServesRealHTTPSContent(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	domain := "ssl-vhost.contract.test"

	certPath, keyPath, pool := selfSignedTestCertificate(t, t.TempDir(), domain)

	cfg := d.Config
	capability := nginx.New(cfg)
	ctx := context.Background()

	resourceID := newTestUUID()

	payload := nginxPayload(domain, "127.0.0.1", false)
	payload["ssl"] = map[string]any{
		"mode":             "lets_encrypt",
		"certificate_path": certPath,
		"private_key_path": keyPath,
	}

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, payload))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	// Plain HTTP still works unmodified: no forced redirect this phase.
	body := getVhost(t, d.Port, domain)
	if !strings.Contains(body, resourceID) {
		t.Fatalf("expected plain HTTP to still serve the vhost's own marker, got: %q", body)
	}
	t.Logf("confirmed plain HTTP still works with no forced redirect, body: %q", strings.TrimSpace(body))

	httpsClient := &http.Client{
		Timeout: 5 * time.Second,
		Transport: &http.Transport{
			TLSClientConfig: &tls.Config{RootCAs: pool, ServerName: domain},
		},
	}

	httpsURL := fmt.Sprintf("https://127.0.0.1:%d/__lesta-health__", cfg.SSLPort)

	req, err := http.NewRequest(http.MethodGet, httpsURL, nil)
	if err != nil {
		t.Fatalf("building HTTPS request: %v", err)
	}
	req.Host = domain

	var (
		httpsBody []byte
		lastErr   error
	)

	for deadline := time.Now().Add(5 * time.Second); time.Now().Before(deadline); {
		resp, err := httpsClient.Do(req)
		if err != nil {
			lastErr = err
			time.Sleep(50 * time.Millisecond)

			continue
		}

		httpsBody, err = io.ReadAll(resp.Body)
		_ = resp.Body.Close()
		if err != nil {
			t.Fatalf("reading HTTPS response body: %v", err)
		}
		if resp.StatusCode != http.StatusOK {
			t.Fatalf("expected 200 from %s, got %d: %s", httpsURL, resp.StatusCode, httpsBody)
		}

		break
	}

	if len(httpsBody) == 0 {
		t.Fatalf("never got a real HTTPS response from %s: %v", httpsURL, lastErr)
	}
	if !strings.Contains(string(httpsBody), resourceID) {
		t.Fatalf("expected the real HTTPS response to contain the vhost's own marker, got: %q", string(httpsBody))
	}
	t.Logf("confirmed a real HTTPS request, terminated with a real self-signed certificate, served the vhost's own marker: %q", strings.TrimSpace(string(httpsBody)))
}

// TestUnknownPathServesTheBuiltInNotFoundPage proves, against a real nginx,
// that the error-page wiring answers a missing file with the built-in page
// and keeps the 404 status.
func TestUnknownPathServesTheBuiltInNotFoundPage(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "notfound.contract.test"

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayload(domain, "127.0.0.1", false)))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	req, err := http.NewRequest(http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d/nope.html", d.Port), nil)
	if err != nil {
		t.Fatalf("building request: %v", err)
	}
	req.Host = domain

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("request failed: %v", err)
	}
	defer func() { _ = resp.Body.Close() }()

	body, _ := io.ReadAll(resp.Body)

	if resp.StatusCode != http.StatusNotFound || !strings.Contains(string(body), "Page not found") {
		t.Fatalf("expected the built-in 404 page with status 404, got %d: %s", resp.StatusCode, body)
	}
}

// TestHotlinkProtectionAgainstARealNginx proves, against a real nginx, that an
// image requested with another site's Referer is refused while the domain's
// own site, an allowed host and a request with no Referer are not.
func TestHotlinkProtectionAgainstARealNginx(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "hotlink.contract.test"

	payload := nginxPayload(domain, "127.0.0.1", false)
	payload["hotlink_protection"] = true
	payload["hotlink_allowed_hosts"] = []string{"partner.contract.test"}

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, payload))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	status := func(referer string) int {
		req, err := http.NewRequest(http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d/logo.png", d.Port), nil)
		if err != nil {
			t.Fatalf("building request: %v", err)
		}
		req.Host = domain
		if referer != "" {
			req.Header.Set("Referer", referer)
		}

		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatalf("request failed: %v", err)
		}
		defer func() { _ = resp.Body.Close() }()

		return resp.StatusCode
	}

	// No file exists, so an allowed request ends at 404 and a refused one at 403.
	for referer, want := range map[string]int{
		"":                                   http.StatusNotFound,
		"http://" + domain + "/page":         http.StatusNotFound,
		"https://sub.partner.contract.test/": http.StatusNotFound,
		"https://evil.example/post":          http.StatusForbidden,
	} {
		if got := status(referer); got != want {
			t.Errorf("Referer %q: got %d, want %d", referer, got, want)
		}
	}
}

// TestIpRulesAgainstARealNginx proves, against a real nginx, that a deny rule
// blocks the matching client, an allow entry carves an exception out of it,
// and the health path stays reachable so provisioning keeps working.
func TestIpRulesAgainstARealNginx(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "iprules.contract.test"

	get := func(path string) int {
		req, err := http.NewRequest(http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d%s", d.Port, path), nil)
		if err != nil {
			t.Fatalf("building request: %v", err)
		}
		req.Host = domain

		// A fresh connection every time: a kept-alive one would stay on the
		// worker that served the previous config after a reload.
		client := &http.Client{Transport: &http.Transport{DisableKeepAlives: true}}

		resp, err := client.Do(req)
		if err != nil {
			t.Fatalf("request failed: %v", err)
		}
		defer func() { _ = resp.Body.Close() }()

		return resp.StatusCode
	}

	// The test client connects from 127.0.0.1: deny the whole loopback range.
	payload := nginxPayload(domain, "127.0.0.1", false)
	payload["ip_rules"] = []map[string]string{{"action": "deny", "cidr": "127.0.0.0/8"}}

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, payload))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create with a deny rule must still pass its own health check: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	if got := get("/anything"); got != http.StatusForbidden {
		t.Errorf("denied client: got %d, want 403", got)
	}

	if got := get("/__lesta-health__"); got != http.StatusOK {
		t.Errorf("health path must stay reachable for a denied client: got %d, want 200", got)
	}

	if err := os.WriteFile(filepath.Join(d.Config.AcmeChallengeDir, "token"), []byte("proof"), 0o644); err != nil {
		t.Fatalf("writing an ACME challenge file: %v", err)
	}

	if got := get("/.well-known/acme-challenge/token"); got != http.StatusOK {
		t.Errorf("an existing ACME challenge must stay reachable for a denied client: got %d, want 200", got)
	}

	payload["ip_rules"] = []map[string]string{
		{"action": "deny", "cidr": "127.0.0.0/8"},
		{"action": "allow", "cidr": "127.0.0.1"},
	}

	updated, err := capability.Apply(ctx, newOp(protocol.OperationUpdate, resourceID, newTestUUID(), 2, payload))
	if err != nil || updated.Status != protocol.StatusApplied {
		t.Fatalf("update: status=%s err=%v errors=%+v", updated.Status, err, updated.Errors)
	}

	// A reload returns before the new workers take over, so poll briefly.
	got := 0
	for range 40 {
		if got = get("/anything"); got == http.StatusNotFound {
			break
		}

		time.Sleep(50 * time.Millisecond)
	}

	if got != http.StatusNotFound {
		t.Errorf("allowed exception: got %d, want 404 (served, no such file)", got)
	}
}

// TestRedirectsAgainstARealNginx proves, against a real nginx, an exact
// redirect, a prefix redirect that appends the rest of the path, and that a
// whole-site prefix redirect does not swallow the ACME challenge path.
func TestRedirectsAgainstARealNginx(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "redirects.contract.test"

	payload := nginxPayload(domain, "127.0.0.1", false)
	payload["redirects"] = []map[string]any{
		{"source": "/old.html", "target": "/new", "status": 301, "prefix": false},
		{"source": "/", "target": "https://elsewhere.example", "status": 302, "prefix": true},
	}

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, payload))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	client := &http.Client{
		Transport:     &http.Transport{DisableKeepAlives: true},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}

	get := func(path string) (int, string) {
		req, err := http.NewRequest(http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d%s", d.Port, path), nil)
		if err != nil {
			t.Fatalf("building request: %v", err)
		}
		req.Host = domain

		resp, err := client.Do(req)
		if err != nil {
			t.Fatalf("request failed: %v", err)
		}
		defer func() { _ = resp.Body.Close() }()

		return resp.StatusCode, resp.Header.Get("Location")
	}

	// nginx turns a path target into an absolute URL on the same host.
	if code, location := get("/old.html"); code != http.StatusMovedPermanently || !strings.HasPrefix(location, "http://"+domain) || !strings.HasSuffix(location, "/new") {
		t.Errorf("exact redirect: got %d %q, want 301 to /new on the same host", code, location)
	}

	if code, location := get("/some/page"); code != http.StatusFound || location != "https://elsewhere.example/some/page" {
		t.Errorf("whole-site prefix redirect: got %d %q, want 302 https://elsewhere.example/some/page", code, location)
	}

	if err := os.WriteFile(filepath.Join(d.Config.AcmeChallengeDir, "token"), []byte("proof"), 0o644); err != nil {
		t.Fatalf("writing an ACME challenge file: %v", err)
	}

	if code, _ := get("/.well-known/acme-challenge/token"); code != http.StatusOK {
		t.Errorf("the ACME challenge must not be redirected: got %d, want 200", code)
	}

	if code, _ := get("/__lesta-health__"); code != http.StatusOK {
		t.Errorf("the health path must not be redirected: got %d, want 200", code)
	}
}

// sha512CryptHash returns a SHA-512 crypt hash of password, or skips the test:
// nginx verifies it with the system's crypt(3), which only Linux's libxcrypt
// understands, so the real check runs in CI and on a node, not on a Mac.
func sha512CryptHash(t *testing.T, password string) string {
	t.Helper()

	out, err := exec.Command("openssl", "passwd", "-6", "-salt", "abcdefgh", password).Output()
	if err != nil || !strings.HasPrefix(string(out), "$6$") {
		t.Skip("openssl cannot produce a SHA-512 crypt hash here")
	}

	return strings.TrimSpace(string(out))
}

// TestProtectedDirectoryAgainstARealNginx proves, against a real nginx, that a
// protected directory asks for a login and accepts only the right one, that
// the rest of the site stays open, that the 401 keeps its WWW-Authenticate
// header with the custom error page, and that the htpasswd files follow the
// generations: a changed user list gets a new file and the old one is pruned,
// and a deleted domain leaves none behind.
func TestProtectedDirectoryAgainstARealNginx(t *testing.T) {
	requireRealNginx(t)

	hash := sha512CryptHash(t, "correct horse")
	otherHash := sha512CryptHash(t, "battery staple")

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.AuthDir = t.TempDir()
	capability := nginx.New(cfg)
	ctx := context.Background()

	resourceID := newTestUUID()
	domain := "private.contract.test"

	payload := nginxPayload(domain, "127.0.0.1", false)
	payload["protected_dirs"] = []map[string]any{{
		"path": "/members", "realm": "Members area",
		"users": []map[string]string{{"username": "alice", "hash": hash}},
	}}

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, payload))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	client := &http.Client{Transport: &http.Transport{DisableKeepAlives: true}}

	get := func(path, user, password string) (int, string, string) {
		req, err := http.NewRequest(http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d%s", d.Port, path), nil)
		if err != nil {
			t.Fatalf("building request: %v", err)
		}
		req.Host = domain

		if user != "" {
			req.SetBasicAuth(user, password)
		}

		resp, err := client.Do(req)
		if err != nil {
			t.Fatalf("request failed: %v", err)
		}
		defer func() { _ = resp.Body.Close() }()

		body, _ := io.ReadAll(resp.Body)

		return resp.StatusCode, resp.Header.Get("WWW-Authenticate"), string(body)
	}

	if code, challenge, body := get("/members/page.html", "", ""); code != http.StatusUnauthorized || !strings.Contains(challenge, "Members area") || !strings.Contains(body, "Sign in required") {
		t.Errorf("no credentials: got %d challenge %q body %q, want 401 with the realm and the custom page", code, challenge, body)
	}

	if code, _, _ := get("/members/page.html", "alice", "wrong"); code != http.StatusUnauthorized {
		t.Errorf("wrong password: got %d, want 401", code)
	}

	// Only Linux's crypt(3) understands $6$ hashes (see sha512CryptHash), so the
	// positive logins are checked there; every other assertion runs everywhere.
	linux := runtime.GOOS == "linux"

	if code, _, _ := get("/members/page.html", "alice", "correct horse"); linux && code != http.StatusNotFound {
		t.Errorf("right password: got %d, want 404 (past the login, no such file)", code)
	}

	if code, _, _ := get("/open.html", "", ""); code != http.StatusNotFound {
		t.Errorf("outside the directory: got %d, want 404 (no login asked)", code)
	}

	authFiles := func() []string {
		matches, _ := filepath.Glob(filepath.Join(cfg.AuthDir, resourceID+".*.htpasswd"))

		return matches
	}

	if len(authFiles()) != 1 {
		t.Fatalf("expected one htpasswd file after create, got %v", authFiles())
	}

	payload["protected_dirs"] = []map[string]any{{
		"path": "/members", "realm": "Members area",
		"users": []map[string]string{{"username": "bob", "hash": otherHash}},
	}}

	updated, err := capability.Apply(ctx, newOp(protocol.OperationUpdate, resourceID, newTestUUID(), 2, payload))
	if err != nil || updated.Status != protocol.StatusApplied {
		t.Fatalf("update: status=%s err=%v errors=%+v", updated.Status, err, updated.Errors)
	}

	// The replaced list's file is kept for the grace period: nginx workers still
	// draining under the old configuration need it, and so would a rollback.
	if len(authFiles()) != 2 {
		t.Errorf("the replaced user list's file must survive the grace period, got %v", authFiles())
	}

	old := time.Now().Add(-time.Hour)
	for _, file := range authFiles() {
		_ = os.Chtimes(file, old, old)
	}

	// Rendering the same list again keeps the current file and prunes the stale one.
	again, err := capability.Apply(ctx, newOp(protocol.OperationUpdate, resourceID, newTestUUID(), 3, payload))
	if err != nil || again.Status != protocol.StatusApplied {
		t.Fatalf("second update: status=%s err=%v errors=%+v", again.Status, err, again.Errors)
	}

	if len(authFiles()) != 1 {
		t.Errorf("the stale file must be pruned once it is past the grace period, got %v", authFiles())
	}

	// A reload returns before the new workers take over, so poll briefly.
	if linux {
		got := 0
		for range 40 {
			if got, _, _ = get("/members/page.html", "bob", "battery staple"); got == http.StatusNotFound {
				break
			}

			time.Sleep(50 * time.Millisecond)
		}

		if got != http.StatusNotFound {
			t.Errorf("the new user: got %d, want 404 (past the login)", got)
		}
	}

	// The test backdated and pruned the first list's file itself, so workers still
	// draining under the first configuration may answer 403 for a moment.
	removed := 0
	for range 40 {
		if removed, _, _ = get("/members/page.html", "alice", "correct horse"); removed == http.StatusUnauthorized {
			break
		}

		time.Sleep(50 * time.Millisecond)
	}

	if removed != http.StatusUnauthorized {
		t.Errorf("the removed user must be refused: got %d, want 401", removed)
	}

	deleted, err := capability.Apply(ctx, newOp(protocol.OperationDelete, resourceID, newTestUUID(), 4, payload))
	if err != nil || deleted.Status != protocol.StatusApplied {
		t.Fatalf("delete: status=%s err=%v errors=%+v", deleted.Status, err, deleted.Errors)
	}

	if len(authFiles()) != 0 {
		t.Errorf("a deleted domain must leave no htpasswd file, got %v", authFiles())
	}
}

func TestProtectedDirectoriesAreRefusedOnANodeWithoutAnAuthDirectory(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	capability := nginx.New(d.Config)

	payload := nginxPayload("noauth.contract.test", "127.0.0.1", false)
	payload["protected_dirs"] = []map[string]any{{
		"path": "/members", "realm": "R",
		"users": []map[string]string{{"username": "alice", "hash": "$6$abcdefgh$" + strings.Repeat("A", 86)}},
	}}

	result, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, newTestUUID(), newTestUUID(), 1, payload))
	if err != nil || result.Status != protocol.StatusRejected {
		t.Fatalf("expected a rejection, got status=%s err=%v", result.Status, err)
	}
}

// TestDocrootRefusesSymlinksToFilesTheTenantDoesNotOwn proves, against a real nginx, that a link
// in a domain's docroot to a file someone else owns (the panel's .env) is refused, while a link to
// a file of the link's own owner is still served. nginx reads as a user that may read such files.
func TestDocrootRefusesSymlinksToFilesTheTenantDoesNotOwn(t *testing.T) {
	requireRealNginx(t)

	d := newDisposableNginx(t)
	cfg := d.Config
	cfg.AccountsRoot = t.TempDir()
	resourceID := newTestUUID()
	domain := "symlink.contract.test"

	created, err := nginx.New(cfg).Apply(context.Background(), newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, nginxPayload(domain, "127.0.0.1", false)))
	if err != nil || created.Status != protocol.StatusApplied {
		t.Fatalf("create: status=%s err=%v errors=%+v", created.Status, err, created.Errors)
	}

	// The default template's docroot, with no account: AccountsRoot/domains/<id>/public.
	docroot := filepath.Join(cfg.AccountsRoot, "domains", resourceID, "public")
	if err := os.MkdirAll(docroot, 0o755); err != nil {
		t.Fatal(err)
	}

	own := filepath.Join(t.TempDir(), "own.txt")
	if err := os.WriteFile(own, []byte("CONTENT own"), 0o644); err != nil {
		t.Fatal(err)
	}

	// A readable file of another owner: root's when the test runs as anyone else, nobody's when
	// it runs as root.
	foreign := "/etc/hostname"
	if os.Geteuid() == 0 {
		foreign = filepath.Join(t.TempDir(), "foreign.txt")
		if err := os.WriteFile(foreign, []byte("CONTENT foreign"), 0o644); err != nil {
			t.Fatal(err)
		}

		if err := os.Chown(foreign, 65534, 65534); err != nil {
			t.Fatal(err)
		}
	}

	for name, target := range map[string]string{"own.txt": own, "foreign.txt": foreign} {
		if err := os.Symlink(target, filepath.Join(docroot, name)); err != nil {
			t.Fatal(err)
		}
	}

	for name, served := range map[string]bool{"own.txt": true, "foreign.txt": false} {
		req, err := http.NewRequest(http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d/%s", d.Port, name), nil)
		if err != nil {
			t.Fatal(err)
		}
		req.Host = domain

		resp, err := (&http.Client{Timeout: 5 * time.Second}).Do(req)
		if err != nil {
			t.Fatal(err)
		}

		_, _ = io.ReadAll(resp.Body)
		_ = resp.Body.Close()

		if got := resp.StatusCode == http.StatusOK; got != served {
			t.Fatalf("%s: served %v (status %d), want %v", name, got, resp.StatusCode, served)
		}
	}
}
