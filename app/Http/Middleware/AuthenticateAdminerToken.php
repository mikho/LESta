<?php

namespace App\Http\Middleware;

use App\Models\AdminerAccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the one-time token, sent as a bearer token in the Authorization header (never in the URL, where it would land in access logs), against
 * adminer_access_tokens.token_hash and stores the resolved TenantDatabase on the request's
 * attribute bag for AdminerCredentialController to read -- the same "resolve a credential, attach
 * the model, let the controller read it" shape AuthenticateNodeCredential already uses.
 *
 * Deliberately returns 404, not 401, on any failure (unknown token, expired, already used):
 * unlike AuthenticateNodeCredential's bearer token (a real credential presented by a trusted,
 * already-enrolled node), this token rides a public-shaped URL
 * (https://{node}/__lesta-adminer__, which the browser POSTs the token to) a scanner could hit blind. A 401 would confirm
 * "a token-shaped value was expected here"; 404 reveals nothing about why the request failed.
 *
 * Marks the token used atomically inside the same request via a single conditional UPDATE
 * (token_hash match AND used_at IS NULL), checking the affected-row count: two near-simultaneous
 * redemptions of the same token can only ever have one winner, closing the double-redemption
 * race without a separate lockForUpdate() transaction.
 *
 * @param  Closure(Request): (Response)  $next
 */
class AuthenticateAdminerToken
{
    /** Tokens that match nothing one address may present per minute before it is refused outright. */
    private const int MAX_FAILURES_PER_MINUTE = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();

        $tokenHash = hash('sha256', $token);

        $record = $token === '' ? null : AdminerAccessToken::query()
            ->where('token_hash', $tokenHash)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        if ($record === null) {
            $this->refuse($request);
        }

        $affected = DB::table('adminer_access_tokens')
            ->where('id', $record->id)
            ->whereNull('used_at')
            ->update(['used_at' => now(), 'updated_at' => now()]);

        if ($affected === 0) {
            // Lost the race to a concurrent redemption of the exact same token.
            abort(404);
        }

        $tenantDatabase = $record->tenantDatabase()->first();

        if ($tenantDatabase === null) {
            abort(404);
        }

        $request->attributes->set('tenantDatabase', $tenantDatabase);

        return $next($request);
    }

    /**
     * Counts a token that matches nothing against the calling address and answers 404, or 429 once
     * the address has failed too often. Only failures are counted: every redemption from a node
     * comes from the node's own address, so a limit on all of them let anyone who reached the node
     * use up the budget its tenants' valid tokens share (scan F5).
     */
    private function refuse(Request $request): never
    {
        $failureKey = 'adminer-token-failures:'.$request->ip();

        if (RateLimiter::tooManyAttempts($failureKey, self::MAX_FAILURES_PER_MINUTE)) {
            abort(429);
        }

        RateLimiter::hit($failureKey, 60);

        abort(404);
    }
}
