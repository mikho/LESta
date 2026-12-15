<?php

namespace Database\Factories;

use App\Enums\SuspensionSource;
use App\Models\Account;
use App\Models\MailDomain;
use App\Models\Node;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MailDomain>
 */
class MailDomainFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'node_id' => Node::factory(),
            'domain' => MailDomain::normalizeDomain(fake()->unique()->domainName()),
            'antivirus_enabled' => true,
            'antispam_enabled' => true,
            'dkim_enabled' => false,
            'dkim_selector' => 'lesta1',
            'dkim_selector_activated_at' => null,
            'dkim_pending_selector' => null,
            'dkim_pending_selector_published_at' => null,
            'dkim_retiring_selector' => null,
            'dkim_retiring_selector_demoted_at' => null,
            'catchall_email' => null,
            'verification_token' => null,
            'verified_at' => now(),
            'desired_state_version' => 1,
            'suspended_at' => null,
            'suspension_source' => null,
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn (): array => [
            'verification_token' => 'testtoken0123456789',
            'verified_at' => null,
        ]);
    }

    public function suspended(): static
    {
        return $this->state(fn (): array => [
            'suspended_at' => now(),
            'suspension_source' => SuspensionSource::Manual,
        ]);
    }
}
