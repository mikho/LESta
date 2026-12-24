<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Agent\StoreCronExecutionsRequest;
use App\Models\CronJob;
use App\Models\CronJobExecution;
use App\Models\Node;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class AgentCronExecutionController extends Controller
{
    /**
     * The most output bytes stored for one execution: the agent's own cap. Longer output, from
     * an older agent or a tenant-written log, is cut on a character boundary and marked.
     */
    public const OUTPUT_LIMIT_BYTES = 65536;

    private const TRUNCATION_NOTE = "\n... [truncated]";

    /**
     * The most runs kept for one job, the newest by start time. The log the daemon reads them from
     * is the tenant's to write, so a tenant could otherwise add any number of runs, each with up to
     * 64 KB of output, to the panel database (scan F26). The panel shows the newest 20.
     */
    public const MAX_STORED_EXECUTIONS_PER_JOB = 200;

    /** How far past the panel's clock a run may say it started, for clock drift between hosts. */
    private const FUTURE_TOLERANCE_MINUTES = 5;

    /**
     * Ingest a batch of cron execution-history entries reported by a node's daemon. Each entry is
     * validated on its own (StoreCronExecutionsRequest::entryRules) and skipped when it fails: the
     * logs are written by the accounts, and the batch mixes all of them (scan F60, F64). An entry
     * whose resource_id does not resolve to a CronJob actually owned by the authenticated node
     * is silently skipped (logged, not errored), so one bad entry never fails the whole batch. So
     * is one whose run_as is not the job's account user on the node: the log's file name is the
     * tenant's choice, and another tenant could name it after a job of theirs (audit A-39).
     * firstOrCreate on the (cron_job_id, started_at) unique pair is the idempotency mechanism:
     * a resent batch naturally no-ops on rows already created. started_at is parsed and
     * normalised to whole seconds in the application timezone first: the agent sends RFC 3339 in
     * the node's own timezone, and comparing that raw string only matched stored rows where the
     * database happened to coerce it (MariaDB); sqlite compares text and never matched, and a
     * node outside UTC risked storing a time shifted by its offset. A run that says it started in
     * the future is skipped, and each job keeps only its newest MAX_STORED_EXECUTIONS_PER_JOB runs.
     */
    public function store(StoreCronExecutionsRequest $request): JsonResponse
    {
        /** @var Node $node */
        $node = $request->attributes->get('node');

        $validated = $request->validated();

        $accepted = 0;

        /** @var array<int, string|null> $runAsByAccount */
        $runAsByAccount = [];

        /** @var array<int, true> $reportedJobIds */
        $reportedJobIds = [];

        $latestAcceptedStart = now()->addMinutes(self::FUTURE_TOLERANCE_MINUTES);

        foreach ($validated['executions'] as $candidate) {
            $entry = $this->validEntry($candidate);

            if ($entry === null) {
                Log::warning('Skipping an invalid cron execution report.', ['node_id' => $node->id]);

                continue;
            }

            $cronJob = CronJob::query()
                ->where('uuid', $entry['resource_id'])
                ->where('node_id', $node->id)
                ->first();

            if ($cronJob !== null && isset($entry['run_as'])) {
                $runAs = $runAsByAccount[$cronJob->account_id] ??= $cronJob->accountNodeIdentity()?->system_username;

                if ($entry['run_as'] !== $runAs) {
                    $cronJob = null;
                }
            }

            if ($cronJob === null) {
                Log::warning('Skipping cron execution report for unresolved or unowned resource_id.', [
                    'node_id' => $node->id,
                    'resource_id' => $entry['resource_id'],
                ]);

                continue;
            }

            $startedAt = $this->normalise($entry['started_at']);

            if ($startedAt->greaterThan($latestAcceptedStart)) {
                Log::warning('Skipping cron execution report that starts in the future.', [
                    'node_id' => $node->id,
                    'resource_id' => $entry['resource_id'],
                ]);

                continue;
            }

            CronJobExecution::query()->firstOrCreate(
                [
                    'cron_job_id' => $cronJob->id,
                    'started_at' => $startedAt,
                ],
                [
                    'finished_at' => $this->normalise($entry['finished_at']),
                    'exit_code' => $entry['exit_code'],
                    'output' => $this->bounded($entry['output'] ?? ''),
                ],
            );

            $reportedJobIds[$cronJob->id] = true;
            $accepted++;
        }

        foreach (array_keys($reportedJobIds) as $cronJobId) {
            $this->keepNewestRuns($cronJobId);
        }

        return response()->json(['accepted' => $accepted]);
    }

    /**
     * @return array{resource_id: string, run_as?: string, started_at: string, finished_at: string, exit_code: int, output: string|null}|null
     */
    private function validEntry(mixed $candidate): ?array
    {
        if (! is_array($candidate)) {
            return null;
        }

        $validator = Validator::make($candidate, StoreCronExecutionsRequest::entryRules());

        if ($validator->fails()) {
            return null;
        }

        /** @var array{resource_id: string, run_as?: string, started_at: string, finished_at: string, exit_code: int, output: string|null} */
        return $validator->validated();
    }

    private function keepNewestRuns(int $cronJobId): void
    {
        $oldestKept = CronJobExecution::query()
            ->where('cron_job_id', $cronJobId)
            ->orderByDesc('started_at')
            ->skip(self::MAX_STORED_EXECUTIONS_PER_JOB - 1)
            ->value('started_at');

        if ($oldestKept === null) {
            return;
        }

        CronJobExecution::query()
            ->where('cron_job_id', $cronJobId)
            ->where('started_at', '<', $oldestKept)
            ->delete();
    }

    private function bounded(string $output): string
    {
        if (strlen($output) <= self::OUTPUT_LIMIT_BYTES) {
            return $output;
        }

        return mb_strcut($output, 0, self::OUTPUT_LIMIT_BYTES - strlen(self::TRUNCATION_NOTE), 'UTF-8').self::TRUNCATION_NOTE;
    }

    private function normalise(string $timestamp): Carbon
    {
        return Carbon::parse($timestamp)->setTimezone(config('app.timezone'))->startOfSecond();
    }
}
