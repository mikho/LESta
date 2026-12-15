<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Proof that a queue has a worker: the scheduler puts one on each queue every minute and the
 * worker that takes it writes the time down. The admin dashboard reads it (PanelStatus). Unique a
 * queue, so a queue without a worker holds one of these and not one a minute.
 */
class RecordQueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public function __construct(public string $queueName) {}

    public function uniqueId(): string
    {
        return $this->queueName;
    }

    public function handle(): void
    {
        Cache::put(self::cacheKey($this->queueName), now()->getTimestamp(), now()->addDay());
    }

    public static function cacheKey(string $queueName): string
    {
        return 'panel-status:worker:'.$queueName;
    }
}
