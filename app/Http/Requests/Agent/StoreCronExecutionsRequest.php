<?php

namespace App\Http\Requests\Agent;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreCronExecutionsRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request. Output has no length rule: one long
     * entry would refuse the whole batch, and the node would resend it forever. The controller
     * cuts it to what the column holds instead. A job that printed nothing sends an empty string,
     * which the middleware makes null. run_as, the account user whose folder held the log, is sent
     * by agents from 2026-12-22 on.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'executions' => ['required', 'array', 'max:500'],
            'executions.*.resource_id' => ['required', 'uuid'],
            'executions.*.run_as' => ['sometimes', 'string', 'max:64'],
            'executions.*.started_at' => ['required', 'date'],
            'executions.*.finished_at' => ['required', 'date'],
            'executions.*.exit_code' => ['required', 'integer'],
            'executions.*.output' => ['present', 'nullable', 'string'],
        ];
    }
}
