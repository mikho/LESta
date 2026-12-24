<?php

namespace App\Actions\Mail;

use App\Actions\Accounts\RaisesSuspension;
use App\Actions\Accounts\ResolvesSuspensionAuthority;
use App\Actions\Provisioning\RecordsProvisioningOperation;
use App\Actions\Provisioning\ResolvesMailCapableNode;
use App\Enums\ProvisioningVerb;
use App\Enums\SuspensionSource;
use App\Models\AuditEvent;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class SuspendMailAccount
{
    public function handle(User $actor, MailAccount $mailAccount, ?SuspensionSource $source = null): void
    {
        Gate::forUser($actor)->authorize('suspend', $mailAccount);

        // A reseller's suspension is the reseller's, not the customer's to lift.
        $source ??= app(ResolvesSuspensionAuthority::class)->suspendingLevel($actor, $mailAccount->mailDomain->account);

        if ($mailAccount->isSuspended()) {
            app(RaisesSuspension::class)->handle($actor, $mailAccount, $source, 'mail_account.suspension_raised');

            return;
        }

        DB::transaction(function () use ($actor, $mailAccount, $source): void {
            $mailAccount->suspend($source);

            // Standalone account suspension (not part of a domain cascade): the domain itself
            // does not transition, so this is recorded as an Update against the domain, not a
            // Suspend, mirroring DnsRecord's own identical precedent.
            $mailDomain = $mailAccount->mailDomain;
            $mailDomain->bumpDesiredStateVersion();

            $capability = app(ResolvesMailCapableNode::class)->resolveFor($mailDomain->node);
            $correlationId = (string) Str::uuid();

            AuditEvent::record($mailAccount, 'mail_account.suspended', $actor, $correlationId, ['source' => $source->value]);

            app(RecordsProvisioningOperation::class)->record(
                $mailDomain,
                $capability,
                ProvisioningVerb::Update,
                $mailDomain->toProvisioningPayload(),
                $correlationId,
                $mailDomain->desired_state_version,
            );
        });
    }
}
