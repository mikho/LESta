<?php

namespace App\Http\Requests\Agent;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreOperationResultsRequest extends FormRequest
{
    /**
     * Each result is one an applier signed; what it says is checked by VerifiesSignedResult.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'results' => ['required', 'array', 'list', 'max:50'],
            'results.*' => ['array:signed,signature'],
            'results.*.signed' => ['required', 'string'],
            'results.*.signature' => ['required', 'string', 'max:128'],
        ];
    }
}
