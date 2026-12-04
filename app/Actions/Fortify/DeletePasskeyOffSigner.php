<?php

namespace App\Actions\Fortify;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Support\Base64Url;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;

/**
 * Deletes a passkey only once the operation signer no longer lists it, so the signer never keeps
 * a passkey the panel has forgotten. Removing it from the signer takes a passkey confirmation on
 * the Security page (ManagesSignerPasskeys).
 */
class DeletePasskeyOffSigner extends DeletePasskey
{
    public function __construct(private readonly OperationSigner $signer) {}

    public function __invoke(Authenticatable $user, Passkey $passkey): void
    {
        try {
            $listed = array_column($this->signer->passkeys(), 'credential_id');
        } catch (OperationSignerUnavailableException) {
            throw ValidationException::withMessages(['passkey' => __('The operation signer is not reachable, so the passkey cannot be checked against its list. Try again once it runs.')]);
        }

        if (in_array(bin2hex((string) Base64Url::decode($passkey->credential_id)), $listed, true)) {
            throw ValidationException::withMessages(['passkey' => __('The operation signer accepts this passkey. Remove it from the signer first.')]);
        }

        parent::__invoke($user, $passkey);
    }
}
