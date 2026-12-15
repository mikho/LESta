<?php

namespace App\Http\Controllers\Memberships;

use App\Actions\Memberships\AcceptInvitation;
use App\Actions\Memberships\RevokeInvitation;
use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountInvitation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The page an invitation's mailed link opens, for a guest or a signed-in user, and what an
 * account's owner does with an invitation they sent.
 */
class InvitationController extends Controller
{
    use PasswordValidationRules;

    /**
     * Show the invitation and how this visitor can accept it: signed in as the invited address,
     * after signing in, or by setting a password when the address has no user yet.
     */
    public function show(Request $request, string $token): Response
    {
        $invitation = $this->find($token);

        if ($invitation === null) {
            return Inertia::render('auth/invitation', ['token' => $token, 'state' => 'invalid', 'invitation' => null, 'passwordRules' => '']);
        }

        $user = $request->user();

        $state = match (true) {
            $user !== null && strcasecmp($user->email, $invitation->email) === 0 => 'accept',
            $user !== null => 'wrong_user',
            User::query()->where('email', $invitation->email)->exists() => 'sign_in',
            default => 'register',
        };

        if ($state === 'sign_in') {
            // After signing in, the visitor lands here again.
            redirect()->setIntendedUrl(route('invitations.show', $token));
        }

        return Inertia::render('auth/invitation', [
            'token' => $token,
            'state' => $state,
            'invitation' => [
                'account_name' => $invitation->account->name,
                'role_name' => $invitation->role->name,
                'inviter_name' => $invitation->inviter?->name,
                'name' => $invitation->name,
                'email' => $invitation->email,
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    /**
     * Accept the invitation: as the signed-in user, or as a new user with the name and password
     * given when the invited address has none.
     */
    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->find($token) ?? throw new NotFoundHttpException;
        $user = $request->user();

        if ($user !== null) {
            app(AcceptInvitation::class)->handle($invitation, $user);
        } elseif (User::query()->where('email', $invitation->email)->exists()) {
            return redirect()->guest(route('login'));
        } else {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'password' => $this->passwordRules(),
            ]);

            Auth::login(app(AcceptInvitation::class)->handleAsNewUser($invitation, $data['name'], $data['password']));
            $request->session()->regenerate();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('You are now a member of :account.', ['account' => $invitation->account->name])]);

        return to_route('dashboard');
    }

    /**
     * Withdraw an invitation that has not been accepted.
     */
    public function destroy(Request $request, Account $account, AccountInvitation $invitation): RedirectResponse
    {
        if ($invitation->account_id !== $account->id) {
            throw new NotFoundHttpException;
        }

        app(RevokeInvitation::class)->handle($request->user(), $invitation);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation withdrawn.')]);

        return to_route('accounts.show', $account);
    }

    private function find(string $token): ?AccountInvitation
    {
        return AccountInvitation::query()
            ->open()
            ->where('token_hash', AccountInvitation::hashToken($token))
            ->with(['account', 'role', 'inviter'])
            ->first();
    }
}
