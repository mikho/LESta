<?php

namespace App\Console\Commands;

use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Models\ProvisioningOperation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention for operations (config/retention.php). First clears what finished operations read back
 * from a node (file contents, log lines) once it is a day old: the panel uses it within seconds.
 * Then removes finished operations past their days, except the newest one of a resource that still
 * exists, which the resource's status is read from. A delete is the last operation of a resource
 * that is gone, so it is never kept.
 */
class PruneProvisioningOperations extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'provisioning:prune';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clear old read-back data from operations and delete operations past their retention.';

    public function handle(): int
    {
        $finished = array_map(
            fn (ProvisioningStatus $status): string => $status->value,
            array_filter(ProvisioningStatus::cases(), fn (ProvisioningStatus $status): bool => ! in_array($status, [ProvisioningStatus::Pending, ProvisioningStatus::Dispatched], true)),
        );

        $cleared = DB::table('provisioning_operations')
            ->whereNotNull('data')
            ->whereIn('status', $finished)
            ->where('updated_at', '<', now()->subHours((int) config('retention.operation_data_hours')))
            ->update(['data' => null]);

        $deleted = 0;

        // Ids first, then the delete: MariaDB refuses a delete whose subquery reads the same table.
        do {
            $ids = ProvisioningOperation::query()
                ->from('provisioning_operations as old')
                ->whereIn('old.status', $finished)
                ->where('old.created_at', '<', now()->subDays((int) config('retention.operations_days')))
                ->where(fn ($query) => $query
                    ->where('old.operation', ProvisioningVerb::Delete->value)
                    ->orWhereExists(fn ($newer) => $newer
                        ->from('provisioning_operations as newer')
                        ->whereColumn('newer.provisionable_type', 'old.provisionable_type')
                        ->whereColumn('newer.provisionable_id', 'old.provisionable_id')
                        ->whereColumn('newer.id', '>', 'old.id')))
                ->orderBy('old.id')
                ->limit(1000)
                ->pluck('old.id');

            $deleted += DB::table('provisioning_operations')->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);

        $this->info("Cleared read-back data on {$cleared} operation(s); deleted {$deleted} operation(s).");

        return self::SUCCESS;
    }
}
