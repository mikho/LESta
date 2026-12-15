<?php

namespace App\Actions\Memberships;

use App\Models\AccountInvitation;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Turns an invitation into a membership, once, for the user whose address it was mailed to.
 */
class AcceptInvitation
{
    public function handle(AccountInvitation $invitation, User $user): Membership
    {
        if (strcasecmp($invitation->email, $user->email) !== 0) {
            throw new AuthorizationException('This invitation is for another address.');
        }

        if ($user->isPlatformUser()) {
            throw ValidationException::withMessages([
                'invitation' => __('A platform administrator cannot be a member of a hosting account.'),
            ]);
        }

        return DB::transaction(function () use ($invitation, $user): Membership {
            // Locked, so two clicks on the same link make one membership.
            $invitation = AccountInvitation::query()->whereKey($invitation->id)->lockForUpdate()->first();

            if ($invitation === null || $invitation->accepted_at !== null || $invitation->expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation is no longer valid. Ask for a new one.'),
                ]);
            }

            $membership = Membership::query()->firstOrCreate(
                ['user_id' => $user->id, 'account_id' => $invitation->account_id],
                ['role_id' => $invitation->role_id],
            );

            $invitation->update(['accepted_at' => now()]);

            AuditEvent::record($membership, 'membership.accepted', $user, null, ['user_id' => $user->id, 'email' => $user->email, 'role' => $membership->role->name, 'invited_by' => $invitation->invited_by]);

            return $membership;
        });
    }

    /**
     * Accept as the invited address's first user: holding the mailed link is the proof that the
     * address is theirs, so the new user's address is confirmed from the start.
     */
    public function handleAsNewUser(AccountInvitation $invitation, string $name, string $password): User
    {
        return DB::transaction(function () use ($invitation, $name, $password): User {
            $user = User::create([
                'name' => $name,
                'email' => $invitation->email,
                'password' => Hash::make($password),
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $this->handle($invitation, $user);

            return $user;
        });
    }
}
