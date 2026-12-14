<?php

use App\Contracts\Provisioner;
use App\Jobs\DispatchProvisioningOperation;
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
