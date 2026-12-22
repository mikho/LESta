<?php

namespace App\Actions\Provisioning;

use App\Enums\NodeCapabilityType;
use App\Enums\ProvisioningStatus;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\OperationHandout;
use App\Models\ProvisioningOperation;
use App\Services\Provisioning\ProvisioningResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Checks one signed result a node reported, in the order the Hostkeep plan (item 3) gives, before
 * anything in it is believed: size, encoding, the signature with the node's result key, the
 * envelope, the node, the hand-out it answers, then its contents. A result that fails one of the
 * first six checks is dropped and audited as result.dropped; one that fails the seventh completes
 * its operation as failed and is audited as result.broken.
 */
class VerifiesSignedResult
{
    /** The tag every result signature starts with (agent/internal/protocol/result.go). */
    public const string SIGNATURE_TAG = 'lesta/result/v1';

    /** The protocol_version of a signed result. */
    public const string PROTOCOL_VERSION = '2';

    /** A result's envelope, decoded, at most. */
    public const int MAX_RESULT_BYTES = 1024 * 1024;

    /** A files.manager.v1 result carries a file read back, so it may be larger (the applier's own message limit). */
    public const int MAX_FILE_RESULT_BYTES = 48 * 1024 * 1024;

    private const array ENVELOPE_FIELDS = [
        'protocol_version', 'capability', 'resource_id', 'idempotency_key', 'correlation_id', 'node_id', 'operation_id',
        'status', 'observed_state_version', 'observed_state_digest', 'generation_id', 'errors', 'completed_at', 'data',
    ];

    /**
     * The operation the result answers and what it says, or null when it was dropped.
     *
     * @param  array{signed: string, signature: string}  $entry
     * @return array{operation: ProvisioningOperation, result: ProvisioningResult}|null
     */
    public function handle(Node $node, array $entry): ?array
    {
        // 1. Size, before anything is decoded.
        if (strlen($entry['signed']) > intdiv(self::MAX_FILE_RESULT_BYTES + 2, 3) * 4) {
            return $this->drop($node, 'too_large');
        }

        // 2. Both parts decode; the signature is 64 bytes.
        $envelope = base64_decode($entry['signed'], true);
        $signature = base64_decode($entry['signature'], true);

        if ($envelope === false || $envelope === '' || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return $this->drop($node, 'malformed');
        }

        // 3. The signature verifies with the node's result key, before the envelope is read.
        $publicKey = $node->result_public_key !== null ? hex2bin($node->result_public_key) : false;

        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || ! sodium_crypto_sign_verify_detached($signature, self::SIGNATURE_TAG."\0".$envelope, $publicKey)) {
            return $this->drop($node, 'bad_signature');
        }

        // 4. The envelope decodes to an object of known fields, of the signed protocol version.
        $result = json_decode($envelope, true, 64);

        if (! is_array($result) || array_is_list($result) || array_diff(array_keys($result), self::ENVELOPE_FIELDS) !== []
            || ($result['protocol_version'] ?? null) !== self::PROTOCOL_VERSION || ! is_string($result['capability'] ?? null)) {
            return $this->drop($node, 'malformed');
        }

        if ($result['capability'] !== NodeCapabilityType::FilesManager->value && strlen($envelope) > self::MAX_RESULT_BYTES) {
            return $this->drop($node, 'too_large');
        }

        // 5. It is this node's.
        if (($result['node_id'] ?? null) !== $node->uuid) {
            return $this->drop($node, 'wrong_node');
        }

        // 6. It answers an operation handed out to this node that has no result yet. Completing it
        // is a compare-and-set on its status (CompletesProvisioningOperation), so of two results
        // for one operation only the first counts.
        $operationId = $result['operation_id'] ?? null;
        $handout = is_string($operationId)
            ? OperationHandout::query()->where('operation_id', $operationId)->where('node_id', $node->id)->first()
            : null;
        $operation = $handout?->provisioningOperation;

        if ($operation === null || $operation->status !== ProvisioningStatus::Dispatched) {
            return $this->drop($node, 'unknown_or_answered', $operationId);
        }

        // 7. What it says is a result of this operation.
        $broken = $this->brokenField($result, $operation);

        if ($broken !== null) {
            AuditEvent::record($operation, 'result.broken', null, $operation->correlation_id, ['field' => $broken]);

            return ['operation' => $operation, 'result' => new ProvisioningResult(
                status: ProvisioningStatus::Failed,
                observedStateVersion: null,
                observedStateDigest: null,
                generationId: null,
                errors: [['code' => 'result_broken', 'message' => "The node's result for this operation has an invalid {$broken}."]],
                completedAt: now(),
            )];
        }

        return ['operation' => $operation, 'result' => new ProvisioningResult(
            status: ProvisioningStatus::from($result['status']),
            observedStateVersion: $result['observed_state_version'],
            observedStateDigest: $result['observed_state_digest'],
            generationId: $result['generation_id'],
            errors: $result['errors'],
            completedAt: Carbon::parse($result['completed_at']),
            data: $result['data'] ?? null,
        )];
    }

    /**
     * The first field of $result that is not what a result of $operation holds, or null.
     *
     * @param  array<string, mixed>  $result
     */
    private function brokenField(array $result, ProvisioningOperation $operation): ?string
    {
        $identity = [
            'capability' => $operation->capability,
            'resource_id' => $operation->resource_id,
            'idempotency_key' => $operation->idempotency_key,
            'correlation_id' => $operation->correlation_id,
        ];

        foreach ($identity as $field => $expected) {
            if (($result[$field] ?? null) !== $expected) {
                return $field;
            }
        }

        if (! in_array($result['status'] ?? null, ['applied', 'already_applied', 'rejected', 'failed', 'degraded'], true)) {
            return 'status';
        }

        if (! is_int($result['observed_state_version'] ?? null) || $result['observed_state_version'] < 0) {
            return 'observed_state_version';
        }

        if (! is_string($result['observed_state_digest'] ?? null) || strlen($result['observed_state_digest']) > 255) {
            return 'observed_state_digest';
        }

        if (! is_string($result['generation_id'] ?? null) || strlen($result['generation_id']) > 255) {
            return 'generation_id';
        }

        if (! $this->validErrors($result['errors'] ?? null)) {
            return 'errors';
        }

        if (! is_string($result['completed_at'] ?? null)) {
            return 'completed_at';
        }

        try {
            Carbon::parse($result['completed_at']);
        } catch (Throwable) {
            return 'completed_at';
        }

        if (array_key_exists('data', $result) && (! is_array($result['data']) || ($result['data'] !== [] && array_is_list($result['data'])))) {
            return 'data';
        }

        return null;
    }

    private function validErrors(mixed $errors): bool
    {
        if (! is_array($errors) || ! array_is_list($errors)) {
            return false;
        }

        foreach ($errors as $error) {
            if (! is_array($error) || array_diff(array_keys($error), ['code', 'message', 'field']) !== []
                || ! is_string($error['code'] ?? null) || ! is_string($error['message'] ?? null)
                || (isset($error['field']) && ! is_string($error['field']))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The most result.dropped audit events one node writes an hour. A node resending a batch of
     * bad results every few seconds wrote one row each time, and each takes the audit chain's lock
     * (audit A-55); past the bound a dropped result is only logged.
     */
    public const DROPPED_AUDIT_EVENTS_PER_HOUR = 20;

    private function drop(Node $node, string $reason, mixed $operationId = null): null
    {
        $metadata = array_filter([
            'reason' => $reason,
            'operation_id' => is_string($operationId) ? mb_substr($operationId, 0, 64) : null,
        ]);
        $limiter = 'result-dropped:'.$node->id;

        if (RateLimiter::tooManyAttempts($limiter, self::DROPPED_AUDIT_EVENTS_PER_HOUR)) {
            Log::warning('Dropped a node result.', ['node_id' => $node->id, ...$metadata]);

            return null;
        }

        RateLimiter::hit($limiter, 3600);
        AuditEvent::record($node, 'result.dropped', null, null, $metadata);

        return null;
    }
}
