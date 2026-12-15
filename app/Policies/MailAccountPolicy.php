<?php

namespace App\Policies;

use App\Actions\Accounts\ResolvesSuspensionAuthority;
use App\Enums\SuspensionSource;
use App\Models\MailAccount;
use App\Models\MailDomain;
use App\Models\User;

class MailAccountPolicy
{
    public function viewAny(User $user, MailDomain $mailDomain): bool
    {
        return $user->hasAnyAccountMembership($mailDomain->account);
    }

    public function view(User $user, MailAccount $mailAccount): bool
    {
        return $user->hasAnyAccountMembership($mailAccount->mailDomain->account);
    }

    public function create(User $user, MailDomain $mailDomain): bool
    {
        return $user->hasAccountRole($mailDomain->account, 'owner');
    }

    public function update(User $user, MailAccount $mailAccount): bool
    {
        return $user->hasAccountRole($mailAccount->mailDomain->account, 'owner');
    }

    public function suspend(User $user, MailAccount $mailAccount): bool
    {
        return $user->hasAccountRole($mailAccount->mailDomain->account, 'owner');
    }

    /**
     * A suspension that came down from the domain (and through it from the account) is lifted only by
     * someone who may lift that one, as for every other resource of an account.
     */
    public function unsuspend(User $user, MailAccount $mailAccount): bool
    {
        $source = $mailAccount->suspension_source === SuspensionSource::Cascade
            ? $mailAccount->mailDomain->suspension_source
            : $mailAccount->suspension_source;

        return $user->hasAccountRole($mailAccount->mailDomain->account, 'owner')
            && app(ResolvesSuspensionAuthority::class)->mayLiftResource($user, $mailAccount->mailDomain->account, $source);
    }

    public function delete(User $user, MailAccount $mailAccount): bool
    {
        return $user->hasAccountRole($mailAccount->mailDomain->account, 'owner');
    }
}
