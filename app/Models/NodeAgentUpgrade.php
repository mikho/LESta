<?php

namespace App\Models;

use App\Concerns\HasUuid;
use App\Concerns\PrunesFinishedNodeActions;
use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use Database\Factories\NodeAgentUpgradeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;

/**
 * One request to install a signed agent release on a node (node.agent-upgrade.v1). The node fetches
 * the release with a one-time token (only its hash is kept here) and installs it only when the
 * release is signed by a key it pins. The upgrade stays only when the new version confirms itself by
 * accepting the panel's signed probe (an observe of the same capability); otherwise the node rolls
 * it back.
 *
 * @property int $id
 * @property string $uuid
 * @property int $node_id
 * @property int|null $user_id
 * @property string|null $from_version
 * @property string $to_version
 * @property string $sha256
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $downloaded_at
 * @property Carbon|null $probe_requested_at when the panel sent the probe, after the heartbeat reported the new version
 * @property Carbon|null $confirmed_at when the new version accepted the probe
 * @property Carbon|null $rolled_back_at when the panel saw the node back on another version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['node_id', 'user_id', 'from_version', 'to_version', 'sha256', 'token_hash', 'expires_at'])]
class NodeAgentUpgrade extends Model
{
    /** @use HasFactory<NodeAgentUpgradeFactory> */
    use HasFactory, HasUuid, PrunesFinishedNodeActions;

    public const string CAPABILITY = 'node.agent-upgrade.v1';

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'downloaded_at' => 'datetime',
            'probe_requested_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    /**
     * The install itself, not the probe that follows it.
     *
     * @return MorphOne<ProvisioningOperation, $this>
     */
    public function upgradeOperation(): MorphOne
    {
        return $this->morphOne(ProvisioningOperation::class, 'provisionable')
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('operation', ProvisioningVerb::Update));
    }

    /**
     * Where the upgrade stands: the install's own status until it is applied, then waiting for the
     * new version's confirmation, then confirmed or rolled back.
     */
    public function outcome(): string
    {
        return match (true) {
            $this->confirmed_at !== null => 'confirmed',
            $this->rolled_back_at !== null => 'rolled_back',
            $this->upgradeOperation === null => 'pending',
            in_array($this->upgradeOperation->status, [ProvisioningStatus::Applied, ProvisioningStatus::AlreadyApplied], true) => 'confirming',
            default => $this->upgradeOperation->status->value,
        };
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return MorphOne<ProvisioningOperation, $this>
     */
    public function latestProvisioningOperation(): MorphOne
    {
        return $this->morphOne(ProvisioningOperation::class, 'provisionable')->latestOfMany();
    }
}
