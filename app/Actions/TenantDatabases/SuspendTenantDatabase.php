<?php

namespace App\Actions\TenantDatabases;

use App\Actions\Accounts\RaisesSuspension;
use App\Actions\Accounts\ResolvesSuspensionAuthority;
use App\Actions\Provisioning\RecordsProvisioningOperation;
use App\Actions\Provisioning\ResolvesTenantDatabaseCapableNode;
use App\Enums\ProvisioningVerb;
use App\Enums\SuspensionSource;
use App\Models\AuditEvent;
use App\Models\TenantDatabase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class SuspendTenantDatabase
{
    public function handle(User $actor, TenantDatabase $tenantDatabase, ?SuspensionSource $source = null): void
    {
        Gate::forUser($actor)->authorize('suspend', $tenantDatabase);

        $source ??= app(ResolvesSuspensionAuthority::class)->suspendingLevel($actor, $tenantDatabase->account);

        if ($tenantDatabase->isSuspended()) {
            app(RaisesSuspension::class)->handle($actor, $tenantDatabase, $source, 'tenant_database.suspension_raised');

            return;
        }

        DB::transaction(function () use ($actor, $tenantDatabase, $source): void {
            $tenantDatabase->suspend($source);
            $tenantDatabase->bumpDesiredStateVersion();

            $capability = app(ResolvesTenantDatabaseCapableNode::class)->resolveFor($tenantDatabase->node);
            $correlationId = (string) Str::uuid();

            AuditEvent::record($tenantDatabase, 'tenant_database.suspended', $actor, $correlationId, ['source' => $source->value]);

            // No password: suspend never carries credentials in its payload, per the ADR's
            // "database credentials are never included in normal desired-state payloads"
            // restriction -- only create and the dedicated password-rotate operation do.
            app(RecordsProvisioningOperation::class)->record(
                $tenantDatabase,
                $capability,
                ProvisioningVerb::Suspend,
                $tenantDatabase->toProvisioningPayload(),
                $correlationId,
                $tenantDatabase->desired_state_version,
            );
        });
    }
}
