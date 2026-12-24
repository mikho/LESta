<?php

namespace App\Actions\Dns;

use App\Actions\Accounts\RaisesSuspension;
use App\Actions\Accounts\ResolvesSuspensionAuthority;
use App\Actions\Provisioning\RecordsProvisioningOperation;
use App\Actions\Provisioning\ResolvesDnsCapableNode;
use App\Enums\ProvisioningVerb;
use App\Enums\SuspensionSource;
use App\Models\AuditEvent;
use App\Models\DnsRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class SuspendDnsRecord
{
    public function handle(User $actor, DnsRecord $dnsRecord, ?SuspensionSource $source = null): void
    {
        Gate::forUser($actor)->authorize('suspend', $dnsRecord);

        // A reseller's suspension is the reseller's, not the customer's to lift.
        $source ??= app(ResolvesSuspensionAuthority::class)->suspendingLevel($actor, $dnsRecord->dnsZone->account);

        if ($dnsRecord->isSuspended()) {
            app(RaisesSuspension::class)->handle($actor, $dnsRecord, $source, 'dns_record.suspension_raised');

            return;
        }

        DB::transaction(function () use ($actor, $dnsRecord, $source): void {
            $dnsRecord->suspend($source);

            // Standalone record suspension (not part of a zone cascade): the zone itself does
            // not transition, so this is recorded as an Update against the zone, not a Suspend.
            $dnsZone = $dnsRecord->dnsZone;
            $dnsZone->bumpDesiredStateVersion();

            $capability = app(ResolvesDnsCapableNode::class)->resolveFor($dnsZone->node);
            $correlationId = (string) Str::uuid();

            AuditEvent::record($dnsRecord, 'dns_record.suspended', $actor, $correlationId, ['source' => $source->value]);

            app(RecordsProvisioningOperation::class)->record(
                $dnsZone,
                $capability,
                ProvisioningVerb::Update,
                $dnsZone->toProvisioningPayload(),
                $correlationId,
                $dnsZone->desired_state_version,
            );
        });
    }
}
