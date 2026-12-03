<?php

namespace App\Contracts;

use App\Exceptions\OperationSignerUnavailableException;
use App\Exceptions\OperationSignRefusedException;
use App\Models\Node;
use App\Models\ProvisioningOperation;

/**
 * The operation signer (agent/cmd/lesta-signer): the only holder of the key a node checks every
 * operation against. The panel never signs anything itself and never sends an operation unsigned;
 * it asks the signer each time it hands an operation out.
 */
interface OperationSigner
{
    /**
     * Sign $operation for $node. The signer sets when it was issued, when it expires (five
     * minutes later), a fresh operation ID and the key. signed, key_id and signature go to the
     * node as they are; operation_id and expires_at are what the panel records of the hand-out.
     *
     * @return array{signed: string, key_id: int, signature: string, operation_id: string, expires_at: string}
     *
     * @throws OperationSignerUnavailableException when the signer cannot be reached
     * @throws OperationSignRefusedException when the signer refuses this operation
     */
    public function sign(ProvisioningOperation $operation, Node $node): array;

    /**
     * Every operation key's public half, as a node pins them at enrollment: "ID:HEX" joined by
     * commas.
     *
     * @throws OperationSignerUnavailableException
     */
    public function publicKeys(): string;
}
