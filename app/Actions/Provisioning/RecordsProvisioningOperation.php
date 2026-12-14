<?php

namespace App\Actions\Provisioning;

use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Jobs\DispatchProvisioningOperation;
use App\Models\ProvisioningOperation;
use App\Services\Provisioning\OperationConfirmation;
use App\Services\Provisioning\RequestDigest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Inertia\Inertia;

class RecordsProvisioningOperation
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(
        Model $provisionable,
        string $capability,
        ProvisioningVerb $operation,
        array $payload,
        string $correlationId,
        int $desiredStateVersion = 1,
    ): ProvisioningOperation {
        // Resource-agnostic action: $provisionable is expected to expose a `uuid` attribute
        // (WebDomain, DnsZone, CronJob, MailDomain, ... every real tenant resource that gets
        // provisioned to a node does; Account itself never does, since an Account is never
        // provisioned as its own capability resource), but the bare Model type-hint has no such
        // property.
        $resourceId = $provisionable->uuid; // @phpstan-ignore property.notFound
        $nodeId = $provisionable->node_id; // @phpstan-ignore property.notFound

        $row = ProvisioningOperation::create([
            'provisionable_type' => $provisionable->getMorphClass(),
            'provisionable_id' => $provisionable->getKey(),
            'node_id' => $nodeId,
            'resource_id' => $resourceId,
            'capability' => $capability,
            'operation' => $operation,
            'status' => ProvisioningStatus::Pending,
            'desired_state_version' => $desiredStateVersion,
            'payload' => $payload,
            'correlation_id' => $correlationId,
            'idempotency_key' => (string) Str::uuid(),
            'issued_at' => now(),
            'request_digest' => RequestDigest::for($capability, $operation->value, $resourceId, $desiredStateVersion, $payload),
        ]);

        if (OperationConfirmation::needed($capability, $operation->value, $payload)) {
            // The deadline is set now, not at dispatch: the signer needs it for the challenge, and
            // the administrator may confirm before the queue has dispatched the operation.
            $row->forceFill([
                'confirmation_required' => true,
                'deadline' => now()->addMinutes((int) config('provisioning.confirmation_deadline_minutes', 30)),
            ])->save();

            // The page that asked for it opens the passkey confirmation (operation-confirmation.tsx).
            if (request()->hasSession()) {
                Inertia::flash('confirmOperation', ['key' => $row->idempotency_key, 'capability' => $capability, 'operation' => $operation->value]);
            }
        }

        DispatchProvisioningOperation::dispatch($row->id)->afterCommit();

        return $row;
    }
}
