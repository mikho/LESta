<?php

namespace App\Actions\Nodes;

use App\Enums\SuspensionSource;
use App\Models\AuditEvent;
use App\Models\NodeCapability;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SuspendNodeCapability
{
    public function handle(User $actor, NodeCapability $nodeCapability): void
    {
        Gate::forUser($actor)->authorize('suspend', $nodeCapability);

        if ($nodeCapability->isSuspended()) {
            return;
        }

        DB::transaction(function () use ($actor, $nodeCapability): void {
            // The provider's suspension is marked as such, so a node admin grant cannot lift it.
            $source = $actor->hasPermission('nodes.update') ? SuspensionSource::Provider : SuspensionSource::Manual;
            $nodeCapability->suspend($source);

            AuditEvent::record($nodeCapability, 'node_capability.suspended', $actor, null, ['source' => $source->value]);
        });
    }
}
