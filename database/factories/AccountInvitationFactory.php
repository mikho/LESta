<?php

namespace Database\Factories;

use App\Enums\RoleScope;
use App\Models\Account;
use App\Models\AccountInvitation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AccountInvitation>
 */
class AccountInvitationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'role_id' => fn (): int => Role::query()->firstOrCreate(['name' => 'member'], ['scope' => RoleScope::Account])->id,
            'invited_by' => User::factory(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'token_hash' => AccountInvitation::hashToken(Str::random(64)),
            'expires_at' => now()->addDays(AccountInvitation::EXPIRE_DAYS),
        ];
    }

    /**
     * An invitation whose link is $token.
     */
    public function withToken(string $token): static
    {
        return $this->state(fn (): array => ['token_hash' => AccountInvitation::hashToken($token)]);
    }

    public function expired(): static
    {
        return $this->state(fn (): array => ['expires_at' => now()->subMinute()]);
    }
}
