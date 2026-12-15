<?php

namespace App\Http\Requests\TenantDatabases;

use App\Models\Account;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTenantDatabaseRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $account = $this->resolveAccount();

        return [
            'label' => [
                'required',
                'string',
                'regex:/^[a-z][a-z0-9_]{0,32}\z/',
                Rule::unique('tenant_databases', 'label')->where('account_id', $account->id),
            ],
        ];
    }

    /**
     * Resolve the acting account: the user's first account-scoped membership. Deliberately
     * duplicated from TenantDatabaseController's own resolveAccount() rather than shared,
     * matching this app's existing per-controller-request convention (no shared account-
     * resolution helper exists for DnsZone's own Store/Update requests either).
     */
    /**
     * The API names the account in its path; the panel acts on the user's own account.
     */
    private function resolveAccount(): Account
    {
        $routeAccount = $this->route('account');

        if ($routeAccount instanceof Account) {
            return $routeAccount;
        }

        /** @var Account */
        return $this->user()->memberships()->whereNotNull('account_id')->with('account')->firstOrFail()->account;
    }
}
