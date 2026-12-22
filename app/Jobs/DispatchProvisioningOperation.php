<?php

namespace App\Jobs;

use App\Actions\Provisioning\CompletesProvisioningOperation;
use App\Contracts\Provisioner;
use App\Enums\ProvisioningStatus;
use App\Models\ProvisioningOperation;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Unique per operation while it waits in the queue (up to UNIQUE_SECONDS): when no worker runs,
 * provisioning:dispatch-pending would otherwise queue one more copy every minute. After that
 * time a lost job can be queued again.
 */
class DispatchProvisioningOperation implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const int UNIQUE_SECONDS = 600;

    public int $uniqueFor = self::UNIQUE_SECONDS;

    public function __construct(public int $provisioningOperationId) {}

    public function uniqueId(): string
    {
        return (string) $this->provisioningOperationId;
    }

    // Deliberately still a single-dependency signature (Provisioner only):
    // existing tests (e.g. DuplicateDeliveryTest) call handle() directly
    // with one manually-resolved argument rather than letting the queue
    // worker's own container resolution supply every parameter, so adding a
    // second method-injected parameter here would break that established
    // calling convention. CompletesProvisioningOperation is resolved via the
    // container instead, exactly like every provisioner-agnostic Action this
    // job already calls (RecordsProvisioningOperation, etc.).
    public function handle(Provisioner $provisioner): void
    {
        DB::transaction(function () use ($provisioner): void {
            $operation = ProvisioningOperation::query()
                ->whereKey($this->provisioningOperationId)
                ->lockForUpdate()
                ->first();

            if ($operation === null || $operation->status !== ProvisioningStatus::Pending) {
                // Duplicate delivery guard: a redelivered queue message, or a row already
                // handled by a previous invocation, is a no-op.
                return;
            }

            $operation->forceFill([
                'status' => ProvisioningStatus::Dispatched,
                'dispatched_at' => now(),
                'attempts' => $operation->attempts + 1,
                // An operation that waits for a passkey's confirmation gets the time to confirm it too.
                'deadline' => $operation->deadline
                    ?? now()->addMinutes(ProvisioningOperation::deadlineMinutes($operation->capability, $operation->confirmation_required)),
            ])->save();

            $result = $provisioner->apply($operation);

            if ($result === null) {
                // The daemon provisioner: the operation has merely been enqueued for real
                // asynchronous delivery, and stays Dispatched until the owning node's agent
                // daemon reports a result back over agent/v1/operation-results.
                return;
            }

            app(CompletesProvisioningOperation::class)->handle($operation, $result);
        });
    }
}
