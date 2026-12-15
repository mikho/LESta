<?php

namespace App\Policies;

use App\Actions\Accounts\ResolvesSuspensionAuthority;
use App\Enums\SuspensionSource;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\User;

class DnsRecordPolicy
{
    public function viewAny(User $user, DnsZone $dnsZone): bool
    {
        return $user->hasAnyAccountMembership($dnsZone->account);
    }

    public function view(User $user, DnsRecord $dnsRecord): bool
    {
        return $user->hasAnyAccountMembership($dnsRecord->dnsZone->account);
    }

    public function create(User $user, DnsZone $dnsZone): bool
    {
        return $user->hasAccountRole($dnsZone->account, 'owner');
    }

    public function update(User $user, DnsRecord $dnsRecord): bool
    {
        return $user->hasAccountRole($dnsRecord->dnsZone->account, 'owner');
    }

    public function suspend(User $user, DnsRecord $dnsRecord): bool
    {
        return $user->hasAccountRole($dnsRecord->dnsZone->account, 'owner');
    }

    /**
     * A suspension that came down from the zone (and through it from the account) is lifted only by
     * someone who may lift that one, as for every other resource of an account.
     */
    public function unsuspend(User $user, DnsRecord $dnsRecord): bool
    {
        $source = $dnsRecord->suspension_source === SuspensionSource::Cascade
            ? $dnsRecord->dnsZone->suspension_source
            : $dnsRecord->suspension_source;

        return $user->hasAccountRole($dnsRecord->dnsZone->account, 'owner')
            && app(ResolvesSuspensionAuthority::class)->mayLiftResource($user, $dnsRecord->dnsZone->account, $source);
    }

    public function delete(User $user, DnsRecord $dnsRecord): bool
    {
        return $user->hasAccountRole($dnsRecord->dnsZone->account, 'owner');
    }
}
