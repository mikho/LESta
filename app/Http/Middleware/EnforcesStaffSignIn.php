<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two rules for platform users (the provider's staff), whose login reaches every customer:
 * two-factor authentication is mandatory once their grace period is over (until it is on, every
 * page leads to the security settings), and "remember me" is not honoured for them. The first
 * rule also holds for node admin grant holders, who can stop services and open SSH on a node.
 */
class EnforcesStaffSignIn
{
    /** Routes a platform user without two-factor authentication still reaches, to turn it on. */
    private const array SETUP_ROUTES = ['security.edit', 'password.confirm', 'password.confirm.store', 'user-password.update', 'logout', 'profile.edit'];

    public function handle(Request $request, Closure $next): Response
    {
        $route = (string) $request->route()?->getName();

        if ($route === 'login.store' && $request->boolean('remember')
            && User::query()->where('email', (string) $request->input(Fortify::username()))->first()?->isPlatformUser()) {
            $request->merge(['remember' => false]);
        }

        $user = $request->user();

        if ($user === null || ! self::mustSetUp($user) || $user->two_factor_grace_until?->isFuture()
            || ($request->hasSession() && $request->session()->has('impersonator_id'))
            || in_array($route, self::SETUP_ROUTES, true) || str_starts_with($route, 'two-factor.') || str_starts_with($route, 'passkey.')) {
            return $next($request);
        }

        abort_if($request->expectsJson() && ! $request->header('X-Inertia'), 403, __('Turn on two-factor authentication first.'));

        Inertia::flash('toast', ['type' => 'error', 'message' => __('Administrators must use two-factor authentication. Turn it on to continue.')]);

        return to_route('security.edit');
    }

    /**
     * Whether $user is a platform user or a node admin grant holder who has not turned
     * two-factor authentication on.
     */
    public static function mustSetUp(User $user): bool
    {
        return Features::canManageTwoFactorAuthentication()
            && ! $user->hasEnabledTwoFactorAuthentication()
            && ($user->isPlatformUser() || $user->nodeAdminGrants()->exists());
    }
}
