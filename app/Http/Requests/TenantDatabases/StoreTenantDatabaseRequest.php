<?php

namespace App\Http\Requests\TenantDatabases;

use App\Models\Account;
use App\Models\TenantDatabase;
use App\Models\TenantDatabaseUser;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreTenantDatabaseRequest extends FormRequest
{
    /**
     * Runs before the rules, which read the account's database and user names, so a user who may
     * not add a database to the account learns nothing about them.
     */
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', [TenantDatabase::class, $this->resolveAccount()]);
    }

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
     * A database's MariaDB users are named from its label: the label itself, <label>_ro for the
     * statistics account and <label>_<user> for each extra user. A label that gives a name one of
     * the account's other databases already uses would replace that user on the node, and
     * deleting either database would drop it.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $label = $this->input('label');

            if (! is_string($label) || $validator->errors()->has('label')) {
                return;
            }

            if ($this->clashesWithAnotherDatabasesUsers($this->resolveAccount(), $label)) {
                $validator->errors()->add('label', 'A user of another of your databases already has this name. Choose another name.');
            }
        });
    }

    private function clashesWithAnotherDatabasesUsers(Account $account, string $label): bool
    {
        $databases = TenantDatabase::query()
            ->where('account_id', $account->id)
            ->with('users:id,tenant_database_id,label')
            ->get(['id', 'label']);

        foreach ($databases as $database) {
            if ($label === $database->label.'_ro' || $database->label === $label.'_ro') {
                return true;
            }

            if ($database->users->contains(fn (TenantDatabaseUser $user): bool => $label === $database->label.'_'.$user->label)) {
                return true;
            }
        }

        return false;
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
