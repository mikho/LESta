<?php

namespace App\Services\Provisioning;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Exceptions\OperationSignRefusedException;
use App\Models\Node;
use App\Models\ProvisioningOperation;
use App\Support\Base64Url;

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

    /** @var list<array{name: string, credential_id: string, algorithm: int, sign_count: int, added_at: string}> the passkeys on the fake signer's list */
    public array $passkeys = [];

    /** @var list<array<string, string>> the assertions operations were confirmed with */
    public array $confirmations = [];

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
            'expires_at' => min(now()->addMinutes(5), $operation->deadline ?? now()->addMinutes(5))->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    public function publicKeys(): string
    {
        if ($this->unavailable) {
            throw new OperationSignerUnavailableException('The fake operation signer is unavailable.');
        }

        return self::PUBLIC_KEYS;
    }

    public function operationChallenge(ProvisioningOperation $operation, Node $node): array
    {
        $this->available();

        return $this->challenge();
    }

    public function signConfirmed(ProvisioningOperation $operation, Node $node, array $assertion): array
    {
        $this->available();
        $this->confirmations[] = $assertion;

        $passkey = $this->listed($assertion);

        return $this->sign($operation, $node) + ['confirmed_by' => $passkey['name']];
    }

    public function passkeys(): array
    {
        $this->available();

        return $this->passkeys;
    }

    public function passkeyChallenge(array $change): array
    {
        $this->available();

        return $this->challenge();
    }

    public function changePasskeys(array $change, array $assertion): array
    {
        $this->available();
        $this->listed($assertion);

        if ($change['request'] === 'passkey_add') {
            $this->passkeys[] = [
                'name' => self::nameOf($change['passkey']['credential_id']),
                'credential_id' => $change['passkey']['credential_id'],
                'algorithm' => $change['passkey']['algorithm'],
                'sign_count' => 0,
                'added_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            ];
        } else {
            $this->passkeys = array_values(array_filter($this->passkeys, fn (array $passkey): bool => $passkey['name'] !== $change['credential_name']));
        }

        return $this->passkeys;
    }

    /**
     * The name the signer gives a passkey: the first 16 bytes of SHA-256 of its credential ID.
     */
    public static function nameOf(string $credentialIdHex): string
    {
        return substr(hash('sha256', (string) hex2bin($credentialIdHex)), 0, 32);
    }

    /**
     * Lists a passkey of the panel's database as the signer would.
     */
    public function listPasskey(string $credentialIdBase64Url, int $algorithm = -7): void
    {
        $hex = bin2hex((string) Base64Url::decode($credentialIdBase64Url));

        $this->passkeys[] = ['name' => self::nameOf($hex), 'credential_id' => $hex, 'algorithm' => $algorithm, 'sign_count' => 0, 'added_at' => '2026-12-03T10:00:00Z'];
    }

    private function available(): void
    {
        if ($this->unavailable) {
            throw new OperationSignerUnavailableException('The fake operation signer is unavailable.');
        }

        if ($this->refuseWith !== null) {
            throw new OperationSignRefusedException($this->refuseWith, 'The fake operation signer refused.');
        }
    }

    /**
     * The listed passkey an assertion is from; the fake checks nothing else of it.
     *
     * @param  array{credential_id: string, authenticator_data: string, client_data_json: string, signature: string}  $assertion
     * @return array{name: string, credential_id: string, algorithm: int, sign_count: int, added_at: string}
     */
    private function listed(array $assertion): array
    {
        $hex = bin2hex((string) Base64Url::decode($assertion['credential_id']));

        foreach ($this->passkeys as $passkey) {
            if ($passkey['credential_id'] === $hex) {
                return $passkey;
            }
        }

        throw new OperationSignRefusedException('confirmation_invalid', 'The passkey confirmation is not valid.');
    }

    /**
     * @return array{challenge: string, expires_at: string, relying_party_id: string}
     */
    private function challenge(): array
    {
        return [
            'challenge' => Base64Url::encode(random_bytes(32)),
            'expires_at' => now()->addMinutes(2)->utc()->format('Y-m-d\TH:i:s\Z'),
            'relying_party_id' => (string) config('passkeys.relying_party_id', 'localhost'),
        ];
    }
}
