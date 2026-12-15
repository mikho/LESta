<?php

namespace App\Services\Dns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Reads a TXT record through a public resolver (DNS over HTTPS, the JSON form), never the host's
 * own. The panel may run beside a name server that answers for tenant zones, and a proof of
 * control read from there would prove only that the tenant added a zone here.
 */
class PublicTxtLookup
{
    /**
     * @return list<string>|null The record's values, or null when the resolver gave no usable answer.
     */
    public function values(string $name): ?array
    {
        try {
            $response = Http::timeout(5)
                ->withHeaders(['Accept' => 'application/dns-json'])
                ->get((string) config('provisioning.domain_verification.resolver'), ['name' => $name, 'type' => 'TXT']);
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful() || ! is_array($response->json())) {
            return null;
        }

        $values = [];

        foreach ((array) $response->json('Answer', []) as $answer) {
            if (! is_array($answer) || (int) ($answer['type'] ?? 0) !== 16 || ! is_string($answer['data'] ?? null)) {
                continue;
            }

            // A TXT value arrives as one or more quoted strings; they are one value, joined.
            $values[] = preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $answer['data'], $parts) > 0
                ? stripcslashes(implode('', $parts[1]))
                : $answer['data'];
        }

        return $values;
    }
}
