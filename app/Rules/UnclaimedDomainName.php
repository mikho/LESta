<?php

namespace App\Rules;

use App\Models\Account;
use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Models\WebDomain;
use App\Models\WebDomainAlias;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A name no other account has a claim on. Web domains, their aliases, mail domains and DNS zones
 * are kept in separate tables, each unique only for itself, so without this one account could add
 * another's web domain as a mail domain (and receive its mail on the node), or a name under it as
 * a site (and get a certificate for it) or as a DNS zone (and answer for it). A name is claimed by
 * the account that holds it, or a parent of it, in any of the four.
 *
 * This says nothing about who controls the domain outside the platform: the first account to add a
 * name holds it here. Mail, where a wrong claim receives other people's messages, asks for proof on
 * top (App\Actions\Mail\VerifyMailDomain). A public suffix from config is nobody's to claim.
 */
class UnclaimedDomainName implements ValidationRule
{
    /**
     * @param  Account|null  $account  The account the name is for. Its own names never block it,
     *                                 and the platform's own account is not checked.
     */
    public function __construct(private ?Account $account) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $this->account === null || $this->account->is_platform) {
            return;
        }

        $names = self::nameAndParents(WebDomain::normalizeDomain($value));
        $accountId = $this->account->id;

        if (in_array($names[0], (array) config('provisioning.reserved_domain_names'), true)) {
            $fail(__(':value is a public suffix, not a domain of its own.', ['value' => $names[0]]));

            return;
        }

        $claimed = WebDomain::query()->whereIn('domain', $names)->where('account_id', '!=', $accountId)->exists()
            || WebDomainAlias::query()->whereIn('alias', $names)->whereHas('webDomain', fn ($query) => $query->where('account_id', '!=', $accountId))->exists()
            || MailDomain::query()->whereIn('domain', $names)->where('account_id', '!=', $accountId)->exists()
            || DnsZone::query()->whereIn('domain', $names)->where('account_id', '!=', $accountId)->exists();

        if ($claimed) {
            $fail(__(':value is, or lies under, a domain another account already uses here.', ['value' => $names[0]]));
        }
    }

    /**
     * The name and every parent of it that is still a domain: "a.b.example.com" gives itself,
     * "b.example.com" and "example.com", never the bare "com".
     *
     * @return list<string>
     */
    public static function nameAndParents(string $name): array
    {
        $labels = explode('.', $name);
        $names = [];

        while (count($labels) >= 2) {
            $names[] = implode('.', $labels);
            array_shift($labels);
        }

        return $names === [] ? [$name] : $names;
    }
}
