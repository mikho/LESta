<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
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
 * @property array{signed: string, key_id: int, signature: string}|null $signed the signature a passkey confirmation produced, handed out as it is
 * @property string|null $confirmed_by the name of the passkey that confirmed it
 * @property int|null $confirmed_by_user_id
 * @property Carbon|null $delivered_at when a confirmed signature was first handed to the node
 * @property Carbon|null $created_at
 */
#[Fillable(['operation_id', 'provisioning_operation_id', 'node_id', 'expires_at', 'signed', 'confirmed_by', 'confirmed_by_user_id', 'delivered_at'])]
#[Hidden(['signed'])]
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
            'signed' => 'encrypted:array',
            'delivered_at' => 'datetime',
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
