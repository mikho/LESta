<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/**
 * "Remember me" is not honoured for platform users (App\Http\Middleware\EnforcesStaffSignIn),
 * however they sign in: the guard has queued the remember cookie before this event, so it is
 * taken off the response here. Covers the passkey sign-in, which reads "remember" itself.
 */
class ForgetStaffRememberCookie
{
    public function handle(Login $event): void
    {
        if (! $event->remember || ! $event->user instanceof User || ! $event->user->isPlatformUser()) {
            return;
        }

        $guard = Auth::guard($event->guard);

        if ($guard instanceof SessionGuard) {
            Cookie::unqueue($guard->getRecallerName());
        }
    }
}
