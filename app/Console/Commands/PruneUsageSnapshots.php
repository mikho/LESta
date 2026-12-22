<?php

namespace App\Console\Commands;

use App\Models\UsageSnapshot;
use Illuminate\Console\Command;

/**
 * Deletes UsageSnapshot rows past the retention window, per the Statistics design's own bounded-
 * collection decision (90 days of raw snapshots by default, retention.usage_snapshots_days): a real, disclosed bound, not an unbounded
 * table left to grow forever. Long-range history survives this deletion via
 * App\Console\Commands\RollupUsageSnapshots, which aggregates each completed month into a
 * UsageSnapshotRollup row before its raw snapshots ever reach this command (see routes/console.php
 * for the schedule ordering that guarantees this).
 */
class PruneUsageSnapshots extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'metrics:prune';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete usage snapshots past their retention window.';

    public function handle(): int
    {
        $days = (int) config('retention.usage_snapshots_days');

        $deleted = UsageSnapshot::query()
            ->where('collected_at', '<', now()->subDays($days))
            ->delete();

        $this->info("Deleted {$deleted} usage snapshot(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
