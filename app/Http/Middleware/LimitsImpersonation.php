<?php

namespace App\Http\Middleware;

use App\Actions\Support\StopImpersonation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * An admin signed in as a customer (StartImpersonation) can help with the customer's hosting, not
 * take over the customer's sign-in or carry off its data. Only the routes in ALLOWED_ROUTES are
 * open, and REFUSED_ROUTES is taken out of them: everything that changes how the account signs in
 * or reaches the panel from outside (email, password, two-factor, passkeys, API tokens, webhooks,
 * deleting the profile, members), and everything that hands over the customer's mail, databases,
 * files or backups (passwords, forwarding, webmail, Adminer, the file manager, backup downloads,
 * copies and storage, the data export, the SFTP key). A route on neither list is refused, so a new
 * route is closed until someone decides (audit A-06, 2026-12-17: a deny list had missed nine). The
 * impersonation ends on its own after lifetimes.impersonation_minutes, and at once when the
 * administrator's password, other sessions or permission change (StopImpersonation::stillAllowed).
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
        // A new password shown to the administrator, or mail sent elsewhere (audit A-06).
        'mail.accounts.rotate-password', 'mail.accounts.update',
        'tenant-databases.rotate-password', 'tenant-databases.users.store', 'tenant-databases.users.rotate-password',
        // The site's file contents, and backups sent to storage the administrator chooses.
        'domains.files.*', 'domains.logs.download', 'account-backups.destination', 'account-backups.destination.destroy',
        'account-backups.copy', 'account-backups.import.*',
        'accounts.memberships.destroy', 'operations.confirmation.*',
    ];

    /**
     * The customer's hosting, which support may look at and change on the customer's behalf.
     */
    private const array ALLOWED_ROUTES = [
        'home', 'dashboard', 'appearance.edit', 'profile.edit', 'docs.*', 'legal.*', 'tools.index',
        'usage.index', 'audit-log.index', 'well-known.passkeys', 'logout', 'impersonation.destroy',
        'accounts.mine', 'accounts.show', 'accounts.update',
        'domains.*', 'dns.*', 'mail.*', 'tenant-databases.*', 'cron-jobs.*', 'ip-rules.*',
        'account-backups.index', 'account-backups.store', 'account-backups.schedule',
        'account-backups.restore', 'account-backups.destroy',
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

        if (! app(StopImpersonation::class)->stillAllowed($request)) {
            app(StopImpersonation::class)->handle($request);

            Inertia::flash('toast', ['type' => 'info', 'message' => __('Signing in as the customer ended: your sign-in or your permission changed.')]);

            return to_route('accounts.index');
        }

        // Logging out ends the impersonation first: it is recorded, and what is then logged out is
        // the administrator's own sign-in, not the customer's remembered devices.
        if ($request->route()?->getName() === 'logout') {
            app(StopImpersonation::class)->handle($request);

            return $next($request);
        }

        abort_unless(
            self::allows($request->route()?->getName(), $request->isMethodSafe()),
            403,
            __('This is not available while you are signed in as a customer.'),
        );

        return $next($request);
    }

    /**
     * Whether a route is open while signed in as a customer. A route without a name is open only
     * to a safe method (the settings redirect, development tools).
     */
    public static function allows(?string $routeName, bool $safeMethod = true): bool
    {
        if ($routeName === null || $routeName === '') {
            return $safeMethod;
        }

        return ! Str::is(self::REFUSED_ROUTES, $routeName) && Str::is(self::ALLOWED_ROUTES, $routeName);
    }
}
