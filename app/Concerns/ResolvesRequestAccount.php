<?php

namespace App\Concerns;

use App\Models\Account;

/**
 * For form requests that the panel and the API share.
 */
trait ResolvesRequestAccount
{
    /**
     * The account a request acts on: the API names it in its path, the panel acts on the user's
     * own first account. Null when the user has none (the controller then turns the request away).
     */
    private function requestAccount(): ?Account
    {
        $routeAccount = $this->route('account');

        if ($routeAccount instanceof Account) {
            return $routeAccount;
        }

        return $this->user()?->memberships()->whereNotNull('account_id')->with('account')->first()?->account;
    }
}
