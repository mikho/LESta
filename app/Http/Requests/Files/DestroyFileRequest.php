<?php

namespace App\Http\Requests\Files;

use App\Rules\ValidRelativeFilePath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class DestroyFileRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:1024', new ValidRelativeFilePath],
            'recursive' => ['sometimes', 'boolean'],
        ];
    }
}
