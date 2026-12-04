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

    /**
     * A challenge for an administrator's passkey to confirm $operation, which the signer signs only
     * with such a confirmation. The signer checks the operation first, as it will when signing.
     *
     * @return array{challenge: string, expires_at: string, relying_party_id: string}
     *
     * @throws OperationSignerUnavailableException
     * @throws OperationSignRefusedException
     */
    public function operationChallenge(ProvisioningOperation $operation, Node $node): array;

    /**
     * Sign $operation with the passkey assertion that answered its challenge.
     *
     * @param  array{credential_id: string, authenticator_data: string, client_data_json: string, signature: string}  $assertion  base64url
     * @return array{signed: string, key_id: int, signature: string, operation_id: string, expires_at: string, confirmed_by: string}
     *
     * @throws OperationSignerUnavailableException
     * @throws OperationSignRefusedException
     */
    public function signConfirmed(ProvisioningOperation $operation, Node $node, array $assertion): array;

    /**
     * The passkeys on the signer's list, which may confirm.
     *
     * @return list<array{name: string, credential_id: string, algorithm: int, sign_count: int, added_at: string}>
     *
     * @throws OperationSignerUnavailableException
     */
    public function passkeys(): array;

    /**
     * A challenge for a passkey already on the list to confirm adding or removing one.
     *
     * @param  array{request: 'passkey_add', passkey: array{credential_id: string, algorithm: int, public_key: string, exponent?: string}}|array{request: 'passkey_remove', credential_name: string}  $change
     * @return array{challenge: string, expires_at: string, relying_party_id: string}
     *
     * @throws OperationSignerUnavailableException
     * @throws OperationSignRefusedException
     */
    public function passkeyChallenge(array $change): array;

    /**
     * Add or remove a passkey with the assertion that answered its challenge; returns the new list.
     *
     * @param  array{request: 'passkey_add', passkey: array{credential_id: string, algorithm: int, public_key: string, exponent?: string}}|array{request: 'passkey_remove', credential_name: string}  $change
     * @param  array{credential_id: string, authenticator_data: string, client_data_json: string, signature: string}  $assertion
     * @return list<array{name: string, credential_id: string, algorithm: int, sign_count: int, added_at: string}>
     *
     * @throws OperationSignerUnavailableException
     * @throws OperationSignRefusedException
     */
    public function changePasskeys(array $change, array $assertion): array;
}
