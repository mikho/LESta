<?php

namespace App\Http\Controllers\Settings;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use App\Support\Base64Url;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request, OperationSigner $signer): Response
    {
        $signerPasskeys = $this->signerPasskeys($request->user(), $signer);

        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $request->user()
                    ->passkeys()
                    ->select(['id', 'name', 'credential_id', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'on_signer' => $signerPasskeys === null ? null : in_array(bin2hex((string) Base64Url::decode($passkey->credential_id)), $signerPasskeys, true),
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'canManageSignerPasskeys' => Features::canManagePasskeys() && $request->user()->isProviderAdmin(),
            'signerReachable' => $signerPasskeys !== null,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'sessions' => $this->sessions($request),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/security', $props);
    }

    /**
     * The hex credential IDs the operation signer accepts, for a provider admin; null for anyone
     * else, or when the signer is not reachable.
     *
     * @return list<string>|null
     */
    private function signerPasskeys(User $user, OperationSigner $signer): ?array
    {
        if (! Features::canManagePasskeys() || ! $user->isProviderAdmin()) {
            return null;
        }

        try {
            return array_column($signer->passkeys(), 'credential_id');
        } catch (OperationSignerUnavailableException) {
            return null;
        }
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $request->user()->update([
            'password' => $request->password,
        ]);

        Auth::logoutOtherDevices($request->password);

        // A reset link asked for before the change no longer works, and neither does an API
        // token: whoever knew the old password may have made one.
        PasswordBroker::deleteToken($request->user());
        $request->user()->apiTokens()->delete();

        SecurityLog::record($request->user(), 'auth.password_changed', null, __('Your password was changed.'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }

    /**
     * Sign out every other session of the user: their rows go, and the "remember me" cookies
     * stop working (this browser's included, its session stays).
     */
    public function destroyOtherSessions(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        $user->forceFill(['remember_token' => Str::random(60)])->save();

        SecurityLog::record($user, 'auth.other_sessions_signed_out');

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Signed out everywhere else.')]);

        return back();
    }

    /**
     * Where the user is signed in, newest first; empty when sessions are not kept in the database.
     *
     * @return array<int, array{current: bool, ip_address: string|null, user_agent: string|null, last_active_at: string}>
     */
    private function sessions(Request $request): array
    {
        if (config('session.driver') !== 'database') {
            return [];
        }

        return DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_activity')
            ->limit(50)
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn (object $session): array => [
                'current' => $session->id === $request->session()->getId(),
                'ip_address' => $session->ip_address === null ? null : (string) $session->ip_address,
                'user_agent' => $session->user_agent === null ? null : mb_substr((string) $session->user_agent, 0, 200),
                'last_active_at' => Carbon::createFromTimestamp((int) $session->last_activity)->toIso8601String(),
            ])
            ->all();
    }
}
