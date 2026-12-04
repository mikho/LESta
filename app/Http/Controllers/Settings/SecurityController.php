<?php

namespace App\Http\Controllers\Settings;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use App\Support\Base64Url;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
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

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }
}
