<?php

namespace App\Services\Provisioning;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Exceptions\OperationSignRefusedException;
use App\Models\Node;
use App\Models\ProvisioningOperation;

/**
 * Stands in for lesta-signer where none runs (tests, a development panel without nodes). It
 * "signs" by wrapping the envelope it would describe in base64, with a signature no node accepts,
 * so nothing it produces can ever run on a real node. Tests can make it unavailable or refuse.
 */
final class FakeOperationSigner implements OperationSigner
{
    public const string PUBLIC_KEYS = '1:0000000000000000000000000000000000000000000000000000000000000000';

    public bool $unavailable = false;

    public ?string $refuseWith = null;

    /** @var list<string> idempotency keys signed, in order */
    public array $signed = [];

    /** @var list<string> operation IDs given, in order */
    public array $operationIds = [];

    public function sign(ProvisioningOperation $operation, Node $node): array
    {
        if ($this->unavailable) {
            throw new OperationSignerUnavailableException('The fake operation signer is unavailable.');
        }

        if ($this->refuseWith !== null) {
            throw new OperationSignRefusedException($this->refuseWith, 'The fake operation signer refused.');
        }

        $this->signed[] = $operation->idempotency_key;

        $operationId = bin2hex(random_bytes(16));
        $this->operationIds[] = $operationId;

        $envelope = $operation->toEnvelopeArray() + ['node_id' => $node->uuid, 'operation_id' => $operationId];

        return [
            'signed' => base64_encode(json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'key_id' => 1,
            'signature' => base64_encode(str_repeat("\0", 64)),
            'operation_id' => $operationId,
            'expires_at' => now()->addMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    public function publicKeys(): string
    {
        if ($this->unavailable) {
            throw new OperationSignerUnavailableException('The fake operation signer is unavailable.');
        }

        return self::PUBLIC_KEYS;
    }
}
