<?php

namespace App\Actions\Provisioning;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Exceptions\OperationSignRefusedException;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\Provisioning\SignerPasskey;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Passkeys\Passkey;

/**
 * A provider admin adds one of their own passkeys to the operation signer's list, or removes one,
 * confirming the change with a passkey already on it. The first passkey goes on from the shell
 * (lesta:passkey:export, then lesta-signer passkey add as root).
 */
class ManagesSignerPasskeys
{
    public function __construct(
        private readonly OperationSigner $signer,
        private readonly ConfirmsWithPasskey $confirms,
    ) {}

    /**
     * WebAuthn request options for confirming $change ('add' or 'remove') of $passkey.
     *
     * @param  'add'|'remove'  $change
     * @return array<string, mixed>
     */
    public function options(User $user, Passkey $passkey, string $change): array
    {
        $request = $this->request($user, $passkey, $change);

        try {
            $challenge = $this->signer->passkeyChallenge($request);
        } catch (OperationSignRefusedException|OperationSignerUnavailableException $exception) {
            $this->confirms->refused($user, $passkey, $exception);
        }

        return $this->confirms->options($user, $this->key($passkey, $change), $challenge, $passkey);
    }

    /**
     * Apply $change ('add' or 'remove') of $passkey with the assertion in $credential.
     *
     * @param  'add'|'remove'  $change
     */
    public function apply(User $user, Passkey $passkey, string $change, mixed $credential): void
    {
        $request = $this->request($user, $passkey, $change);
        $assertion = $this->confirms->assertion($user, $this->key($passkey, $change), $credential, $passkey);

        try {
            $this->signer->changePasskeys($request, $assertion);
        } catch (OperationSignRefusedException|OperationSignerUnavailableException $exception) {
            $this->confirms->refused($user, $passkey, $exception);
        }

        AuditEvent::record($passkey, $change === 'add' ? 'signer_passkey.added' : 'signer_passkey.removed', $user, null, [
            'name' => SignerPasskey::name($passkey),
            'confirmed_with' => SignerPasskey::name(Passkey::query()->where('credential_id', $assertion['credential_id'])->firstOrFail()),
        ]);
    }

    /**
     * @param  'add'|'remove'  $change
     * @return array{request: 'passkey_add', passkey: array{credential_id: string, algorithm: int, public_key: string, exponent?: string}}|array{request: 'passkey_remove', credential_name: string}
     */
    private function request(User $user, Passkey $passkey, string $change): array
    {
        abort_unless($user->isProviderAdmin() && $passkey->user_id === $user->getKey(), 403);

        if ($change === 'remove') {
            return ['request' => 'passkey_remove', 'credential_name' => SignerPasskey::name($passkey)];
        }

        try {
            return ['request' => 'passkey_add', 'passkey' => SignerPasskey::from($passkey)];
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['passkey' => $exception->getMessage()]);
        }
    }

    private function key(Passkey $passkey, string $change): string
    {
        return 'passkey_'.$change.':'.$passkey->getKey();
    }
}
