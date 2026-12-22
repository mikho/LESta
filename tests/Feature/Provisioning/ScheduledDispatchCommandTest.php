<?php

use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Jobs\DispatchProvisioningOperation;
use App\Models\AccountBackup;
use App\Models\ProvisioningOperation;
use Illuminate\Support\Facades\Queue;

test('only stale pending operations are re-dispatched by the backstop command', function () {
    Queue::fake();

    $stale = ProvisioningOperation::factory()->pending()->create(['issued_at' => now()->subMinutes(10)]);
    $fresh = ProvisioningOperation::factory()->pending()->create(['issued_at' => now()]);
    $applied = ProvisioningOperation::factory()->applied()->create(['issued_at' => now()->subMinutes(10)]);

    $this->artisan('provisioning:dispatch-pending')->assertExitCode(0);

    Queue::assertPushed(DispatchProvisioningOperation::class, function ($job) use ($stale) {
        return $job->provisioningOperationId === $stale->id;
    });
    Queue::assertNotPushed(DispatchProvisioningOperation::class, function ($job) use ($fresh) {
        return $job->provisioningOperationId === $fresh->id;
    });
    Queue::assertNotPushed(DispatchProvisioningOperation::class, function ($job) use ($applied) {
        return $job->provisioningOperationId === $applied->id;
    });
});

test('a dispatched operation past its deadline is failed by the backstop command', function () {
    $overdue = ProvisioningOperation::factory()->dispatched()->create(['deadline' => now()->subMinute()]);

    $this->artisan('provisioning:dispatch-pending')->assertExitCode(0);

    $overdue->refresh();

    expect($overdue->status)->toBe(ProvisioningStatus::Failed)
        ->and($overdue->errors)->toBe([['code' => 'deadline_exceeded', 'message' => 'Operation exceeded its dispatch deadline without a result from the node.']])
        ->and($overdue->completed_at)->not->toBeNull();
});

test('a dispatched operation not yet past its deadline is left untouched by the backstop command', function () {
    $notYetOverdue = ProvisioningOperation::factory()->dispatched()->create(['deadline' => now()->addMinutes(5)]);

    $this->artisan('provisioning:dispatch-pending')->assertExitCode(0);

    expect($notYetOverdue->refresh()->status)->toBe(ProvisioningStatus::Dispatched);
});

test('the backstop command still re-dispatches stale pending operations alongside deadline reconciliation', function () {
    Queue::fake();

    $stale = ProvisioningOperation::factory()->pending()->create(['issued_at' => now()->subMinutes(10)]);
    $overdue = ProvisioningOperation::factory()->dispatched()->create(['deadline' => now()->subMinute()]);

    $this->artisan('provisioning:dispatch-pending')->assertExitCode(0);

    Queue::assertPushed(DispatchProvisioningOperation::class, function ($job) use ($stale) {
        return $job->provisioningOperationId === $stale->id;
    });

    expect($overdue->refresh()->status)->toBe(ProvisioningStatus::Failed);
});

test('a backup whose operation passes its deadline is marked failed, not left running', function () {
    $backup = AccountBackup::factory()->create();

    ProvisioningOperation::factory()->dispatched()->create([
        'provisionable_type' => $backup->getMorphClass(),
        'provisionable_id' => $backup->id,
        'node_id' => $backup->node_id,
        'resource_id' => $backup->uuid,
        'capability' => 'backup.encrypted-artifacts.v1',
        'operation' => ProvisioningVerb::Create,
        'deadline' => now()->subMinute(),
    ]);

    $this->artisan('provisioning:dispatch-pending')->assertExitCode(0);

    expect($backup->refresh()->status)->toBe(ProvisioningStatus::Failed)
        ->and($backup->error_message)->toBe('Operation exceeded its dispatch deadline without a result from the node.');
});

test('a stale operation is queued once while it waits, not again every minute', function () {
    Queue::fake();

    $stale = ProvisioningOperation::factory()->pending()->create(['issued_at' => now()->subMinutes(10)]);

    $this->artisan('provisioning:dispatch-pending')->assertExitCode(0);
    $this->artisan('provisioning:dispatch-pending')->assertExitCode(0);

    Queue::assertPushed(DispatchProvisioningOperation::class, 1);

    $this->travel(DispatchProvisioningOperation::UNIQUE_SECONDS + 60)->seconds();
    $this->artisan('provisioning:dispatch-pending')->assertExitCode(0);

    Queue::assertPushed(DispatchProvisioningOperation::class, 2);
});
