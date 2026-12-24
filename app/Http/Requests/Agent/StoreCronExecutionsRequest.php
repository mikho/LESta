<?php

namespace App\Http\Requests\Agent;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreCronExecutionsRequest extends FormRequest
{
    /**
     * Only the batch itself is checked here. The batch mixes every account on the node, and each
     * entry comes from a file its account wrote, so one bad entry must not refuse the others: the
     * node would resend the same batch forever (scan F60, F64). The controller checks each entry
     * against entryRules() and skips the ones that fail.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'executions' => ['required', 'array', 'max:500'],
        ];
    }

    /**
     * The rules for one entry. Output has no length rule; the controller cuts it to what the
     * column holds. A job that printed nothing sends an empty string, which the middleware makes
     * null. run_as, the account user whose folder held the log, is sent by agents from 2026-12-22
     * on. The times and the exit code must fit their columns (TIMESTAMP, INT), or the insert fails.
     *
     * @return array<string, array<int, string>>
     */
    public static function entryRules(): array
    {
        return [
            'resource_id' => ['required', 'uuid'],
            'run_as' => ['sometimes', 'string', 'max:64'],
            'started_at' => ['required', 'date', 'after:1970-01-01T00:00:00Z', 'before:2038-01-19T03:14:08Z'],
            'finished_at' => ['required', 'date', 'after:1970-01-01T00:00:00Z', 'before:2038-01-19T03:14:08Z'],
            'exit_code' => ['required', 'integer', 'between:-2147483648,2147483647'],
            'output' => ['present', 'nullable', 'string'],
        ];
    }
}
