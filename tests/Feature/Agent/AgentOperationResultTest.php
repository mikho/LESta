<?php

use App\Actions\Provisioning\CompletesProvisioningOperation;
use App\Actions\Provisioning\TriggersAcmeCertificateIssuance;
use App\Actions\Webhooks\QueuesFinishedWebhookEvents;
use App\Enums\ProvisioningStatus;
use App\Models\Node;
use App\Models\ProvisioningOperation;
use App\Models\WebDomain;
use App\Services\Provisioning\ProvisioningResult;

function operationResultsPayload(array $results): array
{
    return ['results' => $results];
}

function dispatchedOperationFor(Node $node): ProvisioningOperation
{
    $webDomain = WebDomain::factory()->for($node)->create();

    return ProvisioningOperation::factory()->dispatched()->create([
        'provisionable_type' => $webDomain->getMorphClass(),
        'provisionable_id' => $webDomain->id,
        'node_id' => $node->id,
        'resource_id' => $webDomain->uuid,
    ]);
}

test('a signed result for a dispatched operation completes it', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $operation = dispatchedOperationFor($node);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/operation-results', operationResultsPayload([signedResult($operation)]))
        ->assertOk()
        ->assertJson(['accepted' => 1]);

    $operation->refresh();

    expect($operation->status)->toBe(ProvisioningStatus::Applied)
        ->and($operation->observed_state_version)->toBe($operation->desired_state_version)
        ->and($operation->observed_state_digest)->toBe('sha256:'.hash('sha256', 'result'))
        ->and($operation->generation_id)->toBe('generation-1')
        ->and($operation->completed_at)->not->toBeNull();
});

test('a signed failed result completes the operation as failed', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $operation = dispatchedOperationFor($node);

    $entry = signedResult($operation, [
        'status' => 'failed',
        'observed_state_version' => 0,
        'errors' => [['code' => 'apply_failed', 'message' => 'nginx -t failed']],
    ]);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/operation-results', operationResultsPayload([$entry]))
        ->assertOk()
        ->assertJson(['accepted' => 1]);

    expect($operation->refresh())
        ->status->toBe(ProvisioningStatus::Failed)
        ->observed_state_version->toBe(0);
});

test('resending the identical result does not error and does not complete the operation twice', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $operation = dispatchedOperationFor($node);

    $entry = signedResult($operation);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/operation-results', operationResultsPayload([$entry]))
        ->assertOk()
        ->assertJson(['accepted' => 1]);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/operation-results', operationResultsPayload([$entry]))
        ->assertOk()
        ->assertJson(['accepted' => 0]);

    expect($operation->refresh()->status)->toBe(ProvisioningStatus::Applied);
});

test('an unauthenticated operation-results request is rejected', function () {
    $response = $this->postJson('/agent/v1/operation-results', operationResultsPayload([]));

    $response->assertStatus(401);
});

test('an operation is completed and its hooks run once, even when two reports race', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationFor($node);
    $first = ProvisioningOperation::find($operation->id);
    $second = ProvisioningOperation::find($operation->id);

    $this->mock(QueuesFinishedWebhookEvents::class)
        ->shouldReceive('handle')->once();

    $result = new ProvisioningResult(
        status: ProvisioningStatus::Applied,
        observedStateVersion: $operation->desired_state_version,
        observedStateDigest: 'sha256:'.hash('sha256', 'result'),
        generationId: 'generation-1',
        errors: [],
        completedAt: now(),
    );

    $action = app(CompletesProvisioningOperation::class);

    expect($action->handle($first, $result))->toBeTrue()
        ->and($action->handle($second, $result))->toBeFalse()
        ->and($operation->fresh()->status)->toBe(ProvisioningStatus::Applied);
});

test('a hook that throws does not keep the ones after it from running', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationFor($node);

    $this->mock(TriggersAcmeCertificateIssuance::class)
        ->shouldReceive('handle')->once()->andThrow(new RuntimeException('hook failed'));
    $this->mock(QueuesFinishedWebhookEvents::class)
        ->shouldReceive('handle')->once();

    $completed = app(CompletesProvisioningOperation::class)->handle($operation, new ProvisioningResult(
        status: ProvisioningStatus::Applied,
        observedStateVersion: $operation->desired_state_version,
        observedStateDigest: 'sha256:'.hash('sha256', 'result'),
        generationId: 'generation-1',
        errors: [],
        completedAt: now(),
    ));

    expect($completed)->toBeTrue()
        ->and($operation->fresh()->status)->toBe(ProvisioningStatus::Applied);
});

test('a hook\'s failed writes are undone, and a deadlock leaves the result unstored to be sent again', function () {
    $node = Node::factory()->create();
    $operation = dispatchedOperationFor($node);
    $result = new ProvisioningResult(
        status: ProvisioningStatus::Applied,
        observedStateVersion: $operation->desired_state_version,
        observedStateDigest: 'sha256:'.hash('sha256', 'result'),
        generationId: 'generation-1',
        errors: [],
        completedAt: now(),
    );

    $this->mock(TriggersAcmeCertificateIssuance::class)
        ->shouldReceive('handle')->once()->andThrow(new RuntimeException('Deadlock found when trying to get lock'));

    expect(fn () => app(CompletesProvisioningOperation::class)->handle($operation, $result))->toThrow(RuntimeException::class)
        ->and($operation->fresh()->status)->not->toBe(ProvisioningStatus::Applied);

    $this->mock(TriggersAcmeCertificateIssuance::class)
        ->shouldReceive('handle')->once()->andReturnUsing(function () use ($node): void {
            $node->forceFill(['name' => 'written-by-a-failing-hook'])->save();

            throw new RuntimeException('hook failed');
        });

    expect(app(CompletesProvisioningOperation::class)->handle($operation->fresh(), $result))->toBeTrue()
        ->and($operation->fresh()->status)->toBe(ProvisioningStatus::Applied)
        ->and($node->fresh()->name)->not->toBe('written-by-a-failing-hook');
});
