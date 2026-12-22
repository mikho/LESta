<?php

use App\Contracts\OperationSigner;
use App\Enums\NodeEnrollmentStatus;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Services\Provisioning\FakeOperationSigner;
use Illuminate\Support\Str;

test('a valid enrollment token exchanges for a node credential', function () {
    $node = Node::factory()->create();
    $token = $node->issueEnrollmentToken();

    $response = $this->postJson('/agent/v1/enroll', [
        'node_uuid' => $node->uuid,
        'enrollment_token' => $token,
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => str_repeat('ab', 32),
    ]);

    $response->assertOk()
        ->assertJsonStructure(['node_credential', 'heartbeat_interval_seconds', 'protocol_version'])
        ->assertJsonPath('operation_keys', FakeOperationSigner::PUBLIC_KEYS);

    $node->refresh();

    expect($node->enrollment_status)->toBe(NodeEnrollmentStatus::Enrolled)
        ->and($node->node_credential_hash)->not->toBeNull()
        ->and($node->enrollment_token_hash)->toBeNull()
        ->and(hash('sha256', $response->json('node_credential')))->toBe($node->node_credential_hash)
        ->and(AuditEvent::query()->where('action', 'node.enrolled')->where('auditable_id', $node->id)->sole()->metadata)->toBe(['protocol_version' => '1', 'agent_version' => '1.0.0']);
});

test('an expired enrollment token is rejected', function () {
    $node = Node::factory()->create();
    $token = $node->issueEnrollmentToken();
    $node->forceFill(['enrollment_token_expires_at' => now()->subMinute()])->save();

    $response = $this->postJson('/agent/v1/enroll', [
        'node_uuid' => $node->uuid,
        'enrollment_token' => $token,
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => str_repeat('ab', 32),
    ]);

    $response->assertStatus(422);

    expect($node->refresh()->enrollment_status)->toBe(NodeEnrollmentStatus::Pending);
});

test('the wrong enrollment token is rejected', function () {
    $node = Node::factory()->create();
    $node->issueEnrollmentToken();

    $response = $this->postJson('/agent/v1/enroll', [
        'node_uuid' => $node->uuid,
        'enrollment_token' => bin2hex(random_bytes(40)),
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => str_repeat('ab', 32),
    ]);

    $response->assertStatus(422);
});

test('an already-enrolled node cannot re-enroll with a stale token', function () {
    $node = Node::factory()->create();
    $token = $node->issueEnrollmentToken();
    $node->completeEnrollment('1', '1.0.0');

    $response = $this->postJson('/agent/v1/enroll', [
        'node_uuid' => $node->uuid,
        'enrollment_token' => $token,
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => str_repeat('ab', 32),
    ]);

    $response->assertStatus(422);
});

test('a fresh token issued for an already-enrolled node completes a real credential rotation', function () {
    $node = Node::factory()->create();
    $originalCredential = $node->completeEnrollment('1', '1.0.0');

    expect($node->refresh()->enrollment_status)->toBe(NodeEnrollmentStatus::Enrolled);

    // Mirrors Node::issueEnrollmentToken()'s own behavior for an already-Enrolled node
    // exactly (see IssueNodeEnrollmentToken action): sets enrollment_status to Revoked, not
    // Pending. Found deploying to a real node: without this test, nothing ever proved the
    // resulting token could actually complete enrollment through this endpoint.
    $rotationToken = $node->issueEnrollmentToken();
    expect($node->refresh()->enrollment_status)->toBe(NodeEnrollmentStatus::Revoked);

    $response = $this->postJson('/agent/v1/enroll', [
        'node_uuid' => $node->uuid,
        'enrollment_token' => $rotationToken,
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => str_repeat('ab', 32),
    ]);

    $response->assertOk()->assertJsonStructure(['node_credential', 'heartbeat_interval_seconds', 'protocol_version']);

    $node->refresh();

    expect($node->enrollment_status)->toBe(NodeEnrollmentStatus::Enrolled)
        ->and($node->node_credential_hash)->not->toBeNull()
        ->and($node->node_credential_hash)->not->toBe(hash('sha256', $originalCredential))
        ->and(hash('sha256', $response->json('node_credential')))->toBe($node->node_credential_hash);
});

test('enrolling an unknown node uuid returns 404', function () {
    $response = $this->postJson('/agent/v1/enroll', [
        'node_uuid' => (string) Str::uuid(),
        'enrollment_token' => bin2hex(random_bytes(40)),
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => str_repeat('ab', 32),
    ]);

    $response->assertStatus(404);
});

test('an enrollment token gives out one credential only', function () {
    $node = Node::factory()->create();
    $token = $node->issueEnrollmentToken();
    $request = ['node_uuid' => $node->uuid, 'enrollment_token' => $token, 'agent_version' => '1.0.0', 'protocol_version' => '1', 'result_public_key' => str_repeat('ab', 32)];

    $first = $this->postJson('/agent/v1/enroll', $request)->assertOk();
    $this->postJson('/agent/v1/enroll', $request)->assertStatus(422);

    expect($node->refresh()->node_credential_hash)->toBe(hash('sha256', $first->json('node_credential')));
});

test('the hostname a node reports must be a domain name no other node has', function (string $hostname) {
    Node::factory()->create(['hostname' => 'taken.example.com']);
    $node = Node::factory()->create(['hostname' => 'node.example.com']);
    $token = $node->issueEnrollmentToken();

    $this->postJson('/agent/v1/enroll', [
        'node_uuid' => $node->uuid,
        'enrollment_token' => $token,
        'hostname' => $hostname,
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => str_repeat('ab', 32),
    ])->assertUnprocessable()->assertJsonValidationErrors('hostname');

    expect($node->refresh()->hostname)->toBe('node.example.com');
})->with(['taken.example.com', 'not a host', '-bad-.example.com']);

test('an enrollment while the operation signer does not answer fails without spending the token', function () {
    $node = Node::factory()->create();
    $token = $node->issueEnrollmentToken();
    $body = [
        'node_uuid' => $node->uuid,
        'enrollment_token' => $token,
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => str_repeat('ab', 32),
    ];

    app(OperationSigner::class)->unavailable = true;

    $this->postJson('/agent/v1/enroll', $body)->assertStatus(503);

    expect($node->refresh()->enrollment_status)->toBe(NodeEnrollmentStatus::Pending)
        ->and($node->enrollment_token_hash)->not->toBeNull();

    app(OperationSigner::class)->unavailable = false;

    $this->postJson('/agent/v1/enroll', $body)->assertOk()->assertJsonPath('operation_keys', FakeOperationSigner::PUBLIC_KEYS);
});

test('enrollment stores the result key, and only a fresh token replaces it, audited', function () {
    $node = Node::factory()->create();
    $enroll = fn (string $token, string $key) => $this->postJson('/agent/v1/enroll', [
        'node_uuid' => $node->uuid,
        'enrollment_token' => $token,
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => $key,
    ]);

    $first = $node->issueEnrollmentToken();
    $enroll($first, str_repeat('ab', 32))->assertOk();

    expect($node->refresh()->result_public_key)->toBe(str_repeat('ab', 32))
        ->and(AuditEvent::where('action', 'node.result_key_replaced')->exists())->toBeFalse();

    // The spent token cannot replace the key.
    $enroll($first, str_repeat('cd', 32))->assertUnprocessable();
    expect($node->refresh()->result_public_key)->toBe(str_repeat('ab', 32));

    $enroll($node->issueEnrollmentToken(), str_repeat('cd', 32))->assertOk();

    expect($node->refresh()->result_public_key)->toBe(str_repeat('cd', 32))
        ->and(AuditEvent::where('action', 'node.result_key_replaced')->sole()->metadata)->toBe(['previous' => str_repeat('ab', 32), 'new' => str_repeat('cd', 32)]);
});

test('an enrollment without a well-formed result key is refused', function (?string $key) {
    $node = Node::factory()->create();

    $this->postJson('/agent/v1/enroll', array_filter([
        'node_uuid' => $node->uuid,
        'enrollment_token' => $node->issueEnrollmentToken(),
        'agent_version' => '1.0.0',
        'protocol_version' => '1',
        'result_public_key' => $key,
    ]))->assertUnprocessable()->assertJsonValidationErrors('result_public_key');
})->with([
    'missing' => [null],
    'upper case' => [str_repeat('AB', 32)],
    'short' => [str_repeat('ab', 31)],
]);

test('a node never serializes its credential or enrollment token hash', function () {
    $node = Node::factory()->create();
    $node->issueEnrollmentToken();

    expect($node->refresh()->toArray())->not->toHaveKeys(['node_credential_hash', 'enrollment_token_hash']);
});
