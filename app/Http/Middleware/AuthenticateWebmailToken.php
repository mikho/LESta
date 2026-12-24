<?php

namespace App\Http\Middleware;

use App\Models\WebmailAccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the one-time token, sent as a bearer token in the Authorization header (never in the URL, where it would land in access logs), against webmail_access_tokens.token_hash
 * and stores the resolved MailAccount on the request's attribute bag for
 * WebmailCredentialController to read. Mirrors AuthenticateAdminerToken exactly: 404 (never 401)
 * on any failure, since the token rides a public-shaped URL
 * (https://{mail_hostname}/, which the browser POSTs the token to), and the token is marked used by a single
 * conditional UPDATE whose affected-row count decides the one winner of a concurrent redemption.
 *
 * @param  Closure(Request): (Response)  $next
 */
class AuthenticateWebmailToken
{
    /** Tokens that match nothing one address may present per minute before it is refused outright. */
    private const int MAX_FAILURES_PER_MINUTE = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();

        $tokenHash = hash('sha256', $token);

        $record = $token === '' ? null : WebmailAccessToken::query()
            ->where('token_hash', $tokenHash)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        if ($record === null) {
            $this->refuse($request);
        }

        $affected = DB::table('webmail_access_tokens')
            ->where('id', $record->id)
            ->whereNull('used_at')
            ->update(['used_at' => now(), 'updated_at' => now()]);

        if ($affected === 0) {
            // Lost the race to a concurrent redemption of the exact same token.
            abort(404);
        }

        $mailAccount = $record->mailAccount()->with('mailDomain')->first();

        if ($mailAccount === null) {
            abort(404);
        }

        $request->attributes->set('mailAccount', $mailAccount);

        return $next($request);
    }

    /**
     * Counts a token that matches nothing against the calling address and answers 404, or 429 once
     * the address has failed too often. Only failures are counted: every redemption from a node
     * comes from the node's own address, so a limit on all of them let anyone who reached the node
     * use up the budget its tenants' valid tokens share (scan F6).
     */
    private function refuse(Request $request): never
    {
        $failureKey = 'webmail-token-failures:'.$request->ip();

        if (RateLimiter::tooManyAttempts($failureKey, self::MAX_FAILURES_PER_MINUTE)) {
            abort(429);
        }

        RateLimiter::hit($failureKey, 60);

        abort(404);
    }
}
