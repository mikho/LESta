<?php

namespace App\Http\Requests\Domains;

use App\Concerns\ResolvesRequestAccount;
use App\Enums\PhpVersion;
use App\Models\WebDomain;
use App\Rules\AvailableWebHostname;
use App\Rules\UnclaimedDomainName;
use App\Rules\ValidDomainName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWebDomainRequest extends FormRequest
{
    use ResolvesRequestAccount;

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $aliases = $this->input('aliases', []);

        $this->merge([
            'domain' => WebDomain::normalizeDomain((string) $this->input('domain')),
            'aliases' => is_array($aliases)
                ? array_map(fn (mixed $alias): string => WebDomain::normalizeDomain((string) $alias), $aliases)
                : [],
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $unclaimed = new UnclaimedDomainName($this->requestAccount());

        return [
            'domain' => ['required', 'string', new ValidDomainName, new AvailableWebHostname, $unclaimed],
            'web_template' => ['nullable', 'string', Rule::in(['default'])],
            'web_server' => ['nullable', 'string', Rule::in(['nginx', 'apache'])],
            'php_version' => ['nullable', 'string', Rule::in(array_column(PhpVersion::cases(), 'value'))],
            'ssl_mode' => ['nullable', 'string', Rule::in(['none', 'manual', 'lets_encrypt'])],
            'aliases' => ['array', 'max:100'],
            'aliases.*' => ['string', 'distinct', 'different:domain', new ValidDomainName, new AvailableWebHostname, $unclaimed],
        ];
    }
}
