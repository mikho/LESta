<?php

namespace App\Actions\Provisioning;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Exceptions\OperationSignRefusedException;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\OperationHandout;
use App\Models\ProvisioningOperation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * An administrator confirms, with a passkey on the operation signer's list, an operation the
 * signer signs only that way (agent upgrade, service removal, opening ssh, operation key rotation,
 * whole-node restore). The operation waits Dispatched until then and is not handed out; the
 * signature the confirmation produces is kept on its hand-out and handed out until it expires
 * (SignsOperationsForNode).
 */
class ConfirmsOperationWithPasskey
{
    public function __construct(
        private readonly OperationSigner $signer,
        private readonly ConfirmsWithPasskey $confirms,
    ) {}

    /**
     * WebAuthn request options for confirming $operation.
     *
     * @return array<string, mixed>
     */
    public function options(User $user, ProvisioningOperation $operation): array
    {
        $node = $this->authorize($user, $operation);

        try {
            $challenge = $this->signer->operationChallenge($operation, $node);
        } catch (OperationSignRefusedException|OperationSignerUnavailableException $exception) {
            $this->confirms->refused($user, $operation, $exception);
        }

        return $this->confirms->options($user, $this->key($operation), $challenge, $operation);
    }

    /**
     * Confirm $operation with the assertion in $credential.
     */
    public function confirm(User $user, ProvisioningOperation $operation, mixed $credential): Node
    {
        $node = $this->authorize($user, $operation);
        $assertion = $this->confirms->assertion($user, $this->key($operation), $credential, $operation);

        try {
            $signed = $this->signer->signConfirmed($operation, $node, $assertion);
        } catch (OperationSignRefusedException|OperationSignerUnavailableException $exception) {
            $this->confirms->refused($user, $operation, $exception);
        }

        DB::transaction(function () use ($user, $operation, $node, $signed): void {
            OperationHandout::create([
                'operation_id' => $signed['operation_id'],
                'provisioning_operation_id' => $operation->id,
                'node_id' => $node->id,
                'expires_at' => Carbon::parse($signed['expires_at']),
                'signed' => ['signed' => $signed['signed'], 'key_id' => $signed['key_id'], 'signature' => $signed['signature']],
                'confirmed_by' => $signed['confirmed_by'],
                'confirmed_by_user_id' => $user->id,
            ]);

            AuditEvent::record($operation, 'operation.confirmed', $user, $operation->correlation_id, [
                'capability' => $operation->capability,
                'operation' => $operation->operation->value,
                'passkey' => $signed['confirmed_by'],
            ]);
        });

        return $node;
    }

    /**
     * Only a provider admin who may update the operation's node confirms it, and only while it
     * waits for a confirmation.
     */
    private function authorize(User $user, ProvisioningOperation $operation): Node
    {
        $node = $operation->node_id !== null ? Node::query()->find($operation->node_id) : null;

        abort_if($node === null || ! $user->isProviderAdmin(), 403);
        Gate::forUser($user)->authorize('update', $node);

        if (! $operation->awaitsConfirmation()) {
            throw ValidationException::withMessages(['passkey' => __('This operation is not waiting for a confirmation.')]);
        }

        return $node;
    }

    private function key(ProvisioningOperation $operation): string
    {
        return 'operation:'.$operation->idempotency_key;
    }
}
