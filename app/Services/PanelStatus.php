<?php

namespace App\Services;

use App\Jobs\RecordQueueHeartbeat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Whether the panel's own background work runs: the scheduler's last tick, each queue's last
 * worker run and the number of failed jobs. Written by the schedule in routes/console.php.
 */
class PanelStatus
{
    public const string SCHEDULER_KEY = 'panel-status:scheduler';

    /** Seconds without a tick or a worker run before it counts as stopped (the schedule is a minute). */
    public const int STALE_SECONDS = 300;

    /**
     * The scheduler's tick: records it and puts a heartbeat job on every queue the panel uses.
     */
    public function tick(): void
    {
        Cache::put(self::SCHEDULER_KEY, now()->getTimestamp(), now()->addDay());

        foreach ($this->queues() as $queue) {
            RecordQueueHeartbeat::dispatch($queue)->onQueue($queue);
        }
    }

    /**
     * @return array{scheduler: array{at: string|null, ok: bool}, workers: list<array{queue: string, at: string|null, ok: bool}>, failed_jobs: int}
     */
    public function present(): array
    {
        return [
            'scheduler' => $this->beat(Cache::get(self::SCHEDULER_KEY)),
            'workers' => array_map(
                fn (string $queue): array => ['queue' => $queue, ...$this->beat(Cache::get(RecordQueueHeartbeat::cacheKey($queue)))],
                $this->queues(),
            ),
            'failed_jobs' => DB::table(config('queue.failed.table', 'failed_jobs'))->count(),
        ];
    }

    /**
     * @return list<string>
     */
    private function queues(): array
    {
        return array_values(array_unique(['default', (string) config('acme.queue'), (string) config('webhooks.queue')]));
    }

    /**
     * @return array{at: string|null, ok: bool}
     */
    private function beat(mixed $timestamp): array
    {
        if (! is_int($timestamp)) {
            return ['at' => null, 'ok' => false];
        }

        return [
            'at' => Carbon::createFromTimestamp($timestamp)->toIso8601String(),
            'ok' => now()->getTimestamp() - $timestamp <= self::STALE_SECONDS,
        ];
    }
}
