<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\WebDomain;
use Illuminate\Support\Facades\DB;

/**
 * The SQL a request runs, without the session, cache and rate limiter tables.
 *
 * @return list<string>
 */
function queriesOf(Closure $request): array
{
    $queries = [];

    DB::listen(function ($query) use (&$queries): void {
        if (preg_match('/\b(sessions|cache|cache_locks)\b/', $query->sql) !== 1) {
            $queries[] = $query->sql;
        }
    });

    $request();

    return $queries;
}

/**
 * The headers of an Inertia partial reload of $only on $component, as usePoll sends them.
 *
 * @param  list<string>  $only
 * @return array<string, string>
 */
function partialReload(string $component, array $only): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => $component,
        'X-Inertia-Partial-Data' => implode(',', $only),
    ];
}

test('the dashboard poll runs the queries of its own props only', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    WebDomain::factory()->for($account)->count(3)->create();

    $queries = queriesOf(fn () => $this->actingAs($owner)
        ->get(route('dashboard'), partialReload('dashboard', ['health', 'account']))
        ->assertOk()
        ->assertJsonMissingPath('props.auth')
        ->assertJsonMissingPath('props.usage')
        ->assertJsonPath('props.health.applying', 0));

    expect(count($queries))->toBeLessThanOrEqual(15);
});

test('the domain edit poll runs the queries of the domain only', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $webDomain = WebDomain::factory()->for($account)->create();

    $queries = queriesOf(fn () => $this->actingAs($owner)
        ->get(route('domains.edit', $webDomain), partialReload('domains/edit', ['webDomain']))
        ->assertOk()
        ->assertJsonMissingPath('props.auth')
        ->assertJsonMissingPath('props.sftp')
        ->assertJsonPath('props.webDomain.uuid', $webDomain->uuid));

    expect(count($queries))->toBeLessThanOrEqual(7);
});

test('a heartbeat writes the node once and its capabilities once', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    foreach (['web.nginx.v1', 'dns.bind.v1', 'mail.core.v1'] as $capability) {
        NodeCapability::factory()->for($node)->create(['capability' => $capability, 'status' => 'running']);
    }

    $queries = queriesOf(fn () => $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', [
            'protocol_version' => '1',
            'agent_version' => '1.0.0',
            'ubuntu_release' => '24.04',
            'architecture' => 'amd64',
            'timestamp' => now()->toIso8601String(),
            'capabilities' => [
                ['capability' => 'web.nginx.v1', 'health_state' => 'healthy'],
                ['capability' => 'dns.bind.v1', 'health_state' => 'healthy'],
                ['capability' => 'mail.core.v1', 'health_state' => 'healthy'],
            ],
            'services' => [['name' => 'nginx', 'state' => 'active']],
            'resources' => null,
        ])
        ->assertOk());

    $writes = array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'update') || str_starts_with($sql, 'insert')));

    expect($writes)->toHaveCount(2)
        ->and(count($queries))->toBeLessThanOrEqual(6);
});
