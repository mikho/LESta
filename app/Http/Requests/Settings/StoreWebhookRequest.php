<?php

namespace App\Http\Requests\Settings;

use App\Models\Account;
use App\Models\Webhook;
use App\Rules\PublicHttpsUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreWebhookRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'max:2048', new PublicHttpsUrl],
            'account' => ['nullable', 'string', Rule::exists('accounts', 'public_id')->where('is_platform', false)],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(Webhook::EVENTS)],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * An account has at most webhooks.per_account webhooks, and so do the platform-wide ones:
     * each change queues one delivery for every webhook that wants it.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $accountId = $this->filled('account')
                ? Account::query()->where('public_id', $this->input('account'))->value('id')
                : null;

            $limit = (int) config('webhooks.per_account');
            $count = Webhook::query()->where('account_id', $accountId)->count();

            if ($count >= $limit) {
                $validator->errors()->add('url', __('There can be at most :limit webhooks here. Remove one first.', ['limit' => $limit]));
            }
        });
    }
}
