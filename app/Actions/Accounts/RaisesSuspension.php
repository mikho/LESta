<?php

namespace App\Actions\Accounts;

use App\Enums\SuspensionSource;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\CronJob;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\MailAccount;
use App\Models\MailDomain;
use App\Models\TenantDatabase;
use App\Models\User;
use App\Models\WebDomain;
use Illuminate\Support\Facades\DB;

/**
 * Suspending something that is already suspended. A duplicate submission writes nothing, but a
 * provider or reseller suspending what the owner suspended themselves takes the suspension over:
 * otherwise the owner's own suspension stays, and the owner may lift it (and with it what the
 * provider meant to stop). Nothing goes to the node: the thing is suspended there already.
 */
class RaisesSuspension
{
    public function handle(User $actor, Account|WebDomain|DnsZone|DnsRecord|MailDomain|MailAccount|TenantDatabase|CronJob $suspended, SuspensionSource $source, string $action): void
    {
        DB::transaction(function () use ($actor, $suspended, $source, $action): void {
            $previous = $suspended->suspension_source;

            if ($suspended->raiseSuspensionTo($source)) {
                AuditEvent::record($suspended, $action, $actor, null, ['from' => $previous?->value, 'source' => $source->value]);
            }
        });
    }
}
