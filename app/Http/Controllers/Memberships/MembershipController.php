<?php

namespace App\Http\Controllers\Memberships;

use App\Actions\Memberships\InviteMember;
use App\Actions\Memberships\RemoveMember;
use App\Http\Controllers\Controller;
use App\Http\Requests\Memberships\StoreMembershipRequest;
use App\Models\Account;
use App\Models\AccountInvitation;
use App\Models\Membership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class MembershipController extends Controller
{
    /**
     * Invite an address to the given account. It becomes a member when the invited person
     * accepts the mailed link.
     */
    public function store(StoreMembershipRequest $request, Account $account): RedirectResponse
    {
        app(InviteMember::class)->handle(
            $request->user(),
            $account,
            $request->validated('name'),
            $request->validated('email'),
            $request->validated('role'),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation sent. It is valid for :days days.', ['days' => AccountInvitation::EXPIRE_DAYS])]);

        return to_route('accounts.show', $account);
    }

    /**
     * Remove the given membership from its account.
     */
    public function destroy(Request $request, Account $account, Membership $membership): RedirectResponse
    {
        // The account in the address is the one BlocksSuspendedAccountWrites checks: it must be the
        // membership's own, or a suspended account's members could be removed through another.
        if ($membership->account_id !== $account->id) {
            throw new NotFoundHttpException;
        }

        app(RemoveMember::class)->handle($request->user(), $membership);

        // Someone who left has no way back into the account's page.
        if ($membership->user_id === $request->user()->id) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('You left :account.', ['account' => $account->name])]);

            return to_route('dashboard');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member removed.')]);

        return to_route('accounts.show', $account);
    }
}
