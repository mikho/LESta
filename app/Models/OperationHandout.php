<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One signed hand-out of an operation: the operation ID the signer gave it, which the node's
 * signed result names.
 *
 * @property int $id
 * @property string $operation_id
 * @property int $provisioning_operation_id
 * @property int $node_id
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 */
#[Fillable(['operation_id', 'provisioning_operation_id', 'node_id', 'expires_at'])]
class OperationHandout extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    /**
     * Hand-outs a week old, removed by the scheduled model:prune. The longest operation runs three
     * hours; a result later than a week is dropped as unknown.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subWeek());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ProvisioningOperation, $this>
     */
    public function provisioningOperation(): BelongsTo
    {
        return $this->belongsTo(ProvisioningOperation::class);
    }
}
