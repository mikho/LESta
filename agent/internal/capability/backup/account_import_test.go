package backup_test

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/mikho/LESta/agent/internal/capability/backup"
	"github.com/mikho/LESta/agent/internal/protocol"
)

// plainBackupOf makes a backup of the harness account and returns it as the plain
// tar.gz a download produces.
func plainBackupOf(t *testing.T, h *accountHarness, parts ...string) []byte {
	t.Helper()

	panel := newFakePanel(t)
	cfg := h.cfg
	cfg.ControlPlaneURL = panel.server.URL
	capability := backup.New(cfg)
	key := newTestEncryptionKey()
	resourceID := newTestUUID()

	created, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, resourceID, newTestUUID(), map[string]any{"encryption_key": key, "account": h.account(parts...)}))
	requireStatus(t, "create", created, err, protocol.StatusApplied)

	path := filepath.Join(h.cfg.ArtifactsRoot, "accounts", h.username, resourceID+".acct.enc")

	downloaded, err := capability.Apply(context.Background(), newOp(protocol.OperationObserve, resourceID, newTestUUID(), map[string]any{
		"encryption_key": key, "artifact_path": path, "account": h.account(parts...), "upload_url": panel.url(), "upload_token": uploadToken,
	}))
	requireStatus(t, "download", downloaded, err, protocol.StatusApplied)

	return panel.body.Bytes()
}

// importToken is the one-time token the fake panel accepts for a file to import.
var importToken = strings.Repeat("cd", 32)

// serveImport serves body as the panel's one-time import address, over TLS like
// the real one.
func serveImport(t *testing.T, body []byte) string {
	t.Helper()

	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet {
			http.Error(w, "method", http.StatusMethodNotAllowed)

			return
		}

		if r.Header.Get("Authorization") != "Bearer "+importToken {
			http.Error(w, "token", http.StatusNotFound)

			return
		}

		_, _ = w.Write(body)
	}))
	t.Cleanup(server.Close)

	return server.URL + "/agent/v1/account-backup-imports"
}

func tarGz(t *testing.T, files map[string]string, order []string) []byte {
	t.Helper()

	var buf bytes.Buffer

	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)

	for _, name := range order {
		content := files[name]
		if err := tw.WriteHeader(&tar.Header{Name: name, Mode: 0o644, Size: int64(len(content)), Typeflag: tar.TypeReg}); err != nil {
			t.Fatal(err)
		}

		_, _ = tw.Write([]byte(content))
	}

	_ = tw.Close()
	_ = gz.Close()

	return buf.Bytes()
}

func TestAccountImportFromTheControlPlaneThenRestore(t *testing.T) {
	h := newAccountHarness(t)
	plain := plainBackupOf(t, h, "files", "databases")

	sourceURL := serveImport(t, plain)
	h.cfg.ControlPlaneURL = sourceURL
	capability := backup.New(h.cfg)
	ctx := context.Background()
	key := newTestEncryptionKey()
	resourceID := newTestUUID()

	imported, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), map[string]any{
		"encryption_key": key, "account": h.account("files", "databases", "mail"), "source_url": sourceURL, "source_token": importToken,
	}))
	requireStatus(t, "import", imported, err, protocol.StatusApplied)

	if !strings.Contains(imported.Data.String(), `"parts":["files","databases"]`) {
		t.Errorf("the parts must come from the file, not the request: %s", imported.Data.String())
	}

	path := filepath.Join(h.cfg.ArtifactsRoot, "accounts", h.username, resourceID+".acct.enc")

	sealed, _ := os.ReadFile(path)
	if strings.Contains(string(sealed), "original") {
		t.Errorf("an imported backup must be sealed like any other")
	}

	if leftovers, _ := filepath.Glob(filepath.Join(h.cfg.ArtifactsRoot, "accounts", h.username, ".import-*")); len(leftovers) != 0 {
		t.Errorf("the temporary file must be removed: %v", leftovers)
	}

	if err := os.WriteFile(filepath.Join(h.siteDir, "index.html"), []byte("<h1>defaced</h1>"), 0o644); err != nil {
		t.Fatal(err)
	}

	restored, err := capability.Apply(ctx, newOp(protocol.OperationRestore, resourceID, newTestUUID(), map[string]any{
		"encryption_key": key, "artifact_path": path, "account": h.account("files"),
	}))
	requireStatus(t, "restore", restored, err, protocol.StatusApplied)

	if got, _ := os.ReadFile(filepath.Join(h.siteDir, "index.html")); string(got) != "<h1>original</h1>" {
		t.Errorf("the imported backup did not restore: %q", got)
	}
}

func TestAccountImportRefusesFilesThatAreNotThisAccountsBackup(t *testing.T) {
	h := newAccountHarness(t)
	manifest := func(username string) string {
		return `{"version":1,"username":"` + username + `","parts":["files"],"created":"2026-10-09T00:00:00Z"}`
	}

	cases := map[string][]byte{
		"not gzip":          []byte("hello"),
		"no manifest first": tarGz(t, map[string]string{"files/x/a": "a", "manifest.json": manifest(h.username)}, []string{"files/x/a", "manifest.json"}),
		"another account":   tarGz(t, map[string]string{"manifest.json": manifest("someoneelse"), "files/x/a": "a"}, []string{"manifest.json", "files/x/a"}),
		"unsafe name":       tarGz(t, map[string]string{"manifest.json": manifest(h.username), "files/x/../../etc/passwd": "x"}, []string{"manifest.json", "files/x/../../etc/passwd"}),
		"nothing in it":     tarGz(t, map[string]string{"manifest.json": manifest(h.username)}, []string{"manifest.json"}),
		"bad manifest":      tarGz(t, map[string]string{"manifest.json": "{}"}, []string{"manifest.json"}),
		// A backup leaves Dovecot's index files out; Dovecot would read one as its own (audit A-13).
		"a dovecot index":      tarGz(t, map[string]string{"manifest.json": manifest(h.username), "mail/example.com/alice/dovecot.index": "x"}, []string{"manifest.json", "mail/example.com/alice/dovecot.index"}),
		"a dovecot list index": tarGz(t, map[string]string{"manifest.json": manifest(h.username), "mail/example.com/alice/.Sent/dovecot.list.index.log": "x"}, []string{"manifest.json", "mail/example.com/alice/.Sent/dovecot.list.index.log"}),
	}

	for name, body := range cases {
		resourceID := newTestUUID()
		sourceURL := serveImport(t, body)
		h.cfg.ControlPlaneURL = sourceURL
		capability := backup.New(h.cfg)

		result, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, resourceID, newTestUUID(), map[string]any{
			"encryption_key": newTestEncryptionKey(), "account": h.account("files"), "source_url": sourceURL, "source_token": importToken,
		}))
		requireStatus(t, name, result, err, protocol.StatusFailed)
		requireErrorCode(t, name, result, "import_invalid")

		if _, err := os.Stat(filepath.Join(h.cfg.ArtifactsRoot, "accounts", h.username, resourceID+".acct.enc")); err == nil {
			t.Errorf("%s: nothing may be kept for a refused file", name)
		}
	}
}

// TestAccountImportRefusesAnArchiveOfTooManyEntries is audit A-13: an import counts entries, so a
// file of millions of empty entries cannot run a restore for hours or fill the mail root's inodes.
func TestAccountImportRefusesAnArchiveOfTooManyEntries(t *testing.T) {
	h := newAccountHarness(t)
	defer backup.SetMaxArchiveEntriesForTest(4)()

	manifest := `{"version":1,"username":"` + h.username + `","parts":["files"],"created":"2026-10-09T00:00:00Z"}`
	files := map[string]string{"manifest.json": manifest}
	order := []string{"manifest.json"}

	for _, name := range []string{"a", "b", "c", "d"} {
		files["files/x/"+name] = name
		order = append(order, "files/x/"+name)
	}

	resourceID := newTestUUID()
	sourceURL := serveImport(t, tarGz(t, files, order))
	h.cfg.ControlPlaneURL = sourceURL
	capability := backup.New(h.cfg)

	result, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, resourceID, newTestUUID(), map[string]any{
		"encryption_key": newTestEncryptionKey(), "account": h.account("files"), "source_url": sourceURL, "source_token": importToken,
	}))
	requireStatus(t, "too many entries", result, err, protocol.StatusFailed)
	requireErrorCode(t, "too many entries", result, "import_invalid")

	if !strings.Contains(result.Errors[0].Message, "more than 4 entries") {
		t.Errorf("got %q, want the entry cap", result.Errors[0].Message)
	}
}

// TestAccountImportFetchesOnlyFromTheControlPlane is audit A-31: an import address on another host
// or port is refused before the node connects to it, so the token is never sent there.
func TestAccountImportFetchesOnlyFromTheControlPlane(t *testing.T) {
	h := newAccountHarness(t)

	var fetched bool
	elsewhere := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { fetched = true }))
	t.Cleanup(elsewhere.Close)

	panel := newFakePanel(t)
	h.cfg.ControlPlaneURL = panel.server.URL
	capability := backup.New(h.cfg)

	result, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, newTestUUID(), newTestUUID(), map[string]any{
		"encryption_key": newTestEncryptionKey(), "account": h.account("files"), "source_url": elsewhere.URL + "/agent/v1/account-backup-imports", "source_token": importToken,
	}))
	requireStatus(t, "another host", result, err, protocol.StatusFailed)
	requireErrorCode(t, "another host", result, "import_fetch_failed")

	if fetched {
		t.Error("the import connected to a host that is not the control plane")
	}
}

func TestAccountImportRefusesABadSourceAddress(t *testing.T) {
	h := newAccountHarness(t)
	capability := backup.New(h.cfg)

	result, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, newTestUUID(), newTestUUID(), map[string]any{
		"encryption_key": newTestEncryptionKey(), "account": h.account("files"), "source_url": "http://127.0.0.1:1/etc/passwd",
	}))
	requireStatus(t, "bad address", result, err, protocol.StatusFailed)
	requireErrorCode(t, "bad address", result, "import_fetch_failed")
}

func TestAccountImportRefusesPlainHTTPAndRedirects(t *testing.T) {
	h := newAccountHarness(t)

	var redirected bool
	target := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		redirected = true
	}))
	t.Cleanup(target.Close)

	redirector := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, target.URL+"/agent/v1/account-backup-imports/elsewhere", http.StatusFound)
	}))
	t.Cleanup(redirector.Close)

	client := redirector.Client()
	h.cfg.UploadClient = client
	h.cfg.ControlPlaneURL = redirector.URL
	capability := backup.New(h.cfg)

	for name, sourceURL := range map[string]string{
		"plain http": strings.Replace(redirector.URL, "https://", "http://", 1) + "/agent/v1/account-backup-imports",
		"redirect":   redirector.URL + "/agent/v1/account-backup-imports",
	} {
		result, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, newTestUUID(), newTestUUID(), map[string]any{
			"encryption_key": newTestEncryptionKey(), "account": h.account("files"), "source_url": sourceURL, "source_token": importToken,
		}))
		requireStatus(t, name, result, err, protocol.StatusFailed)
		requireErrorCode(t, name, result, "import_fetch_failed")
	}

	if redirected {
		t.Error("the import followed a redirect")
	}
}

func TestAccountImportFromTheAccountsOwnStorage(t *testing.T) {
	h := newAccountHarness(t)
	plain := plainBackupOf(t, h, "files")

	storage := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		auth := r.Header.Get("Authorization")

		switch {
		case r.Method != http.MethodGet || r.URL.Path != "/my-backups/lesta/acct/one.tar.gz":
			http.Error(w, "not found", http.StatusNotFound)
		case !strings.HasPrefix(auth, "AWS4-HMAC-SHA256 Credential=TESTACCESSKEY/") || !strings.Contains(auth, "SignedHeaders=host;x-amz-content-sha256;x-amz-date"):
			http.Error(w, "bad authorization", http.StatusForbidden)
		default:
			_, _ = w.Write(plain)
		}
	}))
	t.Cleanup(storage.Close)

	cfg := h.cfg
	cfg.StorageClient = storage.Client()
	capability := backup.New(cfg)
	destination := map[string]any{"endpoint": storage.URL, "region": "eu-west-1", "bucket": "my-backups", "access_key": "TESTACCESSKEY", "secret_key": "test-secret-key/1234"}

	imported, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, newTestUUID(), newTestUUID(), map[string]any{
		"encryption_key": newTestEncryptionKey(), "account": h.account("files"), "destination": destination, "object_key": "lesta/acct/one.tar.gz",
	}))
	requireStatus(t, "import from storage", imported, err, protocol.StatusApplied)

	missing, err := capability.Apply(context.Background(), newOp(protocol.OperationCreate, newTestUUID(), newTestUUID(), map[string]any{
		"encryption_key": newTestEncryptionKey(), "account": h.account("files"), "destination": destination, "object_key": "lesta/acct/missing.tar.gz",
	}))
	requireStatus(t, "missing object", missing, err, protocol.StatusFailed)
	requireErrorCode(t, "missing object", missing, "import_fetch_failed")
}

func TestAccountDownloadAndImportStillAcceptAnAddressWithTheTokenInItsPath(t *testing.T) {
	h := newAccountHarness(t)
	panel := newFakePanel(t)
	h.cfg.ControlPlaneURL = panel.server.URL
	capability := backup.New(h.cfg)
	ctx := context.Background()
	key := newTestEncryptionKey()
	resourceID := newTestUUID()

	created, err := capability.Apply(ctx, newOp(protocol.OperationCreate, resourceID, newTestUUID(), map[string]any{"encryption_key": key, "account": h.account("files")}))
	requireStatus(t, "create", created, err, protocol.StatusApplied)

	path := filepath.Join(h.cfg.ArtifactsRoot, "accounts", h.username, resourceID+".acct.enc")

	// An operation queued by an earlier control plane: the token is the last part of the address.
	downloaded, err := capability.Apply(ctx, newOp(protocol.OperationObserve, resourceID, newTestUUID(), map[string]any{
		"encryption_key": key, "artifact_path": path, "account": h.account("files"), "upload_url": panel.url() + "/" + uploadToken,
	}))
	requireStatus(t, "legacy download", downloaded, err, protocol.StatusApplied)

	if panel.sawHeaderToken {
		t.Errorf("an address that carries its token needs no header")
	}

	badToken, err := capability.Apply(ctx, newOp(protocol.OperationObserve, resourceID, newTestUUID(), map[string]any{
		"encryption_key": key, "artifact_path": path, "account": h.account("files"), "upload_url": panel.url(), "upload_token": "not-a-token",
	}))
	requireStatus(t, "bad token", badToken, err, protocol.StatusFailed)
}
