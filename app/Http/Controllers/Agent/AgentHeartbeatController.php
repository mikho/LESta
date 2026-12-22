<?php

namespace App\Http\Controllers\Agent;

use App\Actions\Nodes\FollowAgentUpgrade;
use App\Actions\Nodes\RecordNodeInventory;
use App\Actions\Provisioning\SignsOperationsForNode;
use App\Enums\NodeCapabilityStatus;
use App\Enums\NodeCapabilityType;
use App\Enums\ProvisioningStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agent\StoreHeartbeatRequest;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\ProvisioningOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AgentHeartbeatController extends Controller
{
    /**
     * Record a node's heartbeat: last_seen_at, reported agent/protocol version, and per-
     * capability liveness/status. Never creates NodeCapability rows, only updates rows that
     * already exist, matching this phase's own explicit boundary.
     *
     * Status transitions are heartbeat-driven only: a capability this heartbeat reports present
     * becomes Running when its health_state is "healthy" (every systemd unit behind it is active)
     * and Stopped otherwise; a capability known to this node but absent from this heartbeat's own array only
     * changes if it was previously Running, in which case it becomes Stopped (absence is not new
     * information for a capability that was already NotInstalled or Stopped). Suspension
     * (suspended_at/suspension_source) is never touched here -- only the underlying status value
     * changes, independently of whatever an admin has separately suspended.
     */
    public function store(StoreHeartbeatRequest $request): JsonResponse
    {
        /** @var Node $node */
        $node = $request->attributes->get('node');

        $validated = $request->validated();

        $timestamp = Carbon::parse($validated['timestamp']);

        if (now()->diffInMinutes($timestamp, true) > 5) {
            return response()->json(['error' => 'Heartbeat timestamp is too far from server time.'], 422);
        }

        if ($node->last_seen_at !== null && $timestamp->lessThan($node->last_seen_at)) {
            // An out-of-order or replayed delivery, not a real problem: acknowledge without
            // touching state, so a newer heartbeat already recorded is never overwritten.
            return response()->json(['ack' => true, 'next_heartbeat_seconds' => 60]);
        }

        DB::transaction(function () use ($node, $validated, $timestamp): void {
            $node->forceFill([
                'last_seen_at' => $timestamp,
                'protocol_version' => $validated['protocol_version'],
                'agent_version' => $validated['agent_version'],
            ]);

            // An older agent sends no service states; keep the last ones it never replaced.
            if (array_key_exists('services', $validated)) {
                $node->forceFill(['service_states' => array_map(
                    fn (array $service): array => ['name' => $service['name'], 'state' => $service['state']],
                    $validated['services'] ?? [],
                )]);
            }

            if (array_key_exists('php_versions', $validated)) {
                $node->forceFill(['php_versions' => array_values($validated['php_versions'] ?? [])]);
            }

            // Only an agent that reads /proc sends this; an older one leaves the last figures.
            if (is_array($validated['resources'] ?? null)) {
                $node->forceFill(['resources' => $validated['resources']]);
            }

            // Fills the inventory and saves; the save after it is the one write of the node row
            // when the heartbeat carries no inventory, and no query when it did.
            app(RecordNodeInventory::class)->handle($node, $validated);
            $node->save();

            $reportedHealth = array_column($validated['capabilities'] ?? [], 'health_state', 'capability');
            $seen = [];

            foreach ($node->capabilities as $capability) {
                $type = NodeCapabilityType::tryFrom($capability->capability);

                if ($type === null || ! $type->supportsStatusTracking()) {
                    continue;
                }

                if (array_key_exists($capability->capability, $reportedHealth)) {
                    // Present and every service behind it up is running; present with a service
                    // down is stopped (the agent reports "unhealthy").
                    $status = $reportedHealth[$capability->capability] === 'healthy' ? NodeCapabilityStatus::Running : NodeCapabilityStatus::Stopped;

                    if ($capability->status !== $status) {
                        $capability->forceFill(['status' => $status])->save();
                    }

                    $seen[] = $capability->id;

                    continue;
                }

                if ($capability->status === NodeCapabilityStatus::Running) {
                    $capability->forceFill(['status' => NodeCapabilityStatus::Stopped])->save();
                }
            }

            // One write for every capability this heartbeat reported, not one a capability.
            if ($seen !== []) {
                NodeCapability::query()->whereKey($seen)->update(['last_seen_at' => now()]);
            }
        });

        // Before the hand-out below, so a probe the queue dispatches at once goes out now.
        app(FollowAgentUpgrade::class)->handle($node);

        // Fast-lane capabilities are only ever handed out by the fast lane
        // (AgentFileOperationController), once each; never here as well. Each is signed again
        // every time it is handed out; one the signer could not sign stays Dispatched for the next
        // heartbeat. An operation past its deadline (about to be failed) or still waiting for an
        // administrator's passkey takes no place in the batch.
        $batchSize = (int) config('provisioning.heartbeat_batch_size');

        $pendingOperations = ProvisioningOperation::query()
            ->where('node_id', $node->id)
            ->where('status', ProvisioningStatus::Dispatched)
            ->whereNotIn('capability', ProvisioningOperation::FAST_LANE)
            ->where(fn ($query) => $query->whereNull('deadline')->orWhere('deadline', '>', now()))
            ->where(fn ($query) => $query
                ->where('confirmation_required', false)
                ->orWhereHas('handouts', fn ($handouts) => $handouts->whereNotNull('signed')->where('expires_at', '>', now())))
            ->oldest('dispatched_at')
            ->limit($batchSize)
            ->get();

        // A full batch means more are waiting: the node comes back in 10 seconds, not a minute, so a
        // resync of a few hundred operations or one busy tenant is delivered before the deadline
        // fails the rest (audit A-04, 2026-12-17: 10 a minute against a 5-minute deadline).
        return response()->json([
            'ack' => true,
            'next_heartbeat_seconds' => $pendingOperations->count() >= $batchSize ? 10 : 60,
            'pending_operations' => app(SignsOperationsForNode::class)->handle($node, $pendingOperations)['signed'],
        ]);
    }
}
