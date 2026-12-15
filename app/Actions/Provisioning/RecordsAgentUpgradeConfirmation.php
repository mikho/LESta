<?php

namespace App\Actions\Provisioning;

use App\Contracts\OperationCompletionHandler;
use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Models\AuditEvent;
use App\Models\NodeAgentUpgrade;
use App\Models\ProvisioningOperation;

/**
 * The new agent accepting the panel's signed probe after an upgrade is the proof the upgrade works:
 * it got the operation through the heartbeat, verified it with the keys it pins, and applied it
 * as the version the upgrade installed (an older version refuses it), with every agent unit
 * running. It wrote the node's confirmation as it did ("confirmed": true), so the node keeps the
 * upgrade. An answer without it (no upgrade was waiting on the node) confirms nothing.
 */
class RecordsAgentUpgradeConfirmation implements OperationCompletionHandler
{
    public function handle(ProvisioningOperation $operation): void
    {
        if ($operation->capability !== NodeAgentUpgrade::CAPABILITY
            || $operation->operation !== ProvisioningVerb::Observe
            || ! in_array($operation->status, [ProvisioningStatus::Applied, ProvisioningStatus::AlreadyApplied], true)
            || ($operation->data['confirmed'] ?? false) !== true) {
            return;
        }

        $upgrade = $operation->provisionable;

        if (! $upgrade instanceof NodeAgentUpgrade) {
            return;
        }

        $confirmed = NodeAgentUpgrade::query()
            ->whereKey($upgrade->getKey())
            ->whereNull('confirmed_at')
            ->whereNull('rolled_back_at')
            ->update(['confirmed_at' => now()]);

        if ($confirmed === 1) {
            AuditEvent::record($upgrade, 'node.agent_upgrade_confirmed', null, $operation->correlation_id, ['version' => $upgrade->to_version]);

            // An install whose own result was lost in the agent's restart is shown by this
            // confirmation to have been applied; left as it is, it would be failed at its deadline.
            ProvisioningOperation::query()
                ->whereMorphedTo('provisionable', $upgrade)
                ->where('operation', ProvisioningVerb::Update)
                ->whereIn('status', [ProvisioningStatus::Pending, ProvisioningStatus::Dispatched])
                ->update(['status' => ProvisioningStatus::Applied, 'completed_at' => now()]);
        }
    }
}
