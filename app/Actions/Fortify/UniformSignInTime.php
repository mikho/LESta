<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Timebox;
use Laravel\Fortify\Fortify;

/**
 * The first step of the sign-in pipeline. Fortify stops before the password hash when no user
 * has the address, so an unknown address was answered sooner than a wrong password. For an
 * unknown address this step does the same hashing work (and logs the client at warning), and a
 * sign-in that fails never answers before MINIMUM_MICROSECONDS.
 */
class UniformSignInTime
{
    public const int MINIMUM_MICROSECONDS = 300_000;

    public function handle(Request $request, Closure $next): mixed
    {
        return app(Timebox::class)->call(function (Timebox $timebox) use ($request, $next): mixed {
            $email = (string) $request->input(Fortify::username());

            if (! User::query()->where('email', $email)->exists()) {
                Hash::make((string) $request->input('password'));

                Log::warning('A sign-in named an address no user has.', ['ip' => $request->ip()]);
            }

            // The routing pipeline turns a failed sign-in into a response before it reaches here,
            // so success is read from the guard and the two-factor challenge's session key.
            $response = $next($request);

            if (Auth::guard(config('fortify.guard'))->check() || $request->session()->has('login.id')) {
                $timebox->returnEarly();
            }

            return $response;
        }, self::MINIMUM_MICROSECONDS);
    }
}
