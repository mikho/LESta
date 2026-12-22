<?php

use App\Actions\Provisioning\SignsOperationsForNode;
use App\Contracts\OperationSigner;
use App\Enums\NodeCapabilityStatus;
use App\Enums\ProvisioningStatus;
use App\Enums\SuspensionSource;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\ProvisioningOperation;
use App\Models\WebDomain;

function heartbeatPayload(array $overrides = []): array
{
    return array_merge([
        'protocol_version' => '1',
        'agent_version' => '1.0.0',
        'ubuntu_release' => '24.04',
        'architecture' => 'amd64',
        'timestamp' => now()->toIso8601String(),
        'capabilities' => [],
    ], $overrides);
}

test('an enrolled node can send a heartbeat', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $capability = NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);

    $response = $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload([
            'capabilities' => [['capability' => 'web.nginx.v1', 'health_state' => 'healthy']],
        ]));

    $response->assertOk()->assertJson(['ack' => true]);

    $node->refresh();
    $capability->refresh();

    expect($node->last_seen_at)->not->toBeNull()
        ->and($capability->last_seen_at)->not->toBeNull();
});

test('a heartbeat with a stale timestamp is rejected', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $response = $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload([
            'timestamp' => now()->subMinutes(10)->toIso8601String(),
        ]));

    $response->assertStatus(422);
});

test('an unauthenticated heartbeat is rejected', function () {
    $response = $this->postJson('/agent/v1/heartbeat', heartbeatPayload());

    $response->assertStatus(401);
});

test('a heartbeat with an invalid bearer credential is rejected', function () {
    $response = $this->withHeader('Authorization', 'Bearer not-a-real-credential')
        ->postJson('/agent/v1/heartbeat', heartbeatPayload());

    $response->assertStatus(401);
});

test('a heartbeat from a suspended node is rejected, even with a real credential', function () {
    $node = Node::factory()->suspended()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $response = $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload());

    $response->assertStatus(401);
});

test('an out-of-order heartbeat is acknowledged without overwriting newer state', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $newerTimestamp = now()->startOfSecond();
    $node->forceFill(['last_seen_at' => $newerTimestamp])->save();

    $response = $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload([
            'timestamp' => now()->subSeconds(30)->toIso8601String(),
        ]));

    $response->assertOk();

    expect($node->refresh()->last_seen_at->equalTo($newerTimestamp))->toBeTrue();
});

test('heartbeat never creates a NodeCapability row for an unknown capability', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload([
            'capabilities' => [['capability' => 'web.nginx.v1', 'health_state' => 'healthy']],
        ]))
        ->assertOk();

    expect(NodeCapability::query()->where('node_id', $node->id)->count())->toBe(0);
});

test('a heartbeat reporting a not-installed capability promotes it to running', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $capability = NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);

    expect($capability->status)->toBe(NodeCapabilityStatus::NotInstalled);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload([
            'capabilities' => [['capability' => 'web.nginx.v1', 'health_state' => 'healthy']],
        ]))
        ->assertOk();

    expect($capability->refresh()->status)->toBe(NodeCapabilityStatus::Running);
});

test('a running capability absent from a heartbeat becomes stopped', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $capability = NodeCapability::factory()->for($node)->running()->create(['capability' => 'web.nginx.v1']);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload(['capabilities' => []]))
        ->assertOk();

    expect($capability->refresh()->status)->toBe(NodeCapabilityStatus::Stopped);
});

test('a not-installed capability absent from a heartbeat stays not installed', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $capability = NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload(['capabilities' => []]))
        ->assertOk();

    expect($capability->refresh()->status)->toBe(NodeCapabilityStatus::NotInstalled);
});

test('a stopped capability absent from a heartbeat stays stopped, not re-flagged every cycle', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $capability = NodeCapability::factory()->for($node)->stopped()->create(['capability' => 'web.nginx.v1']);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload(['capabilities' => []]))
        ->assertOk();

    expect($capability->refresh()->status)->toBe(NodeCapabilityStatus::Stopped);
});

test('a heartbeat updates the underlying status of a suspended capability without touching its suspension', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $capability = NodeCapability::factory()->for($node)->suspended()->create(['capability' => 'web.nginx.v1']);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload([
            'capabilities' => [['capability' => 'web.nginx.v1', 'health_state' => 'healthy']],
        ]))
        ->assertOk();

    $capability->refresh();

    expect($capability->status)->toBe(NodeCapabilityStatus::Running)
        ->and($capability->isSuspended())->toBeTrue()
        ->and($capability->suspension_source)->toBe(SuspensionSource::Manual);
});

test('metrics.usage.v1 is never mutated by a heartbeat even if reported', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $capability = NodeCapability::factory()->for($node)->create(['capability' => 'metrics.usage.v1']);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload([
            'capabilities' => [['capability' => 'metrics.usage.v1', 'health_state' => 'healthy']],
        ]))
        ->assertOk();

    expect($capability->refresh()->status)->toBe(NodeCapabilityStatus::NotInstalled);
});

test('a heartbeat returns dispatched operations targeting the authenticated node', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $webDomain = WebDomain::factory()->for($node)->create();

    $operation = ProvisioningOperation::factory()->dispatched()->create([
        'provisionable_type' => $webDomain->getMorphClass(),
        'provisionable_id' => $webDomain->id,
        'node_id' => $node->id,
        'resource_id' => $webDomain->uuid,
    ]);

    $response = $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload());

    $response->assertOk();

    $pending = signedEnvelopes($response->json('pending_operations'));

    expect($pending)->toHaveCount(1);
    expect($pending[0])->toMatchArray([
        'node_id' => $node->uuid,
        'protocol_version' => $operation->protocol_version,
        'capability' => $operation->capability,
        'operation' => $operation->operation->value,
        'resource_id' => $operation->resource_id,
        'desired_state_version' => $operation->desired_state_version,
        'idempotency_key' => $operation->idempotency_key,
        'correlation_id' => $operation->correlation_id,
        'request_digest' => $operation->request_digest,
    ]);
});

test('a heartbeat does not return a dispatched operation belonging to a different node', function () {
    $node = Node::factory()->create();
    $otherNode = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $webDomain = WebDomain::factory()->for($otherNode)->create();

    ProvisioningOperation::factory()->dispatched()->create([
        'provisionable_type' => $webDomain->getMorphClass(),
        'provisionable_id' => $webDomain->id,
        'node_id' => $otherNode->id,
        'resource_id' => $webDomain->uuid,
    ]);

    $response = $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload());

    $response->assertOk()->assertJson(['pending_operations' => []]);
});

test('a heartbeat stores the host resources and an invalid figure is refused', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $resources = [
        'load_1' => 0.5, 'load_5' => 0.4, 'load_15' => 0.3, 'cpu_count' => 4, 'processes' => 300,
        'memory_total_kb' => 4096000, 'memory_available_kb' => 2048000,
        'swap_total_kb' => 0, 'swap_free_kb' => 0, 'uptime_seconds' => 86400,
    ];

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload(['resources' => $resources]))
        ->assertOk();

    expect($node->fresh()->resources)->toMatchArray(['cpu_count' => 4, 'processes' => 300]);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload(['resources' => [...$resources, 'cpu_count' => 0]]))
        ->assertUnprocessable();
});

test('a heartbeat without resources keeps the last ones', function () {
    $node = Node::factory()->create(['resources' => ['cpu_count' => 2]]);
    $credential = $node->completeEnrollment('1', '1.0.0');

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload())
        ->assertOk();

    expect($node->fresh()->resources)->toBe(['cpu_count' => 2]);
});

test('a heartbeat stores the installed PHP versions', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload(['php_versions' => ['8.4', '8.5']]))
        ->assertOk();

    expect($node->fresh()->php_versions)->toBe(['8.4', '8.5']);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload(['php_versions' => ['not-a-version']]))
        ->assertUnprocessable();
});

test('a heartbeat stores disks and packages, dropping each bad entry alone', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $disk = fn (string $mountPoint, mixed $total = 1000, mixed $free = 400, mixed $available = 300): array => [
        'mount_point' => $mountPoint, 'total_bytes' => $total, 'free_bytes' => $free, 'available_bytes' => $available,
    ];

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload([
            'filesystems' => [
                $disk('/home'),
                $disk('/'),
                $disk('/<script>alert(1)</script>'),
                $disk('/mnt/../etc'),
                $disk('/negative', -1),
                $disk('/text', '1000'),
                $disk('/huge', 1.0e30, 1.0e30, 1.0e30),
                $disk('/free-above-total', 1000, 5000, 4000),
                $disk('/'),
                'not an object',
            ],
            'packages' => [
                ['name' => 'nginx', 'version' => '1.24.0-2ubuntu7'],
                ['name' => 'mariadb-server', 'version' => '1:11.4.14 maria'],
                ['name' => '<b>bind9</b>', 'version' => '9.18'],
                ['name' => 'cron', 'version' => str_repeat('1', 65)],
                ['name' => 'apache2', 'version' => '2.4.58-1ubuntu8'],
            ],
        ]))
        ->assertOk();

    $node->refresh();

    expect(array_column($node->filesystems, 'mount_point'))->toBe(['/', '/free-above-total', '/home', '/huge'])
        ->and($node->filesystems[1])->toBe(['mount_point' => '/free-above-total', 'total_bytes' => 1000, 'free_bytes' => 1000, 'available_bytes' => 1000])
        ->and($node->filesystems[3]['total_bytes'])->toBe(PHP_INT_MAX)
        ->and($node->packages)->toBe([
            ['name' => 'apache2', 'version' => '2.4.58-1ubuntu8'],
            ['name' => 'nginx', 'version' => '1.24.0-2ubuntu7'],
        ])
        ->and($node->inventory_reported_at)->not->toBeNull();
});

test('a heartbeat keeps at most sixteen disks', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $filesystems = array_map(fn (int $i): array => [
        'mount_point' => sprintf('/data%02d', $i), 'total_bytes' => 10, 'free_bytes' => 5, 'available_bytes' => 5,
    ], range(0, 16));

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload(['filesystems' => $filesystems, 'packages' => []]))
        ->assertOk();

    expect($node->fresh()->filesystems)->toHaveCount(16)
        ->and($node->fresh()->filesystems[15]['mount_point'])->toBe('/data15');
});

test('a heartbeat without disks and packages keeps the last ones', function () {
    $node = Node::factory()->create([
        'filesystems' => [['mount_point' => '/', 'total_bytes' => 10, 'free_bytes' => 5, 'available_bytes' => 5]],
        'packages' => [['name' => 'nginx', 'version' => '1.24.0']],
    ]);
    $credential = $node->completeEnrollment('1', '1.0.0');

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload())
        ->assertOk();

    expect($node->fresh()->filesystems)->toHaveCount(1)
        ->and($node->fresh()->packages)->toBe([['name' => 'nginx', 'version' => '1.24.0']]);
});

test('a heartbeat hands out nothing while the operation signer does not answer, and keeps the operation', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $webDomain = WebDomain::factory()->for($node)->create();

    $operation = ProvisioningOperation::factory()->dispatched()->create([
        'provisionable_type' => $webDomain->getMorphClass(),
        'provisionable_id' => $webDomain->id,
        'node_id' => $node->id,
        'resource_id' => $webDomain->uuid,
    ]);

    $signer = app(OperationSigner::class);
    $signer->unavailable = true;

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload())
        ->assertOk()
        ->assertJson(['pending_operations' => []]);

    expect($operation->refresh()->status)->toBe(ProvisioningStatus::Dispatched)
        ->and(SignsOperationsForNode::unreachableSince())->not->toBeNull();

    $signer->unavailable = false;

    $pending = $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload())
        ->json('pending_operations');

    expect(signedEnvelopes($pending))->toHaveCount(1)
        ->and(SignsOperationsForNode::unreachableSince())->toBeNull();
});

test('an operation the signer refuses is rejected and audited, never handed out', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $webDomain = WebDomain::factory()->for($node)->create();

    $operation = ProvisioningOperation::factory()->dispatched()->create([
        'provisionable_type' => $webDomain->getMorphClass(),
        'provisionable_id' => $webDomain->id,
        'node_id' => $node->id,
        'resource_id' => $webDomain->uuid,
    ]);

    app(OperationSigner::class)->refuseWith = 'invalid_payload';

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/heartbeat', heartbeatPayload())
        ->assertOk()
        ->assertJson(['pending_operations' => []]);

    $operation->refresh();

    expect($operation->status)->toBe(ProvisioningStatus::Rejected)
        ->and($operation->errors[0]['code'] ?? null)->toBe('sign_refused')
        ->and(AuditEvent::query()->where('action', 'operation.sign_refused')->where('auditable_id', $operation->id)->exists())->toBeTrue();
});

// Audit A-04 (2026-12-17): a node got 10 operations a minute against a 5-minute deadline, so a
// resync or one busy tenant failed everyone else's changes.
test('a full batch asks the node back in ten seconds and a partial one in a minute', function () {
    config(['provisioning.heartbeat_batch_size' => 3]);

    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $dispatch = function (int $count) use ($node): void {
        foreach (range(1, $count) as $ignored) {
            $webDomain = WebDomain::factory()->for($node)->create();
            ProvisioningOperation::factory()->dispatched()->create([
                'provisionable_type' => $webDomain->getMorphClass(),
                'provisionable_id' => $webDomain->id,
                'node_id' => $node->id,
                'resource_id' => $webDomain->uuid,
            ]);
        }
    };

    $dispatch(3);
    $full = $this->withHeader('Authorization', 'Bearer '.$credential)->postJson('/agent/v1/heartbeat', heartbeatPayload());
    expect(signedEnvelopes($full->json('pending_operations')))->toHaveCount(3)
        ->and($full->json('next_heartbeat_seconds'))->toBe(10);

    ProvisioningOperation::query()->update(['status' => ProvisioningStatus::Applied]);
    $dispatch(2);
    $partial = $this->withHeader('Authorization', 'Bearer '.$credential)->postJson('/agent/v1/heartbeat', heartbeatPayload());
    expect(signedEnvelopes($partial->json('pending_operations')))->toHaveCount(2)
        ->and($partial->json('next_heartbeat_seconds'))->toBe(60);
});

test('operations past their deadline or waiting for a passkey take no place in the batch', function () {
    config(['provisioning.heartbeat_batch_size' => 1]);

    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');

    $make = function (array $attributes) use ($node): ProvisioningOperation {
        $webDomain = WebDomain::factory()->for($node)->create();

        return ProvisioningOperation::factory()->dispatched()->create([
            'provisionable_type' => $webDomain->getMorphClass(),
            'provisionable_id' => $webDomain->id,
            'node_id' => $node->id,
            'resource_id' => $webDomain->uuid,
            ...$attributes,
        ]);
    };

    $make(['dispatched_at' => now()->subMinutes(10), 'deadline' => now()->subMinute()]);
    $make(['dispatched_at' => now()->subMinutes(9), 'confirmation_required' => true]);
    $deliverable = $make(['dispatched_at' => now()->subMinutes(8)]);

    $response = $this->withHeader('Authorization', 'Bearer '.$credential)->postJson('/agent/v1/heartbeat', heartbeatPayload());

    $pending = signedEnvelopes($response->json('pending_operations'));
    expect($pending)->toHaveCount(1)
        ->and($pending[0]['idempotency_key'])->toBe($deliverable->idempotency_key);
});
