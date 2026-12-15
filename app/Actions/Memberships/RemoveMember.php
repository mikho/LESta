<?php

namespace App\Actions\Memberships;

use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RemoveMember
{
    public function handle(User $actor, Membership $membership): void
    {
        Gate::forUser($actor)->authorize('delete', $membership);

        if ($membership->account_id === null) {
            throw ValidationException::withMessages([
                'membership' => 'A platform-scope membership cannot be removed here.',
            ]);
        }

        DB::transaction(function () use ($actor, $membership): void {
            if ($membership->role->name === 'owner') {
                $remainingOwners = Membership::query()
                    ->where('account_id', $membership->account_id)
                    ->where('id', '!=', $membership->id)
                    ->whereHas('role', fn ($query) => $query->where('name', 'owner'))
                    ->count();

                if ($remainingOwners === 0) {
                    throw ValidationException::withMessages([
                        'membership' => 'An account must always have at least one owner.',
                    ]);
                }
            }

            AuditEvent::record($membership, 'membership.removed', $actor, null, ['user_id' => $membership->user_id, 'email' => $membership->user->email, 'role' => $membership->role->name]);

            // Webhooks the member created stop delivering: they would otherwise keep sending the
            // account's events to an address chosen by someone who no longer has access.
            Webhook::query()
                ->where('account_id', $membership->account_id)
                ->where('created_by', $membership->user_id)
                ->whereNull('disabled_at')
                ->update(['disabled_at' => now()]);

            $membership->delete();
        });
    }
}
