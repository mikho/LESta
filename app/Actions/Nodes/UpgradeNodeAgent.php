<?php

namespace App\Actions\Nodes;

use App\Actions\Provisioning\RecordsProvisioningOperation;
use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\NodeAgentUpgrade;
use App\Models\User;
use App\Services\AgentUpgrade\AgentRelease;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Asks a node to install the signed agent release this control plane carries. Two signatures stand
 * between the panel and the node's root: the operation is signed by the operation signer only after
 * an administrator confirmed it with a passkey, and the release itself is signed with an offline
 * release key the node pins from the repository. The node checks both; the panel only relays.
 */
class UpgradeNodeAgent
{
    /**
     * What an administrator sees before asking for the upgrade: the release this panel carries.
     *
     * @return array{current_version: string|null, release: array{version: string, sha256: string, commit: string}|null, upgradeable: bool, reason: string|null}
     */
    public function describe(User $actor, Node $node): array
    {
        Gate::forUser($actor)->authorize('update', $node);

        $release = AgentRelease::inspect();
        $reason = match (true) {
            is_string($release) => $release,
            $node->agent_version !== null && version_compare($release->version(), $node->agent_version, '<=') => Lang::string('The node already runs this version or a newer one.'),
            $this->hasPendingUpgrade($node) => Lang::string('An upgrade of this node is already in progress.'),
            default => null,
        };

        return [
            'current_version' => $node->agent_version,
            'release' => is_string($release) ? null : ['version' => $release->version(), 'sha256' => $release->sha256(), 'commit' => $release->manifest->commit],
            'upgradeable' => $reason === null,
            'reason' => $reason,
        ];
    }

    /**
     * @param  array{version: string, sha256: string}  $input  the release the administrator saw
     */
    public function handle(User $actor, Node $node, array $input): NodeAgentUpgrade
    {
        Gate::forUser($actor)->authorize('update', $node);

        $details = $this->describe($actor, $node);
        $release = AgentRelease::current();

        if (! $details['upgradeable'] || $release === null) {
            throw ValidationException::withMessages(['upgrade' => $details['reason'] ?? Lang::string('This control plane carries no signed agent release.')]);
        }

        if ($input['version'] !== $release->version() || $input['sha256'] !== $release->sha256()) {
            throw ValidationException::withMessages(['upgrade' => __('The release changed while the upgrade was open. Open it again.')]);
        }

        return DB::transaction(function () use ($actor, $node, $release): NodeAgentUpgrade {
            $token = bin2hex(random_bytes(32));

            $upgrade = NodeAgentUpgrade::create([
                'node_id' => $node->id,
                'user_id' => $actor->id,
                'from_version' => $node->agent_version,
                'to_version' => $release->version(),
                'sha256' => $release->sha256(),
                'token_hash' => NodeAgentUpgrade::hashToken($token),
                // The operation waits for its passkey confirmation, then for the node.
                'expires_at' => now()->addMinutes((int) config('provisioning.confirmation_deadline_minutes') + 60),
            ]);

            $correlationId = (string) Str::uuid();

            AuditEvent::record($upgrade, 'node.agent_upgrade', $actor, $correlationId);

            app(RecordsProvisioningOperation::class)->record(
                $upgrade,
                NodeAgentUpgrade::CAPABILITY,
                ProvisioningVerb::Update,
                [
                    'version' => $release->version(),
                    'release_url' => Str::beforeLast(route('agent.agent-release', ['file' => 'manifest']), '/manifest'),
                    'download_token' => $token,
                ],
                $correlationId,
            );

            return $upgrade;
        });
    }

    /**
     * An upgrade is in progress until it is installed and then confirmed or rolled back. One the
     * panel never hears the end of stops blocking a new upgrade a while after the node's own
     * confirmation window.
     */
    private function hasPendingUpgrade(Node $node): bool
    {
        return NodeAgentUpgrade::query()
            ->where('node_id', $node->id)
            ->whereNull('confirmed_at')
            ->whereNull('rolled_back_at')
            ->whereHas('upgradeOperation', fn ($query) => $query->where(fn ($query) => $query
                ->whereIn('status', [ProvisioningStatus::Pending, ProvisioningStatus::Dispatched])
                ->orWhere(fn ($query) => $query
                    ->whereIn('status', [ProvisioningStatus::Applied, ProvisioningStatus::AlreadyApplied])
                    ->where('completed_at', '>', now()->subMinutes(FollowAgentUpgrade::ROLLED_BACK_AFTER_MINUTES * 2)))))
            ->exists();
    }
}
