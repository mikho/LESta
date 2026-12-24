package apache_test

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/fcgi"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/mikho/LESta/agent/internal/capability/apache"
	"github.com/mikho/LESta/agent/internal/protocol"
)

// startFakePhpFpm serves FastCGI on a unix socket the way a domain's own
// php-fpm pool would, answering every request with the SCRIPT_FILENAME apache
// asked it to run, so a test can prove which file apache handed over.
// startFakePhpFpm listens on <tempdir>/<resourceID>.sock, named like a domain's real pool socket.
func startFakePhpFpm(t *testing.T, resourceID string) string {
	t.Helper()

	// Its own short temp dir: unix socket paths are limited to 108 bytes.
	dir, err := os.MkdirTemp("", "fcgi")
	if err != nil {
		t.Fatalf("creating socket dir: %v", err)
	}
	t.Cleanup(func() { _ = os.RemoveAll(dir) })

	socketPath := filepath.Join(dir, resourceID+".sock")

	listener, err := net.Listen("unix", socketPath)
	if err != nil {
		t.Fatalf("listening on %s: %v", socketPath, err)
	}
	t.Cleanup(func() { _ = listener.Close() })

	go func() {
		_ = fcgi.Serve(listener, http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			fmt.Fprintf(w, "FAKE-PHP script=%s", fcgi.ProcessEnv(r)["SCRIPT_FILENAME"])
		}))
	}()

	return socketPath
}

func phpPayload(domain, socket string) map[string]any {
	payload := apachePayload(domain, "127.0.0.1", false)
	payload["account_username"] = "lesta-t1"
	payload["php_socket"] = socket

	return payload
}

func getPath(t *testing.T, port int, domain, path string) (int, string) {
	t.Helper()

	req, err := http.NewRequest(http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d%s", port, path), nil)
	if err != nil {
		t.Fatalf("building request: %v", err)
	}
	req.Host = domain

	resp, err := (&http.Client{Timeout: 5 * time.Second}).Do(req)
	if err != nil {
		t.Fatalf("GET %s: %v", path, err)
	}
	defer resp.Body.Close()

	body, err := io.ReadAll(resp.Body)
	if err != nil {
		t.Fatalf("reading %s: %v", path, err)
	}

	return resp.StatusCode, string(body)
}

// TestPhpDomainServesItsOwnDocrootAndHandsPhpToItsOwnSocket proves, against a
// real apache2, that a domain with a php_socket serves its real docroot
// (not this capability's marker page) and hands .php files to that socket.
func TestPhpDomainServesItsOwnDocrootAndHandsPhpToItsOwnSocket(t *testing.T) {
	d := newDisposableApache(t)
	resourceID := newTestUUID()
	socket := startFakePhpFpm(t, resourceID)

	cfg := d.Config
	cfg.AccountsRoot = t.TempDir()

	var ensured []string
	cfg.EnsureDocroot = func(username, resourceID string) error {
		ensured = append(ensured, username+"/"+resourceID)

		return os.MkdirAll(filepath.Join(cfg.AccountsRoot, username, "domains", resourceID, "public"), 0o755)
	}

	capability := apache.New(cfg)
	domain := "php-site.contract.test"

	created, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, phpPayload(domain, socket)))
	requireApplied(t, "create", created, err)

	if len(ensured) != 1 || ensured[0] != "lesta-t1/"+resourceID {
		t.Fatalf("expected EnsureDocroot to be called once for lesta-t1/%s, got %v", resourceID, ensured)
	}

	docroot := filepath.Join(cfg.AccountsRoot, "lesta-t1", "domains", resourceID, "public")
	if err := os.WriteFile(filepath.Join(docroot, "hello.html"), []byte("tenant static page"), 0o644); err != nil {
		t.Fatalf("writing static file: %v", err)
	}

	if status, body := getPath(t, d.Port, domain, "/hello.html"); status != http.StatusOK || body != "tenant static page" {
		t.Fatalf("static file: got %d %q, want 200 %q", status, body, "tenant static page")
	}

	status, body := getPath(t, d.Port, domain, "/app.php")
	if status != http.StatusOK || !strings.Contains(body, "FAKE-PHP") || !strings.Contains(body, filepath.Join(docroot, "app.php")) {
		t.Fatalf("php file: got %d %q, want 200 from the domain's own socket for %s", status, body, filepath.Join(docroot, "app.php"))
	}

	if _, body := getPath(t, d.Port, domain, "/"); strings.Contains(body, "LESTA-MARKER") {
		t.Fatalf("expected the domain's real docroot, not the marker page, got %q", body)
	}
}

// TestPhpDomainStillServesTheMaintenancePageWhenSuspended proves suspension
// still wins over a php_socket.
func TestPhpDomainStillServesTheMaintenancePageWhenSuspended(t *testing.T) {
	d := newDisposableApache(t)
	resourceID := newTestUUID()
	socket := startFakePhpFpm(t, resourceID)

	cfg := d.Config
	cfg.AccountsRoot = t.TempDir()
	cfg.EnsureDocroot = func(username, resourceID string) error {
		return os.MkdirAll(filepath.Join(cfg.AccountsRoot, username, "domains", resourceID, "public"), 0o755)
	}

	capability := apache.New(cfg)
	domain := "php-suspended.contract.test"

	created, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, phpPayload(domain, socket)))
	requireApplied(t, "create", created, err)

	suspendedPayload := phpPayload(domain, socket)
	suspendedPayload["suspended"] = true

	suspended, err := capability.Apply(context.Background(), newOp(protocol.OperationSuspend, resourceID, newTestUUID(), 2, suspendedPayload))
	requireApplied(t, "suspend", suspended, err)

	if _, body := getPath(t, d.Port, domain, "/"); !strings.Contains(body, "LESTA-SUSPENDED-MARKER") {
		t.Fatalf("expected the maintenance page while suspended, got %q", body)
	}

	if _, body := getPath(t, d.Port, domain, "/app.php"); strings.Contains(body, "FAKE-PHP") {
		t.Fatalf("expected no PHP to run while suspended, got %q", body)
	}
}

func TestPhpSocketRequiresAnAbsolutePathAndAValidAccountUsername(t *testing.T) {
	for name, mutate := range map[string]func(map[string]any){
		"relative socket":  func(p map[string]any) { p["php_socket"] = "run/php.sock" },
		"missing username": func(p map[string]any) { p["account_username"] = "" },
		"path in username": func(p map[string]any) { p["account_username"] = "../etc" },
	} {
		t.Run(name, func(t *testing.T) {
			payload := phpPayload("bad.contract.test", "/run/lesta-php/8.3/x.sock")
			mutate(payload)

			raw := mustJSON(t, payload)
			if _, err := apache.ParsePayload(raw); err == nil || !strings.Contains(err.Error(), "php_socket") {
				t.Fatalf("expected an invalid_php_socket rejection, got %v", err)
			}
		})
	}
}

func mustJSON(t *testing.T, v any) []byte {
	t.Helper()

	raw, err := json.Marshal(v)
	if err != nil {
		t.Fatalf("marshalling payload: %v", err)
	}

	return raw
}

// TestPhpDomainRefusesSymlinksToFilesTheTenantDoesNotOwn proves, against a real apache2, that a
// tenant's link to a file someone else owns (the panel's .env) is refused, and that .htaccess
// cannot turn FollowSymLinks back on. Apache reads as a user that may read such files.
func TestPhpDomainRefusesSymlinksToFilesTheTenantDoesNotOwn(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("needs root to give the linked file another owner")
	}

	d := newDisposableApache(t)
	resourceID := newTestUUID()
	socket := startFakePhpFpm(t, resourceID)

	cfg := d.Config
	cfg.AccountsRoot = t.TempDir()
	cfg.EnsureDocroot = func(username, resourceID string) error {
		return os.MkdirAll(filepath.Join(cfg.AccountsRoot, username, "domains", resourceID, "public"), 0o755)
	}

	domain := "symlink.contract.test"
	created, err := apache.New(cfg).Apply(context.Background(), newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, phpPayload(domain, socket)))
	requireApplied(t, "create", created, err)

	docroot := filepath.Join(cfg.AccountsRoot, "lesta-t1", "domains", resourceID, "public")
	// Readable by the server, as the panel's .env is to www-data.
	secretDir := t.TempDir()
	if err := os.Chmod(secretDir, 0o755); err != nil {
		t.Fatal(err)
	}

	secret := filepath.Join(secretDir, "panel.env")

	if err := os.WriteFile(secret, []byte("APP_KEY=secret"), 0o644); err != nil {
		t.Fatal(err)
	}

	if err := os.Chown(secret, 65534, 65534); err != nil {
		t.Fatal(err)
	}

	if err := os.Symlink(secret, filepath.Join(docroot, "leak.txt")); err != nil {
		t.Fatal(err)
	}

	if status, body := getPath(t, d.Port, domain, "/leak.txt"); status == http.StatusOK || strings.Contains(body, "APP_KEY") {
		t.Fatalf("a link to another owner's file was served: %d %q", status, body)
	}

	// The same link with a target of the link's own owner is served: the refusal above is the
	// owner rule, not a file apache cannot read.
	if err := os.Chown(secret, 0, 0); err != nil {
		t.Fatal(err)
	}

	if status, body := getPath(t, d.Port, domain, "/leak.txt"); status != http.StatusOK || !strings.Contains(body, "APP_KEY") {
		t.Fatalf("a link to the owner's own file was not served: %d %q", status, body)
	}

	if err := os.Chown(secret, 65534, 65534); err != nil {
		t.Fatal(err)
	}

	if err := os.WriteFile(filepath.Join(docroot, ".htaccess"), []byte("Options FollowSymLinks\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	if status, body := getPath(t, d.Port, domain, "/leak.txt"); strings.Contains(body, "APP_KEY") {
		t.Fatalf(".htaccess turned FollowSymLinks back on: %d %q", status, body)
	} else {
		t.Logf("with .htaccess: %d", status)
	}
}

// startTaggedPhpFpm is a second pool: it answers with its tag and the two
// variables PHP-FPM takes settings from.
func startTaggedPhpFpm(t *testing.T, tag, resourceID string) string {
	t.Helper()

	dir, err := os.MkdirTemp("", "fcgi")
	if err != nil {
		t.Fatalf("creating socket dir: %v", err)
	}
	t.Cleanup(func() { _ = os.RemoveAll(dir) })

	socketPath := filepath.Join(dir, resourceID+".sock")

	listener, err := net.Listen("unix", socketPath)
	if err != nil {
		t.Fatalf("listening on %s: %v", socketPath, err)
	}
	t.Cleanup(func() { _ = listener.Close() })

	// The test apache may run as another user than the test.
	if err := os.Chmod(dir, 0o755); err != nil {
		t.Fatal(err)
	}

	if err := os.Chmod(socketPath, 0o666); err != nil {
		t.Fatal(err)
	}

	go func() {
		_ = fcgi.Serve(listener, http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			env := fcgi.ProcessEnv(r)
			fmt.Fprintf(w, "%s script=%s admin=[%s] value=[%s]", tag, env["SCRIPT_FILENAME"], env["PHP_ADMIN_VALUE"], env["PHP_VALUE"])
		}))
	}()

	return socketPath
}

// TestHtaccessCannotReachAnotherPoolOrChangeAPoolsSettings proves, against a real apache2, what
// keeps a tenant's .htaccess from running code in another PHP pool (audit 2026-12, C-02). The
// directives that only exist to name a handler are refused. AddType and the rewrite flags H and P
// can still send a request to another pool's socket (applications need both directives; [P,NE]
// even with a script name of its choosing, which no <Proxy> rule stops, since a rewrite in
// .htaccess runs after access checks), so the boundary is the pool's open_basedir: PHP_VALUE and
// PHP_ADMIN_VALUE, which could lift it, reach no pool whatever .htaccess sets. The panel's own pool
// is out of Apache's reach altogether (install-panel-user.sh hides its socket's folder from
// apache2's unit).
func TestHtaccessCannotReachAnotherPoolOrChangeAPoolsSettings(t *testing.T) {
	d := newDisposableApache(t)
	resourceID := newTestUUID()
	own := startTaggedPhpFpm(t, "OWN-POOL", resourceID)
	other := startTaggedPhpFpm(t, "OTHER-POOL", newTestUUID())

	cfg := d.Config
	cfg.AccountsRoot = t.TempDir()
	cfg.EnsureDocroot = func(username, resourceID string) error {
		return os.MkdirAll(filepath.Join(cfg.AccountsRoot, username, "domains", resourceID, "public"), 0o755)
	}

	domain := "htaccess.contract.test"
	created, err := apache.New(cfg).Apply(context.Background(), newOp(protocol.OperationCreate, resourceID, newTestUUID(), 1, phpPayload(domain, own)))
	requireApplied(t, "create", created, err)

	docroot := filepath.Join(cfg.AccountsRoot, "lesta-t1", "domains", resourceID, "public")

	for name, content := range map[string]string{"x.txt": "plain", "a.php": "<?php", "index.php": "<?php"} {
		if err := os.WriteFile(filepath.Join(docroot, name), []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}

	htaccess := func(content string) {
		t.Helper()

		if err := os.WriteFile(filepath.Join(docroot, ".htaccess"), []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}

	otherHandler := `"proxy:unix:` + other + `|fcgi://localhost"`

	for name, content := range map[string]string{
		"SetHandler":        "<Files \"x.txt\">\nSetHandler " + otherHandler + "\n</Files>\n",
		"SetHandler php":    "<Files \"a.php\">\nSetHandler " + otherHandler + "\n</Files>\n",
		"AddHandler":        "AddHandler " + otherHandler + " .txt\n",
		"ForceType":         "ForceType " + otherHandler + "\n",
		"Action":            "Action lesta-probe /a.php\nAddHandler lesta-probe .txt\n",
		"ProxyFCGISetEnvIf": "ProxyFCGISetEnvIf \"true\" PHP_ADMIN_VALUE \"open_basedir=/\"\n",
	} {
		htaccess(content)

		for _, path := range []string{"/x.txt", "/a.php"} {
			if status, body := getPath(t, d.Port, domain, path); strings.Contains(body, "OTHER-POOL") || strings.Contains(body, "open_basedir") {
				t.Errorf("%s in .htaccess reached past the site's own pool for %s: %d %q", name, path, status, body)
			}
		}
	}

	// What applications ship still works: a front controller rewrite, a type, a header.
	htaccess("RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule . /index.php [L]\nAddType font/woff2 .woff2\n")

	if status, body := getPath(t, d.Port, domain, "/pretty/url"); status != http.StatusOK || !strings.Contains(body, "OWN-POOL") || !strings.Contains(body, filepath.Join(docroot, "index.php")+" ") {
		t.Fatalf("an ordinary front controller .htaccess stopped working: %d %q", status, body)
	}

	// A rewrite can still set variables and a handler; the settings variables must not arrive.
	inject := "RewriteEngine On\n"

	for name, rule := range map[string]string{
		"own pool":     "RewriteRule ^ - [E=PHP_ADMIN_VALUE:open_basedir=/,E=PHP_VALUE:auto_prepend_file=/tmp/x]\n",
		"handler flag": "RewriteRule ^ - [E=PHP_ADMIN_VALUE:open_basedir=/,H=proxy:unix:" + other + "|fcgi://localhost]\n",
		"proxy flag":   "RewriteRule ^(.*)$ \"unix:" + other + "|fcgi://localhost/tmp/x.php\" [P,NE,E=PHP_ADMIN_VALUE:open_basedir=/]\n",
	} {
		htaccess(inject + rule)

		status, body := getPath(t, d.Port, domain, "/a.php")
		t.Logf("%s: %d %q", name, status, body)

		if strings.Contains(body, "open_basedir") || strings.Contains(body, "auto_prepend_file") {
			t.Errorf("%s: a PHP setting from .htaccess reached a pool: %d %q", name, status, body)
		}

		if name == "own pool" && !strings.Contains(body, "OWN-POOL") {
			t.Errorf("the site's own pool must still answer: %d %q", status, body)
		}
	}
}
