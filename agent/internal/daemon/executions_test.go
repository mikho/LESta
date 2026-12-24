package daemon

import (
	"bytes"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"testing"
)

// job1 is a job resource_id, as the runner names its log.
const job1 = "11111111-1111-4111-8111-111111111111"

// testBudget is a whole cycle's budget, limited to limit entries.
func testBudget(limit int) *cycleBudget {
	return &cycleBudget{entries: limit, encodedBytes: maxBatchBytes, readBytes: maxCycleReadBytes}
}

func writeExecutionLog(t *testing.T, dir, resourceID string, entries ...executionLogEntry) string {
	t.Helper()

	execDir := filepath.Join(dir, "executions", "lesta-t1")
	if err := os.MkdirAll(execDir, 0o755); err != nil {
		t.Fatalf("MkdirAll: %v", err)
	}

	path := filepath.Join(execDir, resourceID+".log")

	f, err := os.OpenFile(path, os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o640)
	if err != nil {
		t.Fatalf("OpenFile: %v", err)
	}
	defer f.Close()

	for _, entry := range entries {
		line, err := json.Marshal(entry)
		if err != nil {
			t.Fatalf("Marshal: %v", err)
		}

		if _, err := f.Write(append(line, '\n')); err != nil {
			t.Fatalf("Write: %v", err)
		}
	}

	return path
}

func TestReportCronExecutionsSendsNewEntriesAndAdvancesWatermark(t *testing.T) {
	dir := t.TempDir()
	writeExecutionLog(t, dir, job1, executionLogEntry{
		StartedAt: "2026-01-01T00:00:00Z", FinishedAt: "2026-01-01T00:00:01Z", ExitCode: 0, Output: "ok",
	})

	var receivedRequests int

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		receivedRequests++

		var req cronExecutionsRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			t.Fatalf("decoding request: %v", err)
		}

		if len(req.Executions) != 1 {
			t.Fatalf("got %d executions, want 1", len(req.Executions))
		}

		if req.Executions[0].ResourceID != job1 {
			t.Errorf("ResourceID = %q, want %s", req.Executions[0].ResourceID, job1)
		}

		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	cfg := Config{
		ControlPlaneURL: server.URL,
		NodeUUID:        "node-1",
		CronStateRoot:   dir,
		WatermarkPath:   filepath.Join(dir, "watermark.json"),
	}

	if err := reportCronExecutions(server.Client(), cfg, "credential"); err != nil {
		t.Fatalf("reportCronExecutions returned error: %v", err)
	}

	if receivedRequests != 1 {
		t.Fatalf("server received %d requests, want 1", receivedRequests)
	}

	// A second call with no new entries must not POST at all.
	if err := reportCronExecutions(server.Client(), cfg, "credential"); err != nil {
		t.Fatalf("second reportCronExecutions returned error: %v", err)
	}

	if receivedRequests != 1 {
		t.Fatalf("server received %d requests after a no-op cycle, want still 1", receivedRequests)
	}
}

func TestReportCronExecutionsSkipsEmptyBatch(t *testing.T) {
	dir := t.TempDir()

	var called bool

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		called = true
	}))
	defer server.Close()

	cfg := Config{
		ControlPlaneURL: server.URL,
		CronStateRoot:   dir,
		WatermarkPath:   filepath.Join(dir, "watermark.json"),
	}

	if err := reportCronExecutions(server.Client(), cfg, "credential"); err != nil {
		t.Fatalf("reportCronExecutions returned error: %v", err)
	}

	if called {
		t.Error("server was called despite there being no execution logs at all")
	}
}

func TestReportCronExecutionsLeavesWatermarkUntouchedOnFailure(t *testing.T) {
	dir := t.TempDir()
	writeExecutionLog(t, dir, job1, executionLogEntry{
		StartedAt: "2026-01-01T00:00:00Z", FinishedAt: "2026-01-01T00:00:01Z", ExitCode: 0, Output: "ok",
	})

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusInternalServerError)
	}))
	defer server.Close()

	watermarkPath := filepath.Join(dir, "watermark.json")
	cfg := Config{
		ControlPlaneURL: server.URL,
		CronStateRoot:   dir,
		WatermarkPath:   watermarkPath,
	}

	if err := reportCronExecutions(server.Client(), cfg, "credential"); err == nil {
		t.Fatal("expected an error from a 500 response, got nil")
	}

	if _, err := os.Stat(watermarkPath); !os.IsNotExist(err) {
		t.Errorf("watermark file was written despite the POST failing: err=%v", err)
	}
}

func TestReadNewEntriesHandlesTruncationReset(t *testing.T) {
	dir := t.TempDir()
	path := writeExecutionLog(t, dir, job1, executionLogEntry{
		StartedAt: "2026-01-01T00:00:00Z", FinishedAt: "2026-01-01T00:00:01Z", ExitCode: 0, Output: "first",
	})

	// Simulate having previously recorded a watermark near runner.go's own
	// 1 MiB logCapBytes cap, then the file being reset (truncated to empty)
	// and one small new entry appended, mirroring its reset behavior. A
	// large, cap-sized prior offset (rather than the tiny pre-reset file's
	// own real size) is what makes the "current size < recorded offset"
	// truncation heuristic actually fire, matching the real scale at which
	// runner.go resets a file.
	priorOffset := int64(1 << 20)

	if err := os.Truncate(path, 0); err != nil {
		t.Fatalf("Truncate: %v", err)
	}

	f, err := os.OpenFile(path, os.O_APPEND|os.O_WRONLY, 0o640)
	if err != nil {
		t.Fatalf("OpenFile: %v", err)
	}

	entry := executionLogEntry{StartedAt: "2026-01-02T00:00:00Z", FinishedAt: "2026-01-02T00:00:01Z", ExitCode: 1, Output: "second"}
	line, _ := json.Marshal(entry)

	if _, err := f.Write(append(line, '\n')); err != nil {
		t.Fatalf("Write: %v", err)
	}
	f.Close()

	entries, offset, err := readNewEntries(path, priorOffset, "lesta-t1", job1, testBudget(maxExecutionsPerCycle))
	if err != nil {
		t.Fatalf("readNewEntries returned error: %v", err)
	}

	if len(entries) != 1 {
		t.Fatalf("got %d entries, want 1 (the post-truncation entry)", len(entries))
	}

	if entries[0].Output != "second" {
		t.Errorf("Output = %q, want %q", entries[0].Output, "second")
	}

	newInfo, err := os.Stat(path)
	if err != nil {
		t.Fatalf("Stat: %v", err)
	}

	if offset != newInfo.Size() {
		t.Errorf("offset = %d, want %d (end of the reset file)", offset, newInfo.Size())
	}
}

func TestReadNewEntriesLeavesIncompleteTrailingLineUnparsed(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, job1+".log")

	complete := executionLogEntry{StartedAt: "2026-01-01T00:00:00Z", FinishedAt: "2026-01-01T00:00:01Z", ExitCode: 0, Output: "ok"}
	completeLine, _ := json.Marshal(complete)

	// A complete line followed by a partial, unterminated line, as if the
	// writer were interrupted mid-append.
	content := string(completeLine) + "\n" + `{"started_at":"2026-01-01T00:01:00Z"`

	if err := os.WriteFile(path, []byte(content), 0o640); err != nil {
		t.Fatalf("WriteFile: %v", err)
	}

	entries, offset, err := readNewEntries(path, 0, "lesta-t1", job1, testBudget(maxExecutionsPerCycle))
	if err != nil {
		t.Fatalf("readNewEntries returned error: %v", err)
	}

	if len(entries) != 1 {
		t.Fatalf("got %d entries, want 1 (the incomplete trailing line must not be parsed)", len(entries))
	}

	wantOffset := int64(len(completeLine) + 1)
	if offset != wantOffset {
		t.Errorf("offset = %d, want %d (position must not advance past the incomplete line)", offset, wantOffset)
	}
}

func TestReadNewEntriesRespectsLimit(t *testing.T) {
	dir := t.TempDir()
	path := writeExecutionLog(t, dir, job1,
		executionLogEntry{StartedAt: "2026-01-01T00:01:00Z", FinishedAt: "2026-01-01T00:01:00Z", ExitCode: 0, Output: "a"},
		executionLogEntry{StartedAt: "2026-01-01T00:02:00Z", FinishedAt: "2026-01-01T00:02:00Z", ExitCode: 0, Output: "b"},
		executionLogEntry{StartedAt: "2026-01-01T00:03:00Z", FinishedAt: "2026-01-01T00:03:00Z", ExitCode: 0, Output: "c"},
	)

	entries, offset, err := readNewEntries(path, 0, "lesta-t1", job1, testBudget(2))
	if err != nil {
		t.Fatalf("readNewEntries returned error: %v", err)
	}

	if len(entries) != 2 {
		t.Fatalf("got %d entries, want 2 (limit enforced)", len(entries))
	}

	// A subsequent read from offset must pick up the third entry.
	rest, _, err := readNewEntries(path, offset, "lesta-t1", job1, testBudget(maxExecutionsPerCycle))
	if err != nil {
		t.Fatalf("readNewEntries (second call) returned error: %v", err)
	}

	if len(rest) != 1 || rest[0].Output != "c" {
		t.Fatalf("second call returned %+v, want exactly the third entry", rest)
	}
}

func TestWatermarkRoundTrip(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "watermark.json")

	wm := watermarkFile{Offsets: map[string]int64{"job-1": 42}}

	if err := writeWatermark(path, wm); err != nil {
		t.Fatalf("writeWatermark: %v", err)
	}

	got, err := readWatermark(path)
	if err != nil {
		t.Fatalf("readWatermark: %v", err)
	}

	if got.Offsets["job-1"] != 42 {
		t.Errorf("Offsets[job-1] = %d, want 42", got.Offsets["job-1"])
	}
}

func TestReadWatermarkMissingFileReturnsEmptyMap(t *testing.T) {
	dir := t.TempDir()

	wm, err := readWatermark(filepath.Join(dir, "does-not-exist.json"))
	if err != nil {
		t.Fatalf("readWatermark returned error for a missing file: %v", err)
	}

	if wm.Offsets == nil || len(wm.Offsets) != 0 {
		t.Errorf("Offsets = %+v, want an empty, non-nil map", wm.Offsets)
	}
}

func TestReportCronExecutionsNeverFollowsASymlinkAndStillReportsTheOthers(t *testing.T) {
	dir := t.TempDir()

	secret := filepath.Join(t.TempDir(), "node-credential")
	if err := os.WriteFile(secret, []byte(`{"started_at":"x","finished_at":"x","exit_code":0,"output":"the node credential"}`+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}

	accountDir := filepath.Join(dir, "executions", "lesta-t2")
	if err := os.MkdirAll(accountDir, 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(secret, filepath.Join(accountDir, "22222222-2222-4222-8222-222222222222.log")); err != nil {
		t.Fatal(err)
	}

	writeExecutionLog(t, dir, job1, executionLogEntry{StartedAt: "2026-01-01T00:00:00Z", FinishedAt: "2026-01-01T00:00:01Z", ExitCode: 0, Output: "ok"})

	var reported []reportedExecution

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var req cronExecutionsRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			t.Fatalf("decoding request: %v", err)
		}

		reported = append(reported, req.Executions...)
		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	cfg := Config{ControlPlaneURL: server.URL, CronStateRoot: dir, WatermarkPath: filepath.Join(dir, "watermark.json")}

	if err := reportCronExecutions(server.Client(), cfg, "credential"); err != nil {
		t.Fatalf("reportCronExecutions: %v", err)
	}

	if len(reported) != 1 || reported[0].ResourceID != job1 {
		t.Fatalf("reported %+v, want only job-1 (the symlinked log must be skipped)", reported)
	}
}

// Audit A-39: the log's name is the tenant's choice, so each entry names the
// account whose folder held it, and the watermark is kept per account and
// job. An older watermark keyed by the job alone is picked up and replaced.
func TestReportCronExecutionsNamesTheFolderOwnerAndKeysTheWatermarkByIt(t *testing.T) {
	dir := t.TempDir()
	path := writeExecutionLog(t, dir, job1,
		executionLogEntry{StartedAt: "2026-01-01T00:00:00Z", FinishedAt: "2026-01-01T00:00:01Z", Output: "old"},
		executionLogEntry{StartedAt: "2026-01-01T00:01:00Z", FinishedAt: "2026-01-01T00:01:01Z", Output: "new"},
	)
	firstLine, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	reported := int64(bytes.IndexByte(firstLine, '\n') + 1)

	var got []reportedExecution
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var req cronExecutionsRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			t.Fatalf("decoding request: %v", err)
		}
		got = req.Executions
		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()

	cfg := Config{ControlPlaneURL: server.URL, NodeUUID: "node-1", CronStateRoot: dir, WatermarkPath: filepath.Join(dir, "watermark.json")}
	if err := writeWatermark(cfg.WatermarkPath, watermarkFile{Offsets: map[string]int64{job1: reported}}); err != nil {
		t.Fatal(err)
	}

	if err := reportCronExecutions(server.Client(), cfg, "credential"); err != nil {
		t.Fatalf("reportCronExecutions: %v", err)
	}

	if len(got) != 1 || got[0].Output != "new" || got[0].RunAs != "lesta-t1" {
		t.Fatalf("want only the unreported entry, with run_as lesta-t1; got %+v", got)
	}

	watermark, err := readWatermark(cfg.WatermarkPath)
	if err != nil {
		t.Fatal(err)
	}
	if _, old := watermark.Offsets[job1]; old || watermark.Offsets["lesta-t1/"+job1] == 0 {
		t.Fatalf("want the watermark keyed by lesta-t1/<job> only, got %v", watermark.Offsets)
	}
}
