package daemon

import (
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// writeAccountLog appends entries to executions/<runAs>/<name>, creating it.
func writeAccountLog(t *testing.T, root, runAs, name string, entries ...executionLogEntry) string {
	t.Helper()

	dir := filepath.Join(root, "executions", runAs)
	if err := os.MkdirAll(dir, 0o750); err != nil {
		t.Fatal(err)
	}

	path := filepath.Join(dir, name)

	f, err := os.OpenFile(path, os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o640)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()

	for _, entry := range entries {
		line, err := json.Marshal(entry)
		if err != nil {
			t.Fatal(err)
		}

		if _, err := f.Write(append(line, '\n')); err != nil {
			t.Fatal(err)
		}
	}

	return path
}

func jobUUID(n int) string {
	return fmt.Sprintf("00000000-0000-4000-8000-%012d", n)
}

func validEntry(output string) executionLogEntry {
	return executionLogEntry{StartedAt: "2026-01-01T00:00:00Z", FinishedAt: "2026-01-01T00:00:01Z", Output: output}
}

// batchRecorder is a panel stand-in that records each POST.
type batchRecorder struct {
	batches   [][]reportedExecution
	sizes     []int
	accepts   []string
	server    *httptest.Server
	statusFor func(int) int
}

func newBatchRecorder(t *testing.T) *batchRecorder {
	t.Helper()

	recorder := &batchRecorder{}
	recorder.server = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, err := io.ReadAll(r.Body)
		if err != nil {
			t.Errorf("reading body: %v", err)
		}

		var req cronExecutionsRequest
		if err := json.Unmarshal(body, &req); err != nil {
			t.Errorf("decoding request: %v", err)
		}

		recorder.batches = append(recorder.batches, req.Executions)
		recorder.sizes = append(recorder.sizes, len(body))
		recorder.accepts = append(recorder.accepts, r.Header.Get("Accept"))
		w.WriteHeader(http.StatusOK)
	}))
	t.Cleanup(recorder.server.Close)

	return recorder
}

func (r *batchRecorder) config(root string) Config {
	return Config{ControlPlaneURL: r.server.URL, NodeUUID: "node-1", CronStateRoot: root, WatermarkPath: filepath.Join(root, "watermark.json")}
}

func (r *batchRecorder) cycle(t *testing.T, cfg Config) {
	t.Helper()

	if err := reportCronExecutions(r.server.Client(), cfg, "credential"); err != nil {
		t.Fatalf("reportCronExecutions: %v", err)
	}
}

// Scan F20: the watermark holds keys only for logs that still exist, and
// names the runner never writes get no key at all.
func TestReportCronExecutionsKeepsTheWatermarkToTheLogsPresent(t *testing.T) {
	root := t.TempDir()
	recorder := newBatchRecorder(t)
	cfg := recorder.config(root)

	writeAccountLog(t, root, "lesta-t1", jobUUID(1)+".log", validEntry("real"))

	var planted []string
	for n := 0; n < 50; n++ {
		planted = append(planted,
			writeAccountLog(t, root, "lesta-t1", jobUUID(100+n)+".log"),
			writeAccountLog(t, root, "lesta-t1", strings.Repeat("x", 200)+fmt.Sprint(n)+".log"),
		)
	}

	recorder.cycle(t, cfg)

	for _, path := range planted {
		if err := os.Remove(path); err != nil {
			t.Fatal(err)
		}
	}

	writeAccountLog(t, root, "lesta-t1", jobUUID(1)+".log", validEntry("second"))
	recorder.cycle(t, cfg)

	watermark, err := readWatermark(cfg.WatermarkPath)
	if err != nil {
		t.Fatal(err)
	}

	if len(watermark.Offsets) != 1 || watermark.Offsets["lesta-t1/"+jobUUID(1)] == 0 {
		t.Fatalf("want one key, for the remaining log; got %d keys: %v", len(watermark.Offsets), watermark.Offsets)
	}
}

// Scan F53: an account whose folder sorts first cannot take the whole cycle.
func TestReportCronExecutionsGivesEveryAccountAShare(t *testing.T) {
	root := t.TempDir()
	recorder := newBatchRecorder(t)
	cfg := recorder.config(root)

	var flood []executionLogEntry
	for n := 0; n < 1000; n++ {
		flood = append(flood, validEntry("flood"))
	}

	writeAccountLog(t, root, "lesta-t10", jobUUID(0)+".log", flood...)
	writeAccountLog(t, root, "lesta-t2", jobUUID(2)+".log", validEntry("victim"))

	recorder.cycle(t, cfg)

	if len(recorder.batches) != 1 {
		t.Fatalf("want one batch, got %d", len(recorder.batches))
	}

	var victim bool
	for _, entry := range recorder.batches[0] {
		victim = victim || entry.RunAs == "lesta-t2"
	}

	if !victim {
		t.Fatalf("lesta-t2's entry was not in the first batch of %d entries", len(recorder.batches[0]))
	}
}

// Scan F27, F60: whatever the accounts write, one cycle holds and sends a
// bounded batch, well under the panel's 8 MB body limit; outputs are cut to
// the runner's cap; and every entry is still reported over the next cycles.
func TestReportCronExecutionsBoundsWhatOneCycleSends(t *testing.T) {
	root := t.TempDir()
	recorder := newBatchRecorder(t)
	cfg := recorder.config(root)

	// '<' is escaped to six bytes by json.Marshal: a line of about 360 KiB,
	// as long as the runner's longest. The second output is over its cap.
	escaped := validEntry(strings.Repeat("<", 60<<10))
	long := validEntry(strings.Repeat("a", 100<<10))

	const accounts, perAccount = 12, 3
	for a := 0; a < accounts; a++ {
		writeAccountLog(t, root, fmt.Sprintf("lesta-t%d", a+1), jobUUID(a)+".log", escaped, long, escaped)
	}

	reported := 0
	for cycle := 0; cycle < 10 && reported < accounts*perAccount; cycle++ {
		before := len(recorder.batches)
		recorder.cycle(t, cfg)

		if len(recorder.batches) == before {
			break
		}

		batch := recorder.batches[len(recorder.batches)-1]
		if size := recorder.sizes[len(recorder.sizes)-1]; size > maxBatchBytes+4096 {
			t.Fatalf("cycle %d sent %d bytes", cycle, size)
		}

		for _, entry := range batch {
			if len(entry.Output) > maxReportedOutput {
				t.Fatalf("an output of %d bytes was sent", len(entry.Output))
			}
		}

		reported += len(batch)
	}

	if reported != accounts*perAccount {
		t.Fatalf("reported %d entries over the cycles, want %d", reported, accounts*perAccount)
	}
}

// Scan F27: hard links to one file are not read once per name.
func TestReportCronExecutionsSkipsHardLinkedLogs(t *testing.T) {
	root := t.TempDir()
	recorder := newBatchRecorder(t)
	cfg := recorder.config(root)

	original := writeAccountLog(t, root, "lesta-t1", jobUUID(1)+".log", validEntry("linked"))
	for n := 2; n < 5; n++ {
		if err := os.Link(original, filepath.Join(filepath.Dir(original), jobUUID(n)+".log")); err != nil {
			t.Fatal(err)
		}
	}

	writeAccountLog(t, root, "lesta-t2", jobUUID(9)+".log", validEntry("genuine"))

	recorder.cycle(t, cfg)

	if len(recorder.batches) != 1 || len(recorder.batches[0]) != 1 || recorder.batches[0][0].Output != "genuine" {
		t.Fatalf("want only the genuine entry, got %+v", recorder.batches)
	}
}

// Scan F60, F64: the daemon sends only entries the panel can store: a log
// named after a job, with RFC 3339 times. The others are passed, and a line
// longer than any the runner writes is passed without being held.
func TestReportCronExecutionsSendsOnlyValidEntries(t *testing.T) {
	root := t.TempDir()
	recorder := newBatchRecorder(t)
	cfg := recorder.config(root)

	writeAccountLog(t, root, "lesta-t1", "x.log", validEntry("not a job"))
	writeAccountLog(t, root, "lesta-t1", "ABCDEF00-0000-4000-8000-000000000001.log", validEntry("upper case"))
	path := writeAccountLog(t, root, "lesta-t1", jobUUID(2)+".log",
		executionLogEntry{Output: "no times"},
		executionLogEntry{StartedAt: "yesterday", FinishedAt: "2026-01-01T00:00:01Z", Output: "bad time"},
		executionLogEntry{StartedAt: "2026-01-01T00:00:00Z", FinishedAt: "2026-01-01T00:00:01Z", ExitCode: 1 << 40, Output: "huge exit code"},
	)

	f, err := os.OpenFile(path, os.O_APPEND|os.O_WRONLY, 0)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := f.WriteString(`{"output":"` + strings.Repeat("a", maxExecutionLine+10) + "\"}\n"); err != nil {
		t.Fatal(err)
	}
	f.Close()

	writeAccountLog(t, root, "lesta-t1", jobUUID(2)+".log", validEntry("valid"))

	recorder.cycle(t, cfg)

	if len(recorder.batches) != 1 || len(recorder.batches[0]) != 1 || recorder.batches[0][0].Output != "valid" {
		t.Fatalf("want only the valid entry, got %+v", recorder.batches)
	}

	if recorder.accepts[0] != "application/json" {
		t.Errorf("Accept = %q, want application/json so a refusal is a 422 and not a redirect", recorder.accepts[0])
	}

	info, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}

	watermark, err := readWatermark(cfg.WatermarkPath)
	if err != nil {
		t.Fatal(err)
	}

	if watermark.Offsets["lesta-t1/"+jobUUID(2)] != info.Size() {
		t.Fatalf("offset %d, want the end of the log, %d", watermark.Offsets["lesta-t1/"+jobUUID(2)], info.Size())
	}
}
