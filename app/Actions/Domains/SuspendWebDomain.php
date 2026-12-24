<?php

namespace App\Actions\Domains;

use App\Actions\Accounts\RaisesSuspension;
use App\Actions\Accounts\ResolvesSuspensionAuthority;
use App\Actions\Provisioning\RecordsProvisioningOperation;
use App\Actions\Provisioning\ResolvesWebCapableNode;
use App\Enums\ProvisioningVerb;
use App\Enums\SuspensionSource;
use App\Models\AuditEvent;
use App\Models\User;
use App\Models\WebDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class SuspendWebDomain
{
    public function handle(User $actor, WebDomain $webDomain, ?SuspensionSource $source = null): void
    {
        Gate::forUser($actor)->authorize('suspend', $webDomain);

        $source ??= app(ResolvesSuspensionAuthority::class)->suspendingLevel($actor, $webDomain->account);

        if ($webDomain->isSuspended()) {
            app(RaisesSuspension::class)->handle($actor, $webDomain, $source, 'web_domain.suspension_raised');

            return;
        }

        DB::transaction(function () use ($actor, $webDomain, $source): void {
            $webDomain->suspend($source);
            $webDomain->bumpDesiredStateVersion();

            $capabilities = app(ResolvesWebCapableNode::class)->resolveFor($webDomain->node, $webDomain->web_server->value);
            $correlationId = (string) Str::uuid();

            AuditEvent::record($webDomain, 'web_domain.suspended', $actor, $correlationId, ['source' => $source->value]);

            foreach ($capabilities as $capability) {
                app(RecordsProvisioningOperation::class)->record(
                    $webDomain,
                    $capability,
                    ProvisioningVerb::Suspend,
                    $webDomain->toProvisioningPayload($capability),
                    $correlationId,
                    $webDomain->desired_state_version,
                );
            }

            if ($webDomain->php_version !== null) {
                app(RecordsProvisioningOperation::class)->record(
                    $webDomain,
                    'web.php-fpm.v1',
                    ProvisioningVerb::Suspend,
                    $webDomain->toPhpFpmProvisioningPayload(),
                    $correlationId,
                    $webDomain->desired_state_version,
                );
            }
        });
    }
}
