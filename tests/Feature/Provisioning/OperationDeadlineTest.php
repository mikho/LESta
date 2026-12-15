<?php

use App\Actions\Provisioning\SignsOperationsForNode;
use App\Contracts\Provisioner;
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
