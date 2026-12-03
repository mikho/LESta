<?php

use App\Contracts\OperationSigner;
use App\Enums\NodeEnrollmentStatus;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\NodeServiceAction;
use App\Models\ProvisioningOperation;
use App\Services\Provisioning\FakeOperationSigner;

test('every enrolled node is sent the signer\'s keys as the complete list to pin', function () {
    $enrolled = Node::factory()->count(2)->create(['enrollment_status' => NodeEnrollmentStatus::Enrolled]);
    $revoked = Node::factory()->create(['enrollment_status' => NodeEnrollmentStatus::Revoked]);

    $this->artisan('lesta:nodes:push-operation-keys')
        ->expectsOutputToContain('Sent to 2 node(s)')
        ->assertSuccessful();

    [$keyId, $publicKey] = explode(':', FakeOperationSigner::PUBLIC_KEYS);

    $operations = ProvisioningOperation::query()->where('capability', 'node.operation-keys.v1')->get();

    expect($operations->pluck('node_id')->sort()->values()->all())->toBe($enrolled->pluck('id')->sort()->values()->all())
        ->and($operations->first()->payload)->toBe(['keys' => [['key_id' => (int) $keyId, 'public_key' => $publicKey]]])
        ->and(NodeServiceAction::query()->where('unit', 'operation-keys')->where('action', 'update')->whereNull('user_id')->count())->toBe(2)
        ->and(AuditEvent::where('action', 'node.operation_keys_pushed')->count())->toBe(2)
        ->and(ProvisioningOperation::query()->where('node_id', $revoked->id)->exists())->toBeFalse();
});

test('--node limits the push to those nodes and refuses one that is not enrolled', function () {
    [$first, $second] = Node::factory()->count(2)->create(['enrollment_status' => NodeEnrollmentStatus::Enrolled]);
    $pending = Node::factory()->create(['enrollment_status' => NodeEnrollmentStatus::Pending]);

    $this->artisan('lesta:nodes:push-operation-keys', ['--node' => [$second->uuid, $pending->uuid]])->assertFailed();

    expect(ProvisioningOperation::query()->exists())->toBeFalse();

    $this->artisan('lesta:nodes:push-operation-keys', ['--node' => [$second->uuid]])->assertSuccessful();

    expect(ProvisioningOperation::query()->sole()->node_id)->toBe($second->id);
});

test('nothing is sent while the signer is not reachable', function () {
    Node::factory()->create(['enrollment_status' => NodeEnrollmentStatus::Enrolled]);
    app(OperationSigner::class)->unavailable = true;

    $this->artisan('lesta:nodes:push-operation-keys')
        ->expectsOutputToContain('not reachable')
        ->assertFailed();

    expect(ProvisioningOperation::query()->exists())->toBeFalse();
});
