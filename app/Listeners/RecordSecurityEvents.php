<?php

namespace App\Listeners;

use App\Models\User;
use App\Support\SecurityLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

/**
 * Writes the framework's sign-in and second-factor events to the audit log (each method is found
 * by its event type). A failed sign-in or a lockout for an address no login has is not recorded:
 * an audit event is about a user, and there is none.
 */
class RecordSecurityEvents
{
    public function handleLogin(Login $event): void
    {
        // Signing in as a customer is recorded by the impersonation itself.
        if ($event->user instanceof User && ! session()->has('impersonator_id')) {
            SecurityLog::record($event->user, 'auth.login');
        }
    }

    public function handleFailed(Failed $event): void
    {
        if ($event->user instanceof User) {
            SecurityLog::record($event->user, 'auth.login_failed');
        }
    }

    public function handleLockout(Lockout $event): void
    {
        $user = User::query()->where('email', (string) $event->request->input(Fortify::username()))->first();

        if ($user !== null) {
            SecurityLog::record($user, 'auth.lockout');
        }
    }

    public function handleLogout(Logout $event): void
    {
        if ($event->user instanceof User && ! session()->has('impersonator_id')) {
            SecurityLog::record($event->user, 'auth.logout');
        }
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        if ($event->user instanceof User) {
            SecurityLog::record($event->user, 'auth.password_reset', null, __('Your password was reset from a "forgot password" link.'));
        }
    }

    public function handleTwoFactorConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        SecurityLog::record($event->user, 'auth.two_factor_enabled', null, __('Two-factor authentication was turned on.'));
    }

    public function handleTwoFactorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        SecurityLog::record($event->user, 'auth.two_factor_disabled', null, __('Two-factor authentication was turned off.'));
    }

    public function handleTwoFactorFailed(TwoFactorAuthenticationFailed $event): void
    {
        SecurityLog::record($event->user, 'auth.two_factor_failed');
    }

    public function handleRecoveryCodesGenerated(RecoveryCodesGenerated $event): void
    {
        SecurityLog::record($event->user, 'auth.recovery_codes_generated');
    }

    public function handleRecoveryCodeReplaced(RecoveryCodeReplaced $event): void
    {
        if ($event->user instanceof User) {
            SecurityLog::record($event->user, 'auth.recovery_code_used', null, __('A two-factor recovery code was used to sign in.'));
        }
    }

    public function handlePasskeyRegistered(PasskeyRegistered $event): void
    {
        if ($event->user instanceof User) {
            SecurityLog::record($event->user, 'auth.passkey_added', ['name' => $event->passkey->name], __('A passkey was added: :name.', ['name' => $event->passkey->name]));
        }
    }

    public function handlePasskeyDeleted(PasskeyDeleted $event): void
    {
        if ($event->user instanceof User) {
            SecurityLog::record($event->user, 'auth.passkey_removed', ['name' => $event->passkey->name], __('A passkey was removed: :name.', ['name' => $event->passkey->name]));
        }
    }
}
