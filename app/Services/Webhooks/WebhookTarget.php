<?php

namespace App\Services\Webhooks;

/**
 * Where a webhook may be sent: HTTPS to a host whose every address is public. Checked when the
 * webhook is saved and again at every send (DNS can change in between), and the send is then
 * pinned to the address that was checked, so the panel cannot be used to reach its own network.
 */
class WebhookTarget
{
    /** IPv4 ranges PHP's FILTER_FLAG_NO_PRIV_RANGE and NO_RES_RANGE let through. */
    private const array EXTRA_BLOCKED_V4 = [
        '100.64.0.0/10',  // carrier-grade NAT
        '192.0.0.0/24',   // IETF protocol assignments
        '198.18.0.0/15',  // benchmarking
        '224.0.0.0/4',    // multicast
    ];

    /**
     * IPv6 ranges that carry an IPv4 address inside, so a private IPv4 address can hide in them,
     * and the ranges the filter flags do not cover.
     */
    private const array BLOCKED_V6 = [
        '64:ff9b::/96',   // NAT64
        '64:ff9b:1::/48', // NAT64, local use
        '2002::/16',      // 6to4
        '2001:db8::/32',  // documentation
        'ff00::/8',       // multicast
        '::/96',          // IPv4-compatible (deprecated)
        '::ffff:0:0:0/96', // IPv4-translated (SIIT)
    ];

    /**
     * A host name of letters, digits and hyphens only, with no trailing dot. libcurl
     * percent-decodes a host and converts a non-ASCII one to punycode, so for any other spelling
     * the name it looks up would not be the name checked here and pinned, and it would resolve
     * it a second time.
     */
    private const string PLAIN_HOST_NAME = '/^(?=.{1,253}\z)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/i';

    /**
     * Null when $url may be used, otherwise why not.
     */
    public function problem(string $url, bool $anyPort = false): ?string
    {
        return $this->check($url, $anyPort)['problem'];
    }

    /**
     * Resolves $url's host once and checks every address. The send must be pinned to the address
     * returned here, never to a second lookup: that one could answer differently (DNS rebinding).
     *
     * Only port 443 is accepted unless $anyPort is set (a storage service may listen elsewhere; a
     * webhook that could name any port would be a port scanner).
     *
     * @return array{address: string|null, problem: string|null} an address to pin, or why there is none
     */
    public function check(string $url, bool $anyPort = false): array
    {
        $parts = parse_url($url);

        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            return ['address' => null, 'problem' => __('The address must start with https:// and name a host.')];
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['address' => null, 'problem' => __('The address may not contain a user name or password.')];
        }

        if (! $anyPort && ($parts['port'] ?? 443) !== 443) {
            return ['address' => null, 'problem' => __('The address must use port 443.')];
        }

        if (! $this->isPlainHost($parts['host'])) {
            return ['address' => null, 'problem' => __('The host must be an IP address or a plain host name of letters, digits, hyphens and dots (write an international name in its xn-- form).')];
        }

        $addresses = $this->addresses($parts['host']);

        if ($addresses === []) {
            return ['address' => null, 'problem' => __('The host :host could not be found.', ['host' => $parts['host']])];
        }

        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                return ['address' => null, 'problem' => __('The host :host has a private or reserved address; webhooks go to public addresses only.', ['host' => $parts['host']])];
            }
        }

        return ['address' => $addresses[0], 'problem' => null];
    }

    /**
     * The host's addresses: the address itself for an IP literal, otherwise its A and AAAA records.
     *
     * @return list<string>
     */
    public function addresses(string $host): array
    {
        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }

    /**
     * Whether $host is an IP literal or a plain host name, the only forms libcurl looks up exactly
     * as written.
     */
    private function isPlainHost(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false || preg_match(self::PLAIN_HOST_NAME, $host) === 1;
    }

    public function isPublic(string $address): bool
    {
        // An IPv4 address written as IPv6 (::ffff:10.0.0.1, or ::ffff:a00:1 as DNS returns it) is
        // judged as the IPv4 address, whatever its spelling.
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = (string) inet_pton($address);

            if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
                $address = (string) inet_ntop(substr($packed, 12));
            }
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            foreach (self::EXTRA_BLOCKED_V4 as $range) {
                [$network, $bits] = explode('/', $range);
                $mask = -1 << (32 - (int) $bits);

                if ((ip2long($address) & $mask) === (ip2long($network) & $mask)) {
                    return false;
                }
            }

            return true;
        }

        $packed = (string) inet_pton($address);

        foreach (self::BLOCKED_V6 as $range) {
            [$network, $bits] = explode('/', $range);
            $bytes = intdiv((int) $bits, 8);

            // Every range above ends on a whole byte.
            if (strncmp($packed, (string) inet_pton($network), $bytes) === 0) {
                return false;
            }
        }

        return true;
    }
}
