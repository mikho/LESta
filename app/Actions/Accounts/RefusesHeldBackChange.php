<?php

namespace App\Actions\Accounts;

use App\Models\CronJob;
use App\Models\DnsZone;
use App\Models\User;
use App\Models\WebDomain;
use Illuminate\Validation\ValidationException;

/**
 * Something the provider or reseller suspended is not changed by someone who could not lift that
 * suspension. Renaming a suspended web domain or DNS zone frees its name to be added again,
 * unsuspended, and a suspended cron job given a new command and its old command added as a new
 * job runs again: either undoes the suspension, as deleting and adding it again would (audit
 * A-07). The edit pages still open; only the change is refused.
 */
class RefusesHeldBackChange
{
    public function assertAllowed(User $actor, WebDomain|DnsZone|CronJob $resource, string $field): void
    {
        if (! $resource->isSuspended()) {
            return;
        }

        if (app(ResolvesSuspensionAuthority::class)->mayLiftResource($actor, $resource->account, $resource->suspension_source)) {
            return;
        }

        throw ValidationException::withMessages([
            $field => __('This is suspended by your provider. It cannot be changed until the suspension is lifted.'),
        ]);
    }
}
