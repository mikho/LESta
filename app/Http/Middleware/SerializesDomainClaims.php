<?php

namespace App\Http\Middleware;

use App\Models\WebDomain;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * One request at a time per family of names through the routes that claim a domain name.
 * App\Rules\UnclaimedDomainName reads four tables and the insert comes later, so two accounts
 * asking for related names (the same name, or one under the other) at the same moment would both
 * pass. Holding a lock from validation to commit closes that.
 *
 * Two names can only be related when they end in the same two labels, so the lock is taken on
 * those (shop.example.com and example.com both lock "example.com"), not on one key for the whole
 * platform: a request with many long names then only ever delays requests for the same names.
 */
class SerializesDomainClaims
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<Lock> $held */
        $held = [];

        try {
            foreach ($this->lockKeys($request) as $key) {
                $lock = Cache::lock('domain-name-claims:'.$key, 30);
                $lock->block(10);
                $held[] = $lock;
            }
        } catch (LockTimeoutException) {
            $this->release($held);

            abort(503, __('The server is busy. Try again in a moment.'));
        }

        try {
            return $next($request);
        } finally {
            $this->release($held);
        }
    }

    /**
     * The last two labels of every name the request asks for, sorted so that two requests always
     * take shared keys in the same order and cannot wait for each other.
     *
     * @return list<string>
     */
    private function lockKeys(Request $request): array
    {
        $aliases = $request->input('aliases', []);
        $names = [$request->input('domain'), ...(is_array($aliases) ? $aliases : [])];
        $keys = [];

        foreach ($names as $name) {
            if (! is_string($name) || trim($name) === '') {
                continue;
            }

            $labels = explode('.', trim(WebDomain::normalizeDomain($name), '.'));
            $keys[implode('.', array_slice($labels, -2))] = true;
        }

        $keys = array_keys($keys);
        sort($keys, SORT_STRING);

        return array_map(strval(...), $keys);
    }

    /**
     * @param  list<Lock>  $locks
     */
    private function release(array $locks): void
    {
        foreach (array_reverse($locks) as $lock) {
            $lock->release();
        }
    }
}
