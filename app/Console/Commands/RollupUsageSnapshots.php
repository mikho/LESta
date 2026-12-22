<?php

namespace App\Console\Commands;

use App\Models\UsageSnapshot;
use App\Models\UsageSnapshotRollup;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates every UsageSnapshot in a calendar month strictly before the current one into one
 * UsageSnapshotRollup row per resource, so that history survives PruneUsageSnapshots' own
 * deletion instead of being lost outright. Run daily, right before metrics:prune (see
 * routes/console.php). The database does the sums, one month at a time, and only for resources
 * that have no rollup for that month yet: a finished month is computed once, in the first run
 * after it ends, and costs one index lookup every day after. A missed run or a backfill is
 * still caught, since a resource-month without a rollup is computed from whatever raw rows are
 * still present. The current, still-in-progress month is deliberately never rolled up: its data
 * is incomplete until the month ends.
 */
class RollupUsageSnapshots extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'metrics:rollup';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Aggregate completed months of usage snapshots into monthly rollups.';

    public function handle(): int
    {
        $currentMonthStart = now()->startOfMonth();
        $oldest = UsageSnapshot::query()->where('collected_at', '<', $currentMonthStart)->min('collected_at');
        $rolledUp = 0;

        if ($oldest !== null) {
            for ($month = Carbon::parse($oldest)->startOfMonth(); $month->lt($currentMonthStart); $month = $month->copy()->addMonthNoOverflow()) {
                $rolledUp += $this->rollupMonth($month);
            }
        }

        $this->info("Rolled up {$rolledUp} resource-month(s) of usage snapshots.");

        return self::SUCCESS;
    }

    /**
     * Writes the rollup of every resource with readings in the month and no rollup for it yet.
     * disk_bytes_last, account_id and node_id come from the resource's newest reading in the
     * month; the sums are SQL SUMs, which skip nulls and stay null when every value is null (a
     * resource type that never fills the column, e.g. a mail account's request_count).
     */
    private function rollupMonth(Carbon $month): int
    {
        $period = $month->toDateString();
        $range = [$month, $month->copy()->addMonthNoOverflow()];

        $totals = DB::table('usage_snapshots')
            ->select('snapshotable_type', 'snapshotable_id')
            ->selectRaw('MAX(collected_at) as last_collected_at, SUM(request_count) as request_count_sum, SUM(bytes_sent) as bytes_sent_sum')
            ->where('collected_at', '>=', $range[0])
            ->where('collected_at', '<', $range[1])
            ->whereNotExists(fn (Builder $query) => $query->select(DB::raw(1))
                ->from('usage_snapshot_rollups')
                ->whereColumn('usage_snapshot_rollups.snapshotable_type', 'usage_snapshots.snapshotable_type')
                ->whereColumn('usage_snapshot_rollups.snapshotable_id', 'usage_snapshots.snapshotable_id')
                ->where('usage_snapshot_rollups.period', $period))
            ->groupBy('snapshotable_type', 'snapshotable_id');

        $count = 0;

        DB::table('usage_snapshots as latest')
            ->joinSub($totals, 'totals', fn (JoinClause $join) => $join
                ->on('latest.snapshotable_type', '=', 'totals.snapshotable_type')
                ->on('latest.snapshotable_id', '=', 'totals.snapshotable_id')
                ->on('latest.collected_at', '=', 'totals.last_collected_at'))
            ->select('latest.id', 'latest.account_id', 'latest.node_id', 'latest.disk_bytes', 'totals.snapshotable_type', 'totals.snapshotable_id', 'totals.request_count_sum', 'totals.bytes_sent_sum')
            ->chunkById(500, function (Collection $rows) use ($period, &$count): void {
                foreach ($rows as $row) {
                    UsageSnapshotRollup::query()->updateOrCreate(
                        ['snapshotable_type' => $row->snapshotable_type, 'snapshotable_id' => $row->snapshotable_id, 'period' => $period],
                        [
                            'account_id' => $row->account_id,
                            'node_id' => $row->node_id,
                            'disk_bytes_last' => $row->disk_bytes,
                            'request_count_sum' => $row->request_count_sum === null ? null : (int) $row->request_count_sum,
                            'bytes_sent_sum' => $row->bytes_sent_sum === null ? null : (int) $row->bytes_sent_sum,
                        ],
                    );

                    $count++;
                }
            }, 'latest.id', 'id');

        return $count;
    }
}
