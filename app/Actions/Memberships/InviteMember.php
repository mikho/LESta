<?php

namespace App\Actions\Memberships;

use App\Enums\RoleScope;
use App\Models\Account;
use App\Models\AccountInvitation;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AccountInvitationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Invites an address to an account: an AccountInvitation and a mail with its link. Nobody becomes
 * a member here and no user is created; that happens when the invited person accepts
 * (AcceptInvitation). The answer is the same whether or not the address has a user, is a platform
 * administrator's or is unconfirmed, so inviting tells nothing about who has a login here.
 */
class InviteMember
{
    public function handle(User $actor, Account $account, string $name, string $email, string $roleName): AccountInvitation
    {
        Gate::forUser($actor)->authorize('create', [Membership::class, $account]);

        if ($account->is_platform) {
            throw ValidationException::withMessages([
                'account' => 'The platform account has no members.',
            ]);
        }

        if (! in_array($roleName, ['owner', 'member'], true)) {
            throw ValidationException::withMessages([
                'role' => 'Not a recognized account role.',
            ]);
        }

        // The inviter sees the member list already, so this one answer reveals nothing new.
        if (Membership::query()->where('account_id', $account->id)->whereHas('user', fn ($query) => $query->where('email', $email))->exists()) {
            throw ValidationException::withMessages([
                'email' => 'This user is already a member of this account.',
            ]);
        }

        $token = Str::random(64);

        $invitation = DB::transaction(function () use ($actor, $account, $name, $email, $roleName, $token): AccountInvitation {
            // Inviting the same address again replaces the earlier link.
            AccountInvitation::query()->where('account_id', $account->id)->where('email', $email)->whereNull('accepted_at')->delete();

            $invitation = AccountInvitation::create([
                'account_id' => $account->id,
                'role_id' => Role::query()->firstOrCreate(['name' => $roleName], ['scope' => RoleScope::Account])->id,
                'invited_by' => $actor->id,
                'name' => $name,
                'email' => $email,
                'token_hash' => AccountInvitation::hashToken($token),
                'expires_at' => now()->addDays(AccountInvitation::EXPIRE_DAYS),
            ]);

            AuditEvent::record($invitation, 'membership.invited', $actor, null, ['email' => $email, 'role' => $roleName]);

            return $invitation;
        });

        Notification::route('mail', $email)->notify(new AccountInvitationNotification($invitation, $token));

        return $invitation;
    }
}
