<?php

namespace App\Actions\Provisioning;

use App\Actions\Webhooks\QueuesFinishedWebhookEvents;
use App\Contracts\OperationCompletionHandler;
use App\Models\ProvisioningOperation;
use App\Services\Provisioning\ProvisioningResult;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes a provisioner's terminal ProvisioningResult onto its ProvisioningOperation row and
 * runs the handlers that depend on it. Shared by DispatchProvisioningOperation's own
 * synchronous provisioners (fake) and AgentOperationResultController's asynchronous
 * daemon-reported path, so both routes to a terminal result complete a row identically.
 */
class CompletesProvisioningOperation
{
    use DetectsConcurrencyErrors;

    /**
     * Every handler, in the order they run. A new one is added here and nowhere else.
     *
     * @var list<class-string<OperationCompletionHandler>>
     */
    public const HANDLERS = [
        TriggersAcmeCertificateIssuance::class,
        RecordsBackupArtifact::class,
        RecordsUsageSnapshot::class,
        PublishesDkimDnsRecord::class,
        PreparesBackupDownload::class,
        CascadesRestoreIntoResync::class,
        RecordsAccountBackupResult::class,
        RecordsNodeServiceState::class,
        RecordsNodeSshAccess::class,
        RecordsNodeServiceRemoval::class,
        RecordsAgentUpgradeConfirmation::class,
        ClearsFileManagerUpload::class,
        // Last, so the events see every record above as already updated.
        QueuesFinishedWebhookEvents::class,
    ];

    /**
     * Completes the operation and runs the handlers, once: the row is claimed with a compare-and-set
     * on the status it was read with, so a result reported twice (a daemon resending a batch, two
     * requests racing) completes it only the first time. The claim and the handlers share one
     * transaction: if the process dies between them nothing is stored, and the node's resent result
     * completes the operation in full. Each handler runs in its own savepoint, so one that throws
     * is reported, its writes are undone and the others still run. A deadlock or lock timeout has
     * already rolled back the whole transaction, claim included: it is thrown, the result is not
     * acknowledged and the node sends it again, where catching it ran the later handlers outside
     * any transaction (RF-9).
     *
     * @return bool whether this call completed the operation (false when another already had)
     */
    public function handle(ProvisioningOperation $operation, ProvisioningResult $result): bool
    {
        return DB::transaction(function () use ($operation, $result): bool {
            $readStatus = $operation->getOriginal('status');

            $operation->forceFill([
                'status' => $result->status,
                'observed_state_version' => $result->observedStateVersion,
                'observed_state_digest' => $result->observedStateDigest,
                'generation_id' => $result->generationId,
                'errors' => $result->errors,
                'completed_at' => $result->completedAt,
                'data' => $result->data,
            ]);

            $claimed = ProvisioningOperation::query()
                ->whereKey($operation->getKey())
                ->where('status', $readStatus)
                ->update($operation->getDirty());

            if ($claimed === 0) {
                $operation->refresh();

                return false;
            }

            $operation->syncOriginal();

            foreach (self::HANDLERS as $handler) {
                try {
                    DB::transaction(fn () => app($handler)->handle($operation));
                } catch (Throwable $exception) {
                    if ($this->causedByConcurrencyError($exception)) {
                        throw $exception;
                    }

                    report($exception);
                }
            }

            return true;
        });
    }
}
