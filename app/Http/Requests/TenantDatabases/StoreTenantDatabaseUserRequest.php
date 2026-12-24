<?php

namespace App\Http\Requests\TenantDatabases;

use App\Concerns\ValidatesRemoteHosts;
use App\Enums\DatabaseUserAccess;
use App\Models\TenantDatabase;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreTenantDatabaseUserRequest extends FormRequest
{
    use ValidatesRemoteHosts;

    /**
     * Runs before the rules, which read the database's users, the account's database names and
     * the node's host name, so a user who may not change this database learns none of them.
     */
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('update', $this->route('tenantDatabase'));
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeRemoteHosts();
    }

    /**
     * The label becomes the user name's suffix, <database_name>_<label>: a
     * lowercase letter, then up to 15 letters or digits, never "ro" (the
     * statistics account's suffix), unique on the database, and not making the name of another
     * of the account's databases (<database>_<label> is that database's own user).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var TenantDatabase $tenantDatabase */
        $tenantDatabase = $this->route('tenantDatabase');

        return [
            'label' => [
                'required',
                'string',
                'regex:/^[a-z][a-z0-9]{0,15}\z/',
                'not_in:ro',
                Rule::unique('tenant_database_users', 'label')->where('tenant_database_id', $tenantDatabase->id),
            ],
            'access' => ['required', Rule::enum(DatabaseUserAccess::class)],
            ...$this->remoteHostRules(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var TenantDatabase $tenantDatabase */
            $tenantDatabase = $this->route('tenantDatabase');
            $this->requireNodeCertificateForRemoteHosts($validator, $tenantDatabase);

            $label = $this->input('label');

            if (is_string($label) && ! $validator->errors()->has('label') && TenantDatabase::query()
                ->where('account_id', $tenantDatabase->account_id)
                ->where('label', $tenantDatabase->label.'_'.$label)
                ->exists()) {
                $validator->errors()->add('label', 'Another of your databases has this name, and so does its user. Choose another name.');
            }
        });
    }
}
