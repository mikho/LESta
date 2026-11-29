<?php

namespace App\Actions\Provisioning;

use App\Contracts\OperationSigner;
use App\Enums\ProvisioningStatus;
use App\Exceptions\OperationSignerUnavailableException;
use App\Exceptions\OperationSignRefusedException;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\ProvisioningOperation;
use App\Services\Provisioning\ProvisioningResult;
use Illuminate\Support\Facades\Cache;

/**
 * Signs the operations a node is about to be handed, each time it is handed them: a fresh
 * signature every heartbeat (the node keeps the same idempotency key, so its receipt still answers
 * a repeat), never an unsigned operation. An operation the signer refuses is completed as rejected
 * and audited; it can never become signable. A signer that does not answer means nothing is handed
 * out this time, and the node page says so.
 */
class SignsOperationsForNode
{
    /** Cache key holding when the signer last failed to answer; cleared when it answers. */
    public const string UNREACHABLE_CACHE_KEY = 'provisioning.signer_unreachable_at';

    public function __construct(
        private readonly OperationSigner $signer,
        private readonly CompletesProvisioningOperation $completes,
    ) {}

    /**
     * Returns what to hand out (signed) and the operations left undelivered because the signer
     * did not answer (unsigned).
     *
     * @param  iterable<ProvisioningOperation>  $operations
     * @return array{signed: list<array{signed: string, key_id: int, signature: string}>, unsigned: list<ProvisioningOperation>}
     */
    public function handle(Node $node, iterable $operations): array
    {
        $signed = [];
        $unsigned = [];
        $reachable = true;

        foreach ($operations as $operation) {
            if (! $reachable) {
                $unsigned[] = $operation;

                continue;
            }

            try {
                $signed[] = $this->signer->sign($operation, $node);
            } catch (OperationSignRefusedException $refused) {
                $this->reject($operation, $refused);
            } catch (OperationSignerUnavailableException) {
                $reachable = false;
                $unsigned[] = $operation;
            }
        }

        if ($reachable) {
            Cache::forget(self::UNREACHABLE_CACHE_KEY);
        } else {
            Cache::put(self::UNREACHABLE_CACHE_KEY, now()->toIso8601String(), now()->addMinutes(10));
        }

        return ['signed' => $signed, 'unsigned' => $unsigned];
    }

    /**
     * When the signer last failed to answer, if it has not answered since (within ten minutes).
     */
    public static function unreachableSince(): ?string
    {
        $since = Cache::get(self::UNREACHABLE_CACHE_KEY);

        return is_string($since) ? $since : null;
    }

    private function reject(ProvisioningOperation $operation, OperationSignRefusedException $refused): void
    {
        AuditEvent::record($operation, 'operation.sign_refused', null, $operation->correlation_id, [
            'reason' => $refused->reason,
            'message' => mb_substr($refused->getMessage(), 0, 500),
        ]);

        $this->completes->handle($operation, new ProvisioningResult(
            status: ProvisioningStatus::Rejected,
            observedStateVersion: null,
            observedStateDigest: null,
            generationId: null,
            errors: [['code' => 'sign_refused', 'message' => "The operation signer refused this operation ({$refused->reason}): {$refused->getMessage()}"]],
            completedAt: now(),
        ));
    }
}
