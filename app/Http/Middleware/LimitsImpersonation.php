<?php

namespace App\Http\Middleware;

use App\Actions\Support\StopImpersonation;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * An admin signed in as a customer (StartImpersonation) can help with the customer's hosting, not
 * take over the customer's sign-in: everything that changes how the account signs in or reaches
 * the panel from outside (email, password, two-factor, passkeys, API tokens, webhooks, deleting
 * the profile, inviting members, webmail, Adminer, backup downloads, the data export, the SFTP key) is refused,
 * and the impersonation ends on its own after lifetimes.impersonation_minutes.
 */
class LimitsImpersonation
{
    private const array REFUSED_ROUTES = [
        'profile.update', 'profile.email.confirm', 'profile.destroy', 'security.edit', 'user-password.update', 'sessions.destroy-others',
        'password.confirm', 'password.confirm.store',
        'two-factor.enable', 'two-factor.disable', 'two-factor.confirm', 'two-factor.qr-code',
        'two-factor.secret-key', 'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes',
        'passkey.store', 'passkey.registration-options', 'passkey.destroy', 'passkey.confirm', 'passkey.confirm-options',
        'api-tokens.index', 'api-tokens.store', 'api-tokens.destroy',
        'webhooks.index', 'webhooks.store', 'webhooks.test', 'webhooks.destroy',
        // Who belongs to the account, and what leaves it: the customer's mail, databases, backups
        // and personal data are not the administrator's to open or take away.
        'accounts.memberships.store', 'accounts.invitations.destroy',
        'mail.accounts.open-webmail', 'tenant-databases.open-adminer',
        'account-backups.prepare-download', 'account-backups.download', 'profile.export',
        // A login key of the administrator's own choosing on the customer's files.
        'domains.update-ssh-key',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $request->session()->has('impersonator_id')) {
            return $next($request);
        }

        $startedAt = $request->session()->get('impersonation_started_at');

        if (! is_int($startedAt) || now()->getTimestamp() - $startedAt > config('lifetimes.impersonation_minutes') * 60) {
            app(StopImpersonation::class)->handle($request);

            Inertia::flash('toast', ['type' => 'info', 'message' => __('Signing in as the customer ended after :minutes minutes.', ['minutes' => config('lifetimes.impersonation_minutes')])]);

            return to_route('accounts.index');
        }

        // Logging out ends the impersonation first: it is recorded, and what is then logged out is
        // the administrator's own sign-in, not the customer's remembered devices.
        if ($request->route()?->getName() === 'logout') {
            app(StopImpersonation::class)->handle($request);

            return $next($request);
        }

        abort_if(
            in_array((string) $request->route()?->getName(), self::REFUSED_ROUTES, true),
            403,
            __('This is not available while you are signed in as a customer.'),
        );

        return $next($request);
    }
}
