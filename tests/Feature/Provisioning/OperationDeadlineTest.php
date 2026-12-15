<?php

use App\Actions\Provisioning\SignsOperationsForNode;
use App\Contracts\Provisioner;
use App\Enums\ProvisioningStatus;
use App\Jobs\DispatchProvisioningOperation;
use App\Models\Node;
use App\Models\OperationHandout;
use App\Models\ProvisioningOperation;

test('a long-running capability gets its own deadline at dispatch', function (string $capability, int $minutes) {
    config(['provisioning.driver' => 'daemon']);
    $this->freezeSecond();

    $operation = ProvisioningOperation::factory()->pending()->create(['capability' => $capability, 'deadline' => null]);
    (new DispatchProvisioningOperation($operation->id))->handle(app(Provisioner::class));

    expect($operation->refresh()->deadline->equalTo(now()->addMinutes($minutes)))->toBeTrue();
})->with([
    'a backup or restore' => ['backup.encrypted-artifacts.v1', 200],
    'anything else' => ['web.nginx.v1', 5],
]);

test('a passkey-confirmed long operation gets the confirmation time on top of its own', function () {
    expect(ProvisioningOperation::deadlineMinutes('backup.encrypted-artifacts.v1', true))->toBe(230)
        ->and(ProvisioningOperation::deadlineMinutes('node.ssh-access.v1', true))->toBe(30)
        ->and(ProvisioningOperation::deadlineMinutes('web.nginx.v1', false))->toBe(5);
});

test('an operation is never handed out past its deadline, or valid beyond it', function () {
    $this->freezeSecond();
    $node = Node::factory()->create();
    $passed = ProvisioningOperation::factory()->pending()->create(['node_id' => $node->id, 'deadline' => now()->subSecond()]);
    $closing = ProvisioningOperation::factory()->pending()->create(['node_id' => $node->id, 'deadline' => now()->addMinute()]);

    $handed = app(SignsOperationsForNode::class)->handle($node, [$passed, $closing]);

    expect($handed['signed'])->toHaveCount(1)
        ->and(OperationHandout::where('provisioning_operation_id', $passed->id)->exists())->toBeFalse()
        ->and(OperationHandout::where('provisioning_operation_id', $closing->id)->sole()->expires_at->equalTo(now()->addMinute()))->toBeTrue();
});

test('a confirmed long operation is held back while the node runs another long one, then delivered', function () {
    $node = Node::factory()->create();
    $running = ProvisioningOperation::factory()->create(['node_id' => $node->id, 'capability' => 'backup.encrypted-artifacts.v1', 'status' => ProvisioningStatus::Dispatched, 'deadline' => now()->addHours(3)]);
    OperationHandout::create(['operation_id' => 'op-running', 'provisioning_operation_id' => $running->id, 'node_id' => $node->id, 'expires_at' => now()->addMinutes(5)]);

    $restore = ProvisioningOperation::factory()->create(['node_id' => $node->id, 'capability' => 'backup.encrypted-artifacts.v1', 'status' => ProvisioningStatus::Dispatched, 'deadline' => now()->addHours(3)]);
    $restore->forceFill(['confirmation_required' => true])->save();
    $confirmed = OperationHandout::create(['operation_id' => 'op-restore', 'provisioning_operation_id' => $restore->id, 'node_id' => $node->id, 'expires_at' => now()->addMinutes(20), 'signed' => ['signed' => 'x', 'key_id' => 1, 'signature' => 'y']]);

    expect(app(SignsOperationsForNode::class)->handle($node, [$restore])['signed'])->toBe([])
        ->and($confirmed->refresh()->delivered_at)->toBeNull();

    $running->forceFill(['status' => ProvisioningStatus::Applied])->save();

    expect(app(SignsOperationsForNode::class)->handle($node, [$restore->refresh()])['signed'])->toHaveCount(1)
        ->and($confirmed->refresh()->delivered_at)->not->toBeNull();
});

test('a confirmed short operation is not held back by a running long one', function () {
    $node = Node::factory()->create();
    $running = ProvisioningOperation::factory()->create(['node_id' => $node->id, 'capability' => 'backup.encrypted-artifacts.v1', 'status' => ProvisioningStatus::Dispatched, 'deadline' => now()->addHours(3)]);
    OperationHandout::create(['operation_id' => 'op-running', 'provisioning_operation_id' => $running->id, 'node_id' => $node->id, 'expires_at' => now()->addMinutes(5)]);

    $ssh = ProvisioningOperation::factory()->create(['node_id' => $node->id, 'capability' => 'node.ssh-access.v1', 'status' => ProvisioningStatus::Dispatched, 'deadline' => now()->addMinutes(30)]);
    $ssh->forceFill(['confirmation_required' => true])->save();
    OperationHandout::create(['operation_id' => 'op-ssh', 'provisioning_operation_id' => $ssh->id, 'node_id' => $node->id, 'expires_at' => now()->addMinutes(20), 'signed' => ['signed' => 'x', 'key_id' => 1, 'signature' => 'y']]);

    expect(app(SignsOperationsForNode::class)->handle($node, [$ssh])['signed'])->toHaveCount(1);
});
