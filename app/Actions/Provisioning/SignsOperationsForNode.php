<?php

namespace App\Actions\Provisioning;

use App\Contracts\OperationSigner;
use App\Enums\ProvisioningStatus;
use App\Exceptions\OperationSignerUnavailableException;
use App\Exceptions\OperationSignRefusedException;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\OperationHandout;
use App\Models\ProvisioningOperation;
use App\Services\Provisioning\ProvisioningResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Signs the operations a node is about to be handed, each time it is handed them: a fresh
 * signature every heartbeat (the node keeps the same idempotency key, so its receipt still answers
 * a repeat), never an unsigned operation. Each hand-out's operation ID is recorded, since the
 * node's signed result names it (AgentOperationResultController). An operation that needs a
 * passkey's confirmation is the exception: it is signed once, when an administrator confirms it
 * (ConfirmsOperationWithPasskey), and that signature is handed out until it expires. An operation the signer refuses is completed as rejected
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
        $answered = false;

        foreach ($operations as $operation) {
            // Past its deadline an operation is about to be failed; a node must not start it now.
            if ($operation->deadline?->isPast()) {
                continue;
            }

            // The signer signs such an operation only with a passkey's confirmation: it goes out
            // with the signature that confirmation produced, as long as that is valid, and not at
            // all before an administrator confirms it.
            if ($operation->confirmation_required) {
                $confirmed = $operation->confirmedHandout();

                if ($confirmed !== null && $confirmed->signed !== null) {
                    if ($confirmed->delivered_at === null) {
                        // The node runs long operations one at a time, and this signature cannot
                        // be made again without the administrator. Handed out behind a running
                        // backup it would expire in the node's queue, be counted as delivered
                        // and never run. So it waits here; if it expires first, the
                        // administrator is asked to confirm again.
                        if ($this->nodeIsBusyWithALongOperation($node, $operation)) {
                            continue;
                        }

                        $confirmed->update(['delivered_at' => now()]);
                    }

                    $signed[] = $confirmed->signed;
                }

                continue;
            }

            if (! $reachable) {
                $unsigned[] = $operation;

                continue;
            }

            try {
                $handout = $this->signer->sign($operation, $node);
            } catch (OperationSignRefusedException $refused) {
                $answered = true;
                $this->reject($operation, $refused);

                continue;
            } catch (OperationSignerUnavailableException) {
                $reachable = false;
                $unsigned[] = $operation;

                continue;
            }

            $answered = true;

            OperationHandout::create([
                'operation_id' => $handout['operation_id'],
                'provisioning_operation_id' => $operation->id,
                'node_id' => $node->id,
                'expires_at' => Carbon::parse($handout['expires_at']),
            ]);

            $signed[] = ['signed' => $handout['signed'], 'key_id' => $handout['key_id'], 'signature' => $handout['signature']];
        }

        // Only an answer from the signer clears the mark: an idle poll that asked it nothing says
        // nothing about it, and would otherwise write the cache table every two seconds.
        if (! $reachable) {
            Cache::put(self::UNREACHABLE_CACHE_KEY, now()->toIso8601String(), now()->addMinutes(10));
        } elseif ($answered) {
            Cache::forget(self::UNREACHABLE_CACHE_KEY);
        }

        return ['signed' => $signed, 'unsigned' => $unsigned];
    }

    /**
     * Whether $operation is of a long-running capability and the node already holds another one
     * of those: handed out, not finished.
     */
    private function nodeIsBusyWithALongOperation(Node $node, ProvisioningOperation $operation): bool
    {
        $longRunning = array_keys((array) config('provisioning.capability_deadline_minutes', []));

        if (! in_array($operation->capability, $longRunning, true)) {
            return false;
        }

        return ProvisioningOperation::query()
            ->where('node_id', $node->id)
            ->whereKeyNot($operation->id)
            ->whereIn('capability', $longRunning)
            ->where('status', ProvisioningStatus::Dispatched)
            ->where(fn ($query) => $query->whereNull('deadline')->orWhere('deadline', '>', now()))
            ->whereHas('handouts', fn ($query) => $query->whereNull('signed')->orWhereNotNull('delivered_at'))
            ->exists();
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
