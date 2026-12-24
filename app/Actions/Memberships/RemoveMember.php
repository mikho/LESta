<?php

namespace App\Actions\Memberships;

use App\Models\Account;
use App\Models\AccountInvitation;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Collection;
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

            // What the member set up stops working: invitations they sent would let them, or anyone
            // they chose, join again, and their webhooks would keep sending events to an address of
            // their choosing. That holds on this account and, for a reseller account, on the
            // accounts it manages, except those the member still owns in their own right.
            $reach = $this->accountsReachedThrough($membership);

            $invitationsWithdrawn = AccountInvitation::query()
                ->whereIn('account_id', $reach)
                ->where('invited_by', $membership->user_id)
                ->whereNull('accepted_at')
                ->delete();

            Webhook::query()
                ->whereIn('account_id', $reach)
                ->where('created_by', $membership->user_id)
                ->whereNull('disabled_at')
                ->update(['disabled_at' => now()]);

            AuditEvent::record($membership, 'membership.removed', $actor, null, [
                'user_id' => $membership->user_id,
                'email' => $membership->user->email,
                'role' => $membership->role->name,
                'invitations_withdrawn' => $invitationsWithdrawn,
            ]);

            $membership->delete();
        });
    }

    /**
     * The membership's account and the accounts it manages as a reseller, less those where the
     * member keeps an owner membership of their own.
     *
     * @return Collection<int, int>
     */
    private function accountsReachedThrough(Membership $membership): Collection
    {
        $managed = Account::query()->where('reseller_account_id', $membership->account_id)->pluck('id');

        $ownedDirectly = Membership::query()
            ->where('user_id', $membership->user_id)
            ->whereIn('account_id', $managed)
            ->whereHas('role', fn ($query) => $query->where('name', 'owner'))
            ->pluck('account_id');

        return $managed->diff($ownedDirectly)->push($membership->account_id)->values();
    }
}
