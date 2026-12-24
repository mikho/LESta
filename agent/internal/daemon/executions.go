package daemon

import (
	"bufio"
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"math"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"syscall"
	"time"
	"unicode/utf8"
)

// The execution logs live in folders the accounts own, so every file name and
// line in them is the tenant's: one account must not be able to make this
// daemon read, hold or send without bound, take the whole cycle, or keep the
// watermark growing (scan F20, F27, F53, F60). Each cycle is bounded in files,
// bytes read, entries and encoded bytes, both per account and in total.
const (
	// maxExecutionsPerCycle caps the entries sent in one cycle.
	maxExecutionsPerCycle = 500
	// maxExecutionsPerAccount caps one account's share of them.
	maxExecutionsPerAccount = 100
	// maxBatchBytes caps the encoded entries of one POST, well under the
	// panel's 8 MB body limit.
	maxBatchBytes = 4 << 20
	// maxAccountBatchBytes caps one account's share of them. It is larger than
	// the longest entry (output cut to maxReportedOutput, escaped at most six
	// times), so an account's first entry always fits.
	maxAccountBatchBytes = 1 << 20
	// maxAccountReadBytes caps the bytes read from one account's logs in a
	// cycle, malformed and skipped lines included, and maxCycleReadBytes the
	// bytes read from all of them.
	maxAccountReadBytes = 4 << 20
	maxCycleReadBytes   = 64 << 20
	// maxExecutionLine is the longest line parsed; a longer one is skipped
	// without being held. The runner's longest line is under 400 KiB.
	maxExecutionLine = 512 << 10
	// maxLogsPerAccount caps the logs considered in one account's folder, and
	// maxNamesPerAccount the folder entries looked at to find them.
	maxLogsPerAccount  = 256
	maxNamesPerAccount = 4096
	// maxReportedOutput is the runner's and the panel's output cap.
	maxReportedOutput = 65536
)

// executionLogName is the name the runner gives a log: the job's resource_id,
// a lower-case UUID. Any other file in the folder is the tenant's own.
var executionLogName = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.log$`)

// watermarkFile is the on-disk record of, per log (run_as/resource_id), the
// byte offset already successfully reported to the control plane, and the
// account the next cycle starts with. It holds keys only for the logs present
// in the last cycle, so it stays bounded. Agents before 2026-12-22 keyed it by
// resource_id alone; such a key is read once as the starting offset and then
// dropped.
type watermarkFile struct {
	Offsets map[string]int64 `json:"offsets"`
	Next    string           `json:"next,omitempty"`
}

// executionLogEntry mirrors internal/capability/cron/runner.go's own
// executionLogEntry JSON-lines shape exactly.
type executionLogEntry struct {
	StartedAt  string `json:"started_at"`
	FinishedAt string `json:"finished_at"`
	ExitCode   int    `json:"exit_code"`
	Output     string `json:"output"`
}

// reportedExecution is one entry in the batch POSTed to the control plane,
// the log entry plus the resource_id its own filename carried.
type reportedExecution struct {
	ResourceID string `json:"resource_id"`
	// RunAs is the account user whose folder held the log. The file name is
	// the tenant's choice, so the panel accepts the entry only for a job of
	// that account (audit A-39).
	RunAs      string `json:"run_as"`
	StartedAt  string `json:"started_at"`
	FinishedAt string `json:"finished_at"`
	ExitCode   int    `json:"exit_code"`
	Output     string `json:"output"`
}

type cronExecutionsRequest struct {
	NodeUUID   string              `json:"node_uuid"`
	Executions []reportedExecution `json:"executions"`
}

// cycleBudget is what one cycle, or one account within it, may still use.
type cycleBudget struct {
	entries      int
	encodedBytes int
	readBytes    int64
}

func (b cycleBudget) exhausted() bool {
	return b.entries <= 0 || b.encodedBytes <= 0 || b.readBytes <= 0
}

// accountLogs is one account's folder and the logs considered in it, sorted.
type accountLogs struct {
	runAs string
	names []string
}

// reportCronExecutions scans CronStateRoot/executions/<run_as>/<uuid>.log for
// entries beyond each file's recorded watermark offset, POSTs the new ones
// within this cycle's budget, and, only on a 2xx response, advances the
// watermark to the position actually reached. Accounts are served in turn,
// starting with the one the last cycle could not finish, and none takes more
// than its share. On any failure the watermark file is left untouched, so the
// same entries are resent next cycle.
func reportCronExecutions(client *http.Client, cfg Config, credential string) error {
	watermark, err := readWatermark(cfg.WatermarkPath)
	if err != nil {
		return fmt.Errorf("reading watermark file: %w", err)
	}

	accounts, err := listExecutionLogs(filepath.Join(cfg.CronStateRoot, "executions"))
	if err != nil {
		return fmt.Errorf("listing execution logs: %w", err)
	}

	// Start with the account the last cycle stopped at, so an account whose
	// name sorts first cannot take every cycle.
	first := sort.Search(len(accounts), func(i int) bool { return accounts[i].runAs >= watermark.Next })
	if first == len(accounts) {
		first = 0
	}

	accounts = append(accounts[first:len(accounts):len(accounts)], accounts[:first]...)

	next := watermarkFile{Offsets: map[string]int64{}}
	total := cycleBudget{entries: maxExecutionsPerCycle, encodedBytes: maxBatchBytes, readBytes: maxCycleReadBytes}

	var batch []reportedExecution

	for _, account := range accounts {
		share := cycleBudget{
			entries:      min(maxExecutionsPerAccount, total.entries),
			encodedBytes: min(maxAccountBatchBytes, total.encodedBytes),
			readBytes:    min(maxAccountReadBytes, total.readBytes),
		}
		before := share

		for _, name := range account.names {
			resourceID := strings.TrimSuffix(name, ".log")
			key := account.runAs + "/" + resourceID

			start, seen := watermark.Offsets[key]
			if !seen {
				start = watermark.Offsets[resourceID]
			}

			next.Offsets[key] = start

			if share.exhausted() || total.exhausted() {
				continue
			}

			entries, offset, err := readNewEntries(filepath.Join(cfg.CronStateRoot, "executions", account.runAs, name), start, account.runAs, resourceID, &share)
			if err != nil {
				// Only this file is skipped: the directories belong to the
				// accounts, and one account's bad file must not stop every
				// other account's history.
				log.Printf("skipping execution log %s/%s: %v", account.runAs, name, err)

				continue
			}

			batch = append(batch, entries...)
			next.Offsets[key] = offset
		}

		total.entries -= before.entries - share.entries
		total.encodedBytes -= before.encodedBytes - share.encodedBytes
		total.readBytes -= before.readBytes - share.readBytes

		if total.exhausted() && next.Next == "" {
			// This account may not have been served in full: the next cycle
			// starts with it.
			next.Next = account.runAs
		}
	}

	if len(batch) > 0 {
		if err := postCronExecutions(client, cfg, credential, batch); err != nil {
			return err
		}
	} else if sameWatermark(watermark, next) {
		return nil
	}

	return writeWatermark(cfg.WatermarkPath, next)
}

// listExecutionLogs returns, sorted by account, each account folder under
// root and up to maxLogsPerAccount log names in it. The account folders are
// created by root (root itself is root-owned), but what is inside each is
// the tenant's: names that are not the runner's are left out, and no more
// than maxNamesPerAccount entries are looked at.
func listExecutionLogs(root string) ([]accountLogs, error) {
	dirs, err := os.ReadDir(root)
	if err != nil {
		if os.IsNotExist(err) {
			return nil, nil
		}

		return nil, err
	}

	var accounts []accountLogs

	for _, dir := range dirs {
		if !dir.IsDir() {
			continue
		}

		names, err := listAccountLogs(filepath.Join(root, dir.Name()))
		if err != nil {
			log.Printf("skipping execution log folder %s: %v", dir.Name(), err)

			continue
		}

		if len(names) > 0 {
			accounts = append(accounts, accountLogs{runAs: dir.Name(), names: names})
		}
	}

	return accounts, nil
}

func listAccountLogs(dir string) ([]string, error) {
	f, err := os.OpenFile(dir, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_DIRECTORY, 0)
	if err != nil {
		return nil, err
	}
	defer f.Close()

	var names []string

	for looked := 0; looked < maxNamesPerAccount && len(names) < maxLogsPerAccount; {
		entries, err := f.ReadDir(min(256, maxNamesPerAccount-looked))
		looked += len(entries)

		for _, entry := range entries {
			if len(names) < maxLogsPerAccount && entry.Type().IsRegular() && executionLogName.MatchString(entry.Name()) {
				names = append(names, entry.Name())
			}
		}

		if err != nil {
			if err == io.EOF {
				break
			}

			return nil, err
		}
	}

	sort.Strings(names)

	return names, nil
}

// sameWatermark reports whether writing b would change nothing.
func sameWatermark(a, b watermarkFile) bool {
	if a.Next != b.Next || len(a.Offsets) != len(b.Offsets) {
		return false
	}

	for key, offset := range b.Offsets {
		if old, ok := a.Offsets[key]; !ok || old != offset {
			return false
		}
	}

	return true
}

// readNewEntries reads complete JSON-lines entries from path starting at
// offset, within budget, which it reduces by what it reads and returns. If
// path's current size is smaller than offset, this is a post-truncation reset
// (runner.go's own 1 MiB reset behavior), so reading restarts from 0. An
// incomplete trailing line (the file was read mid-write) is left unparsed and
// the returned offset does not advance past it, nor past an entry the budget
// had no room for. A malformed, invalid or overlong line is skipped and
// passed. Returns the entries read and the byte offset actually reached.
func readNewEntries(path string, offset int64, runAs, resourceID string, budget *cycleBudget) ([]reportedExecution, int64, error) {
	// The log's directory belongs to the job's own account, so whatever is
	// named *.log there is the tenant's: never follow a symlink (it could point
	// at a file only this daemon can read, which would then be reported as job
	// output), never block on a FIFO, and read regular files only.
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, offset, err
	}
	defer f.Close()

	info, err := f.Stat()
	if err != nil {
		return nil, offset, err
	}

	if !info.Mode().IsRegular() {
		return nil, offset, fmt.Errorf("%s is not a regular file", path)
	}

	// The runner creates each log afresh, so it has one link. More are the
	// tenant's own hard links, which would have this daemon read one file
	// many times over.
	if stat, ok := info.Sys().(*syscall.Stat_t); ok && uint64(stat.Nlink) > 1 {
		return nil, offset, fmt.Errorf("%s has %d links", path, stat.Nlink)
	}

	if info.Size() < offset {
		offset = 0
	}

	if _, err := f.Seek(offset, io.SeekStart); err != nil {
		return nil, offset, err
	}

	reader := bufio.NewReaderSize(io.LimitReader(f, budget.readBytes), maxExecutionLine)

	var entries []reportedExecution

	position := offset

	for budget.entries > 0 && budget.encodedBytes > 0 {
		line, length, complete := readLine(reader)
		if !complete {
			// EOF, a read error or the read budget: an incomplete trailing
			// line is never parsed, and position is left at the last
			// confirmed line boundary.
			break
		}

		entry, ok := parseExecutionLine(line, runAs, resourceID)
		if ok {
			encoded, err := json.Marshal(entry)
			if err != nil {
				return nil, offset, err
			}

			if len(encoded) > budget.encodedBytes {
				// No room left this cycle: the line is read again next time.
				budget.encodedBytes = 0

				break
			}

			budget.entries--
			budget.encodedBytes -= len(encoded)
			entries = append(entries, entry)
		}

		// A skipped line still advances position, so one bad entry can never
		// wedge this file.
		position += length
		budget.readBytes -= length
	}

	return entries, position, nil
}

// readLine returns the next line (nil when it is longer than
// maxExecutionLine, which is then passed without being held), its length
// including the newline, and whether a whole line was read.
func readLine(reader *bufio.Reader) ([]byte, int64, bool) {
	line, err := reader.ReadSlice('\n')
	if err == nil {
		return line, int64(len(line)), true
	}

	if err != bufio.ErrBufferFull {
		return nil, 0, false
	}

	length := int64(len(line))

	for {
		rest, err := reader.ReadSlice('\n')
		length += int64(len(rest))

		if err == nil {
			return nil, length, true
		}

		if err != bufio.ErrBufferFull {
			return nil, 0, false
		}
	}
}

// parseExecutionLine decodes one log line into the entry to report, or
// reports false when it is not one the runner could have written: the panel
// would refuse it.
func parseExecutionLine(line []byte, runAs, resourceID string) (reportedExecution, bool) {
	if line == nil {
		return reportedExecution{}, false
	}

	var entry executionLogEntry
	if err := json.Unmarshal(bytes.TrimRight(line, "\n"), &entry); err != nil {
		return reportedExecution{}, false
	}

	if _, err := time.Parse(time.RFC3339, entry.StartedAt); err != nil {
		return reportedExecution{}, false
	}

	if _, err := time.Parse(time.RFC3339, entry.FinishedAt); err != nil {
		return reportedExecution{}, false
	}

	if entry.ExitCode < math.MinInt32 || entry.ExitCode > math.MaxInt32 {
		return reportedExecution{}, false
	}

	return reportedExecution{
		ResourceID: resourceID,
		RunAs:      runAs,
		StartedAt:  entry.StartedAt,
		FinishedAt: entry.FinishedAt,
		ExitCode:   entry.ExitCode,
		Output:     boundReportedOutput(entry.Output),
	}, true
}

// executionTruncationNote is the runner's own truncation note.
const executionTruncationNote = "\n... [truncated]"

// boundReportedOutput cuts output to maxReportedOutput, note included, on a
// UTF-8 boundary, as the runner does; a longer one was written by the tenant.
func boundReportedOutput(output string) string {
	if len(output) <= maxReportedOutput {
		return output
	}

	cut := maxReportedOutput - len(executionTruncationNote)
	for cut > 0 && !utf8.RuneStart(output[cut]) {
		cut--
	}

	return output[:cut] + executionTruncationNote
}

// postCronExecutions POSTs one batch to the control plane. A non-2xx
// response or network error is returned as an error.
func postCronExecutions(client *http.Client, cfg Config, credential string, batch []reportedExecution) error {
	body, err := json.Marshal(cronExecutionsRequest{
		NodeUUID:   cfg.NodeUUID,
		Executions: batch,
	})
	if err != nil {
		return fmt.Errorf("marshaling cron-executions request: %w", err)
	}

	httpReq, err := http.NewRequest(http.MethodPost, cfg.ControlPlaneURL+"/agent/v1/cron-executions", bytes.NewReader(body))
	if err != nil {
		return fmt.Errorf("building cron-executions request: %w", err)
	}

	httpReq.Header.Set("Content-Type", "application/json")
	// A refused request then answers 422, never a redirect the client would
	// follow to a 2xx page, which would advance the watermark unreported.
	httpReq.Header.Set("Accept", "application/json")
	httpReq.Header.Set("Authorization", "Bearer "+credential)

	resp, err := client.Do(httpReq)
	if err != nil {
		return fmt.Errorf("sending cron-executions request: %w", err)
	}
	defer resp.Body.Close()

	respBody, _ := io.ReadAll(io.LimitReader(resp.Body, maxAckBody))

	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		return fmt.Errorf("cron-executions request returned status %d: %s", resp.StatusCode, string(respBody))
	}

	return nil
}

// readWatermark reads the watermark file, tolerating a missing file by
// returning an empty map.
func readWatermark(path string) (watermarkFile, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		if os.IsNotExist(err) {
			return watermarkFile{Offsets: map[string]int64{}}, nil
		}

		return watermarkFile{}, err
	}

	var wm watermarkFile
	if err := json.Unmarshal(raw, &wm); err != nil {
		return watermarkFile{}, err
	}

	if wm.Offsets == nil {
		wm.Offsets = map[string]int64{}
	}

	return wm, nil
}

// writeWatermark writes the watermark file atomically: write to a .tmp
// sibling, then rename over the real path.
func writeWatermark(path string, wm watermarkFile) error {
	raw, err := json.Marshal(wm)
	if err != nil {
		return fmt.Errorf("marshaling watermark file: %w", err)
	}

	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return fmt.Errorf("creating watermark directory: %w", err)
	}

	tmpPath := path + ".tmp"

	if err := os.WriteFile(tmpPath, raw, 0o640); err != nil {
		return fmt.Errorf("writing watermark tmp file: %w", err)
	}

	if err := os.Rename(tmpPath, path); err != nil {
		return fmt.Errorf("renaming watermark tmp file into place: %w", err)
	}

	return nil
}
