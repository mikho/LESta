<?php

namespace App\Concerns;

use App\Enums\ProvisioningStatus;
use App\Models\ProvisioningOperation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * For the records a node action leaves (a usage collection, a service action, an agent upgrade):
 * model:prune deletes them past retention.node_actions_days once none of their operations is
 * still on its way, and their operations with them. provisioning:prune keeps the newest operation
 * of a record that still exists, so without this both would stay for good.
 */
trait PrunesFinishedNodeActions
{
    use Prunable;

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('created_at', '<', now()->subDays((int) config('retention.node_actions_days')))
            ->whereNotExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from('provisioning_operations')
                ->where('provisioning_operations.provisionable_type', $this->getMorphClass())
                ->whereColumn('provisioning_operations.provisionable_id', $this->getTable().'.id')
                ->whereIn('provisioning_operations.status', [ProvisioningStatus::Pending->value, ProvisioningStatus::Dispatched->value]));
    }

    protected function pruning(): void
    {
        ProvisioningOperation::query()->whereMorphedTo('provisionable', $this)->delete();
    }
}
