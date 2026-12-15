<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * One request at a time through the routes that claim a domain name. App\Rules\UnclaimedDomainName
 * reads four tables and the insert comes later, so two accounts asking for the same name in two
 * tables at the same moment would both pass. Holding one lock from validation to commit closes
 * that; such requests are rare, so they can wait for each other.
 */
class SerializesDomainClaims
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $lock = Cache::lock('domain-name-claims', 30);

        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            abort(503, __('The server is busy. Try again in a moment.'));
        }

        try {
            return $next($request);
        } finally {
            $lock->release();
        }
    }
}
