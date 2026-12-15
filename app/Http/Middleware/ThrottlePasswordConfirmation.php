<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify's password confirmation has no limit of its own: a session left open could guess the
 * password there. Six tries a minute for each user.
 */
class ThrottlePasswordConfirmation
{
    private const int PER_MINUTE = 6;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->route()?->getName() !== 'password.confirm.store' || $request->user() === null) {
            return $next($request);
        }

        $key = 'password-confirm:'.$request->user()->id;

        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            throw new ThrottleRequestsException(__('Too many attempts. Wait a minute and try again.'));
        }

        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
