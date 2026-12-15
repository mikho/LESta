<?php

namespace App\Actions\Nodes;

use App\Actions\Provisioning\RecordsProvisioningOperation;
use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\NodeAgentUpgrade;
use App\Models\ProvisioningOperation;
use Illuminate\Support\Facades\DB;

/**
 * Runs on every heartbeat and follows the node's latest agent upgrade once it is installed. When
 * the node reports the new version, the panel sends the signed probe the new agent confirms the
 * upgrade with (RecordsAgentUpgradeConfirmation records its answer); it does so too when the
 * install's own result never arrived, since the reported version shows the install happened. A probe that failed (an agent
 * unit was not running yet, or the panel could not reach the node in time) is sent again, up to
 * PROBE_ATTEMPTS in all, while the node's window lasts. When the node reports another version after
 * that window has passed, it rolled the upgrade back.
 */
class FollowAgentUpgrade
{
    /**
     * The node rolls back five minutes after the switch; a minute later its daemon has restarted
     * on the previous version and reported it.
     */
    public const int ROLLED_BACK_AFTER_MINUTES = 6;

    /** How many probes one upgrade gets. */
    public const int PROBE_ATTEMPTS = 3;

    /** The node rolls back this many minutes after the switch; no probe is sent after that. */
    public const int CONFIRMATION_WINDOW_MINUTES = 5;

    public function handle(Node $node): void
    {
        $upgrade = $node->agentUpgrades()->with('upgradeOperation')->latest('id')->first();

        if ($upgrade === null || $upgrade->confirmed_at !== null || $upgrade->rolled_back_at !== null) {
            return;
        }

        $install = $upgrade->upgradeOperation;

        if ($install === null) {
            return;
        }

        $installed = $install->completed_at !== null
            && in_array($install->status, [ProvisioningStatus::Applied, ProvisioningStatus::AlreadyApplied], true);

        // The node runs the new version, so the install happened, whether or not its result got
        // through: the agent restarts three seconds after it answers, and a result lost in that
        // restart must not leave the upgrade unprobed and rolled back five minutes later.
        $resultLost = in_array($install->status, [ProvisioningStatus::Pending, ProvisioningStatus::Dispatched], true)
            && $install->dispatched_at !== null;

        if ($node->agent_version === $upgrade->to_version && ($installed || $resultLost)) {
            $this->requestProbe($upgrade, $install);

            return;
        }

        if (! $installed) {
            return;
        }

        if ($install->completed_at->greaterThan(now()->subMinutes(self::ROLLED_BACK_AFTER_MINUTES))) {
            return;
        }

        $rolledBack = NodeAgentUpgrade::query()
            ->whereKey($upgrade->getKey())
            ->whereNull('confirmed_at')
            ->whereNull('rolled_back_at')
            ->update(['rolled_back_at' => now()]);

        if ($rolledBack === 1) {
            AuditEvent::record($upgrade, 'node.agent_upgrade_rolled_back', null, $install->correlation_id, [
                'version' => $upgrade->to_version,
                'reported_version' => $node->agent_version,
            ]);
        }
    }

    private function requestProbe(NodeAgentUpgrade $upgrade, ProvisioningOperation $install): void
    {
        DB::transaction(function () use ($upgrade, $install): void {
            $locked = NodeAgentUpgrade::query()->whereKey($upgrade->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->confirmed_at !== null || $locked->rolled_back_at !== null) {
                return;
            }

            $probes = ProvisioningOperation::query()
                ->whereMorphedTo('provisionable', $locked)
                ->where('operation', ProvisioningVerb::Observe)
                ->orderBy('id')
                ->get(['id', 'status']);

            $last = $probes->last();

            if ($last !== null && ($last->status !== ProvisioningStatus::Failed
                || $probes->count() >= self::PROBE_ATTEMPTS
                || ($install->completed_at ?? $install->dispatched_at)?->lessThan(now()->subMinutes(self::CONFIRMATION_WINDOW_MINUTES)))) {
                return;
            }

            $locked->forceFill(['probe_requested_at' => now()])->save();

            app(RecordsProvisioningOperation::class)->record(
                $locked,
                NodeAgentUpgrade::CAPABILITY,
                ProvisioningVerb::Observe,
                ['version' => $locked->to_version],
                $install->correlation_id,
                desiredStateVersion: 2,
            );
        });
    }
}
