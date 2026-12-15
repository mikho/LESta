<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WebDomain;

class WebDomainPolicy extends AccountOwnedResourcePolicy
{
    protected function viewAnyPermission(): string
    {
        return 'web_domains.view_any';
    }

    /**
     * Reading a site's files shows its secrets (a database password in a configuration file), so
     * it takes the role that may write them, not any member as view does.
     */
    public function viewFiles(User $user, WebDomain $webDomain): bool
    {
        return $this->update($user, $webDomain);
    }
}
