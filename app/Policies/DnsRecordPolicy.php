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

    /**
     * A suspended record is changed only by someone who could lift its suspension: renaming it
     * and adding the old one again would undo a suspension by the reseller.
     */
    public function update(User $user, DnsRecord $dnsRecord): bool
    {
        return $user->hasAccountRole($dnsRecord->dnsZone->account, 'owner')
            && (! $dnsRecord->isSuspended() || $this->mayLiftSuspension($user, $dnsRecord));
    }

    public function suspend(User $user, DnsRecord $dnsRecord): bool
    {
        return $user->hasAccountRole($dnsRecord->dnsZone->account, 'owner');
    }

    public function unsuspend(User $user, DnsRecord $dnsRecord): bool
    {
        return $user->hasAccountRole($dnsRecord->dnsZone->account, 'owner') && $this->mayLiftSuspension($user, $dnsRecord);
    }

    /**
     * An owner deletes a suspended record only if they could lift its suspension: deleting and
     * adding it again would undo a suspension by the reseller (audit A-07).
     */
    public function delete(User $user, DnsRecord $dnsRecord): bool
    {
        return $user->hasAccountRole($dnsRecord->dnsZone->account, 'owner')
            && (! $dnsRecord->isSuspended() || $this->mayLiftSuspension($user, $dnsRecord));
    }

    /**
     * A suspension that came down from the zone (and through it from the account) is lifted only by
     * someone who may lift that one, as for every other resource of an account.
     */
    private function mayLiftSuspension(User $user, DnsRecord $dnsRecord): bool
    {
        $source = $dnsRecord->suspension_source === SuspensionSource::Cascade
            ? $dnsRecord->dnsZone->suspension_source
            : $dnsRecord->suspension_source;

        return app(ResolvesSuspensionAuthority::class)->mayLiftResource($user, $dnsRecord->dnsZone->account, $source);
    }
}
