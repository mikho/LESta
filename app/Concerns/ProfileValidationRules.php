<?php

namespace App\Concerns;

use Illuminate\Contracts\Validation\ValidationRule;

trait ProfileValidationRules
{
    /**
     * Get the validation rules used to validate user profiles.
     *
     * @return array<string, array<int, ValidationRule|array<mixed>|string>>
     */
    protected function profileRules(): array
    {
        return [
            'name' => $this->nameRules(),
            'email' => $this->emailRules(),
        ];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Get the validation rules used to validate user emails. Not whether another login has the
     * address: that answer would tell any signed-in user which addresses have a login. A new
     * address is only taken once its link is opened, and ProfileController::confirmEmail refuses
     * one that is in use by then.
     *
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected function emailRules(): array
    {
        return ['required', 'string', 'email', 'max:255'];
    }
}
