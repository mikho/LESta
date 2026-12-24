<?php

namespace App\Policies;

use App\Models\Node;
use App\Models\User;

/**
 * Node implements ProviderAdminManaged, but AuthorizationServiceProvider's PERMISSION_BACKED_MODELS
 * excludes it from the blanket Gate::before bypass: every ability below is a real
 * Permission::CATALOG check instead, so a platform role can be granted, say, nodes.view without
 * nodes.delete. A non-admin (an account owner, member, or stranger) has no path to any Node
 * ability regardless, since hasPermission() only ever consults a platform-scope membership, and a
 * node is platform infrastructure with no account scoping at all.
 *
 * view/update/suspend additionally pass for a user with a real NodeAdminGrant for this
 * specific node (see that model's own doc comment): a real, narrower delegation below full
 * platform admin, infrastructure-only. viewAny/create/delete never consult a grant -- browsing
 * every node on the platform, and adding/removing a node from the fleet, are not delegable.
 */
class NodePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('nodes.view_any') || $user->nodeAdminGrants()->exists();
    }

    public function view(User $user, Node $node): bool
    {
        return $user->hasPermission('nodes.view') || $user->hasNodeAdminGrant($node);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('nodes.create');
    }

    public function update(User $user, Node $node): bool
    {
        return $user->hasPermission('nodes.update') || $user->hasNodeAdminGrant($node);
    }

    public function delete(User $user, Node $node): bool
    {
        return $user->hasPermission('nodes.delete');
    }

    public function suspend(User $user, Node $node): bool
    {
        return $user->hasPermission('nodes.suspend') || $user->hasNodeAdminGrant($node);
    }

    /**
     * Lifting a suspension is the provider's alone: a grant holder could otherwise undo the
     * provider's own suspension of the node.
     */
    public function unsuspend(User $user, Node $node): bool
    {
        return $user->hasPermission('nodes.unsuspend');
    }

    /**
     * Issuing an enrollment token revokes the node's credential and lets whoever holds the token
     * enroll a machine as this node, which then receives every signed payload (mailbox and
     * database passwords, backup keys). Never delegable with a grant.
     */
    public function enroll(User $user, Node $node): bool
    {
        return $user->hasPermission('nodes.update');
    }

    /**
     * The hostname is where tenants' one-time Adminer and webmail tokens are posted, and both it
     * and the mail host name are reserved for the platform on every node (AvailableWebHostname),
     * so setting one to a customer's domain would lock that customer out of it. Never delegable
     * with a grant.
     */
    public function changeHostname(User $user, Node $node): bool
    {
        return $user->hasPermission('nodes.update');
    }
}
