<?php

namespace App\Actions\Roles;

use App\Enums\RoleScope;
use App\Models\AuditEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UpdateRole
{
    use GrantsOnlyHeldPermissions;

    /**
     * @param  array<string, mixed>  $data  Expected shape: array{name: string, description: string|null, permissions: list<string>}
     */
    public function handle(User $actor, Role $role, array $data): void
    {
        Gate::forUser($actor)->authorize('update', $role);

        // provider_admin is the one role every real ProviderAdminManaged bypass and every
        // existing test in this app assumes always holds the full permission catalog -- editing
        // it here (renaming it, or narrowing its permissions) could silently strand every
        // provider admin's own access. It is not exposed as an editable row in the Roles admin
        // UI at all, but this guard stays here too as the actual, unbypassable boundary.
        if ($role->name === 'provider_admin') {
            throw ValidationException::withMessages([
                'role' => 'The provider_admin role cannot be edited.',
            ]);
        }

        // Only the provider's own (platform) roles are managed here. The account roles (owner,
        // member and the like) are fixed: every account policy depends on their names.
        if ($role->scope !== RoleScope::Platform) {
            throw ValidationException::withMessages([
                'role' => 'Only platform roles can be edited.',
            ]);
        }

        // Nobody edits a role they hold: that is changing one's own permissions.
        if ($actor->memberships()->whereNull('account_id')->where('role_id', $role->id)->exists()) {
            throw ValidationException::withMessages([
                'role' => __('You cannot edit a role you hold yourself.'),
            ]);
        }

        $this->ensureActorHolds($actor, array_values(array_diff($data['permissions'] ?? [], $role->permissions()->pluck('name')->all())));

        DB::transaction(function () use ($actor, $role, $data): void {
            $before = ['name' => $role->name, 'permissions' => $role->permissions()->orderBy('name')->pluck('name')->all()];

            $role->update([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
            ]);

            $permissionIds = Permission::query()
                ->whereIn('name', $data['permissions'] ?? [])
                ->pluck('id');

            $role->permissions()->sync($permissionIds);

            $after = $role->permissions()->orderBy('name')->pluck('name')->all();

            AuditEvent::record($role, 'role.updated', $actor, null, [
                'name' => ['from' => $before['name'], 'to' => $role->name],
                'permissions_added' => array_values(array_diff($after, $before['permissions'])),
                'permissions_removed' => array_values(array_diff($before['permissions'], $after)),
            ]);
        });
    }
}
