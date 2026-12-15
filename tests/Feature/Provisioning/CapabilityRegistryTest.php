<?php

use App\Enums\NodeCapabilityType;
use App\Models\ProvisioningOperation;

/**
 * docs/protocol/capabilities.json is written from the agent's registry (agent/internal/registry;
 * a Go test holds the file to it). What the panel says about the same capabilities must agree.
 *
 * @return array{instances: list<array{name: string, timeout_minutes: int}>, capabilities: list<array{name: string, instance: string, long_running: bool, deadline_minutes: int, report_at_once: bool, fast_lane: bool}>}
 */
function capabilityRegistry(): array
{
    return json_decode(file_get_contents(base_path('docs/protocol/capabilities.json')), true, flags: JSON_THROW_ON_ERROR);
}

test('the panel gives a deadline to exactly the capabilities the agent runs in its long lane', function () {
    $longRunning = collect(capabilityRegistry()['capabilities'])
        ->where('long_running', true)
        ->mapWithKeys(fn (array $capability): array => [$capability['name'] => $capability['deadline_minutes']])
        ->all();

    // The defaults, as a panel without the PROVISIONING_*_DEADLINE_MINUTES settings has them.
    expect(config('provisioning.capability_deadline_minutes'))->toEqual($longRunning);
});

test('a long-running capability gets more time on the panel than its applier instance gives it', function () {
    $registry = capabilityRegistry();
    $timeouts = collect($registry['instances'])->pluck('timeout_minutes', 'name');

    foreach (config('provisioning.capability_deadline_minutes') as $capability => $minutes) {
        $instance = collect($registry['capabilities'])->firstWhere('name', $capability)['instance'];

        expect($minutes)->toBeGreaterThan($timeouts[$instance], $capability);
    }
});

test('the fast lane hands out exactly the capabilities the registry marks for it', function () {
    $fastLane = collect(capabilityRegistry()['capabilities'])->where('fast_lane', true)->pluck('name')->sort()->values()->all();

    expect(collect(ProvisioningOperation::FAST_LANE)->sort()->values()->all())->toBe($fastLane);
});

test('every capability a node can declare for operations is one the agent applies', function () {
    $applied = collect(capabilityRegistry()['capabilities'])->pluck('name');

    $declared = collect(NodeCapabilityType::cases())
        ->map(fn (NodeCapabilityType $type): string => $type->value)
        ->filter(fn (string $name): bool => $applied->contains($name));

    // The node capabilities the panel sends operations for; a name the agent dropped or renamed
    // would vanish from here.
    expect($declared->values()->all())->toContain('web.nginx.v1', 'dns.bind9.v1', 'mail.smtp-imap.v1', 'database.tenant.v1', 'backup.encrypted-artifacts.v1', 'scheduler.account-cron.v1');
});
