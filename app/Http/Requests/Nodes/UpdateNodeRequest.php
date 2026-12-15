<?php

namespace App\Http\Requests\Nodes;

use App\Models\Node;
use App\Rules\ValidDnsTargetHostname;
use App\Rules\ValidDomainName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateNodeRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Node $node */
        $node = $this->route('node');

        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('nodes', 'name')->ignore($node->id)],
            'hostname' => ['required', 'string', 'max:253', new ValidDnsTargetHostname, Rule::unique('nodes', 'hostname')->ignore($node->id)],
            'mail_hostname' => ['nullable', 'string', 'max:253', new ValidDomainName],
        ];
    }
}
