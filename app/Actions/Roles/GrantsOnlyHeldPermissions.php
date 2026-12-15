<?php

namespace App\Actions\Roles;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * A role editor hands out only what they hold themselves: without this, one permission
 * (roles.create or roles.update) is every permission.
 */
trait GrantsOnlyHeldPermissions
{
    /**
     * @param  list<string>  $granted  The permission names this change adds to a role.
     *
     * @throws ValidationException
     */
    private function ensureActorHolds(User $actor, array $granted): void
    {
        if ($actor->isProviderAdmin()) {
            return;
        }

        $missing = array_values(array_filter($granted, fn (string $name): bool => ! $actor->hasPermission($name)));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'permissions' => __('You can only grant permissions you hold yourself. Not yours: :permissions.', ['permissions' => implode(', ', $missing)]),
            ]);
        }
    }
}
