<?php

namespace App\Http\Requests\Nodes;

use App\Models\Node;
use App\Rules\ValidDnsTargetHostname;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreNodeRequest extends FormRequest
{
    /**
     * Runs before the rules, whose uniqueness checks would tell anyone which node names and host
     * names exist.
     */
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', Node::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('nodes', 'name')],
            'hostname' => ['required', 'string', 'max:253', new ValidDnsTargetHostname, Rule::unique('nodes', 'hostname')],
        ];
    }
}
