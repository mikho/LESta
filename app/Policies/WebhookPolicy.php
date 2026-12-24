<?php

namespace App\Policies;

use App\Models\Account;
use App\Models\User;
use App\Models\Webhook;

/**
 * An account's webhooks are its owners' (a reseller account's owners for the accounts it
 * manages); platform-wide webhooks, which see every account, need webhooks.manage.
 */
class WebhookPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->ownsAnyAccount() || $user->hasPermission('webhooks.manage');
    }

    /**
     * A suspended account is read, not changed (BlocksSuspendedAccountWrites), and the route that
     * adds a webhook names its account in the body, out of that middleware's sight: the rule is
     * kept here. The provider, which acts on suspended accounts, is not held to it.
     */
    public function create(User $user, ?Account $account = null): bool
    {
        if ($account?->isSuspended() && ! $user->hasPermission('accounts.update')) {
            return false;
        }

        return $this->manages($user, $account);
    }

    public function manage(User $user, Webhook $webhook): bool
    {
        return $this->manages($user, $webhook->account);
    }

    private function manages(User $user, ?Account $account): bool
    {
        return $account === null ? $user->hasPermission('webhooks.manage') : $user->hasAccountRole($account, 'owner');
    }
}
