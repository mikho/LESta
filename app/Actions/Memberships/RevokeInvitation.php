<?php

namespace App\Actions\Memberships;

use App\Models\AccountInvitation;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Withdraws an invitation that has not been accepted: its link stops working.
 */
class RevokeInvitation
{
    public function handle(User $actor, AccountInvitation $invitation): void
    {
        Gate::forUser($actor)->authorize('create', [Membership::class, $invitation->account]);

        DB::transaction(function () use ($actor, $invitation): void {
            AuditEvent::record($invitation, 'membership.invitation_revoked', $actor, null, ['email' => $invitation->email]);

            $invitation->delete();
        });
    }
}
