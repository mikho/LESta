<?php

namespace App\Rules;

use App\Models\Account;
use App\Models\DnsZone;
use App\Models\Node;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A DNS zone a customer may hold: not the platform's own names (the panel's host, the name
 * servers every zone is published on, and every node's host name and mail host name), nothing
 * under one of them, and nothing above one. The platform's name servers answer for every zone,
 * so a customer's zone for, or above, such a name would answer in its place: the panel's sign-in,
 * a node's IMAP and SMTP, or the name servers themselves.
 */
class UnreservedZoneName implements ValidationRule
{
    /**
     * @param  Account|null  $account  The account the zone is for. The platform's own account
     *                                 holds these names by design and is not checked.
     */
    public function __construct(private ?Account $account) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $this->account === null || $this->account->is_platform) {
            return;
        }

        $zone = DnsZone::normalizeDomain($value);

        foreach ($this->platformNames() as $name) {
            if ($zone === $name || str_ends_with($zone, '.'.$name) || str_ends_with($name, '.'.$zone)) {
                $fail(__(':value is, lies under, or holds a server name of this platform and cannot be a zone.', ['value' => $zone]));

                return;
            }
        }
    }

    /**
     * @return list<string>
     */
    private function platformNames(): array
    {
        $names = [
            (string) parse_url((string) config('app.url'), PHP_URL_HOST),
            ...(array) config('provisioning.dns_nameservers'),
            ...Node::query()->pluck('hostname')->all(),
            ...Node::query()->whereNotNull('mail_hostname')->pluck('mail_hostname')->all(),
        ];

        return array_values(array_unique(array_filter(array_map(
            fn (mixed $name): string => rtrim(mb_strtolower(trim((string) $name)), '.'),
            $names,
        ), fn (string $name): bool => str_contains($name, '.'))));
    }
}
