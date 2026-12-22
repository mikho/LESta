<?php

use App\Actions\Provisioning\VerifiesSignedResult;
use App\Enums\ProvisioningStatus;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\OperationHandout;
use App\Models\ProvisioningOperation;
use App\Models\WebDomain;

function dispatchedOperationOn(Node $node): ProvisioningOperation
{
    $webDomain = WebDomain::factory()->for($node)->create();

    return ProvisioningOperation::factory()->dispatched()->create([
        'provisionable_type' => $webDomain->getMorphClass(),
        'provisionable_id' => $webDomain->id,
        'node_id' => $node->id,
        'resource_id' => $webDomain->uuid,
    ]);
}

/**
 * Posts $results as $node, which is enrolled for the purpose, and returns how many were accepted.
 *
 * @param  list<array<string, mixed>>  $results
 */
function postResults(Node $node, array $results): int
{
    $credential = $node->completeEnrollment('1', '1.0.0');

    return test()->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/operation-results', ['results' => $results])
        ->assertOk()
        ->json('accepted');
}

function droppedReasons(): array
{
    return AuditEvent::where('action', 'result.dropped')->pluck('metadata')->pluck('reason')->all();
}

test('the panel verifies the shared result vector exactly as the agent signs it', function () {
    $vector = json_decode(file_get_contents(base_path('docs/protocol/result-signature-vector.json')), true, flags: JSON_THROW_ON_ERROR);

    $keyPair = sodium_crypto_sign_seed_keypair(base64_decode($vector['seed']));
    $envelope = base64_decode($vector['signed'], true);

    expect(sodium_crypto_sign_publickey($keyPair))->toBe(base64_decode($vector['public_key']))
        ->and(sodium_crypto_sign_verify_detached(base64_decode($vector['signature']), VerifiesSignedResult::SIGNATURE_TAG."\0".$envelope, base64_decode($vector['public_key'])))->toBeTrue()
        ->and(json_decode($envelope, true))->toEqual($vector['result']);
});

test('a result signed with another node\'s key changes nothing', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);
    $node->forceFill(['result_public_key' => bin2hex(sodium_crypto_sign_publickey(resultKeyPair()))])->save();

    expect(postResults($node, [signedResult($operation, keyPair: resultKeyPair("\x0a"))]))->toBe(0)
        ->and($operation->refresh()->status)->toBe(ProvisioningStatus::Dispatched)
        ->and(droppedReasons())->toBe(['bad_signature']);
});

test('a result with one byte changed changes nothing', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);
    $entry = signedResult($operation);

    $envelope = base64_decode($entry['signed']);
    $entry['signed'] = base64_encode(str_replace('"applied"', '"failed!"', $envelope));

    expect(postResults($node, [$entry]))->toBe(0)
        ->and($operation->refresh()->status)->toBe(ProvisioningStatus::Dispatched)
        ->and(droppedReasons())->toBe(['bad_signature']);
});

test('a node without a result key has every result dropped', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);
    $entry = signedResult($operation);
    $node->forceFill(['result_public_key' => null])->save();

    expect(postResults($node, [$entry]))->toBe(0)
        ->and(droppedReasons())->toBe(['bad_signature']);
});

test('a result posted with the node credential but without a signature is refused', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);
    $credential = $node->completeEnrollment('1', '1.0.0');

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/operation-results', ['results' => [[
            'idempotency_key' => $operation->idempotency_key,
            'status' => 'applied',
            'observed_state_version' => 1,
            'observed_state_digest' => 'sha256:'.str_repeat('0', 64),
            'generation_id' => 'none',
            'errors' => [],
            'completed_at' => now()->toIso8601String(),
        ]]])
        ->assertUnprocessable();

    expect($operation->refresh()->status)->toBe(ProvisioningStatus::Dispatched);
});

test('a result that names another node is dropped', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);

    expect(postResults($node, [signedResult($operation, ['node_id' => Node::factory()->create()->uuid])]))->toBe(0)
        ->and(droppedReasons())->toBe(['wrong_node']);
});

test('a result for an operation handed out to another node is dropped', function () {
    $node = Node::factory()->create();
    $other = Node::factory()->create();
    $theirs = dispatchedOperationOn($other);

    $handout = OperationHandout::create([
        'operation_id' => bin2hex(random_bytes(16)),
        'provisioning_operation_id' => $theirs->id,
        'node_id' => $other->id,
        'expires_at' => now()->addMinutes(5),
    ]);

    // Signed by this node's own key and naming this node, but answering the other node's hand-out.
    $mine = dispatchedOperationOn($node);
    $entry = signedResult($mine, [
        'operation_id' => $handout->operation_id,
        'capability' => $theirs->capability,
        'resource_id' => $theirs->resource_id,
        'idempotency_key' => $theirs->idempotency_key,
        'correlation_id' => $theirs->correlation_id,
    ]);

    expect(postResults($node, [$entry]))->toBe(0)
        ->and($theirs->refresh()->status)->toBe(ProvisioningStatus::Dispatched)
        ->and(droppedReasons())->toBe(['unknown_or_answered']);
});

test('a valid result replayed after its operation was answered is dropped', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);
    $entry = signedResult($operation);

    expect(postResults($node, [$entry, $entry]))->toBe(1)
        ->and(droppedReasons())->toBe(['unknown_or_answered']);
});

test('a result with fields a result does not have is dropped', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);

    expect(postResults($node, [signedResult($operation, ['admin' => true])]))->toBe(0)
        ->and(droppedReasons())->toBe(['malformed']);
});

test('a result larger than 1 MiB is dropped unless it is a file manager result', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);

    $entry = signedResult($operation, ['data' => ['padding' => str_repeat('a', VerifiesSignedResult::MAX_RESULT_BYTES)]]);

    expect(postResults($node, [$entry]))->toBe(0)
        ->and(droppedReasons())->toBe(['too_large']);
});

test('a verified result whose contents are not a result of its operation completes it as failed', function (array $overrides, string $field) {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);

    expect(postResults($node, [signedResult($operation, $overrides)]))->toBe(1)
        ->and($operation->refresh()->status)->toBe(ProvisioningStatus::Failed)
        ->and($operation->errors[0]['code'])->toBe('result_broken')
        ->and(AuditEvent::where('action', 'result.broken')->sole()->metadata)->toBe(['field' => $field]);
})->with([
    'another capability' => [['capability' => 'dns.bind9.v1'], 'capability'],
    'another resource' => [['resource_id' => '00000000-0000-4000-8000-000000000000'], 'resource_id'],
    'an unknown status' => [['status' => 'dispatched'], 'status'],
    'data that is a list' => [['data' => ['<b>x</b>']], 'data'],
    'errors that are not errors' => [['errors' => [['code' => 1]]], 'errors'],
]);

test('data with HTML is stored as text, unchanged', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);

    expect(postResults($node, [signedResult($operation, ['data' => ['note' => '<script>alert(1)</script>']])]))->toBe(1)
        ->and($operation->refresh()->data)->toBe(['note' => '<script>alert(1)</script>']);
});

test('a node resending bad results writes a bounded number of audit events', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationOn($node);
    $node->forceFill(['result_public_key' => bin2hex(sodium_crypto_sign_publickey(resultKeyPair()))])->save();
    $bad = signedResult($operation, keyPair: resultKeyPair("\x0a"));

    postResults($node, array_fill(0, VerifiesSignedResult::DROPPED_AUDIT_EVENTS_PER_HOUR + 5, $bad));

    expect(droppedReasons())->toHaveCount(VerifiesSignedResult::DROPPED_AUDIT_EVENTS_PER_HOUR)
        ->and($operation->refresh()->status)->toBe(ProvisioningStatus::Dispatched);
});
