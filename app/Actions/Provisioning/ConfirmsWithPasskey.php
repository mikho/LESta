<?php

namespace App\Actions\Provisioning;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Exceptions\OperationSignRefusedException;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Base64Url;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

/**
 * The panel's half of a passkey confirmation, which the operation signer checks: it asks the
 * signer for a challenge, keeps it in the session for the one action it was asked for (two
 * minutes, at most eight per session), and relays the assertion that answers it. The panel checks
 * only the assertion's form and that the passkey is the signed-in user's own; whether it confirms
 * is the signer's decision. Used for operations (ConfirmsOperationWithPasskey) and for changes to
 * the signer's passkey list (ManagesSignerPasskeys).
 */
class ConfirmsWithPasskey
{
    private const string SESSION_KEY = 'passkey_confirmations';

    private const int MAX_PENDING = 8;

    public function __construct(private readonly OperationSigner $signer) {}

    /**
     * WebAuthn request options for $user to confirm the action named $key, whose challenge the
     * signer gave. Only the user's passkeys that the signer accepts are offered.
     *
     * @param  array{challenge: string, expires_at: string, relying_party_id: string}  $challenge
     * @return array<string, mixed>
     */
    public function options(User $user, string $key, array $challenge, Model $audited): array
    {
        $allowed = $this->acceptedCredentials($user);

        if ($allowed === []) {
            throw ValidationException::withMessages(['passkey' => __('None of your passkeys may confirm this. Add one to the operation signer on the Security page first.')]);
        }

        $pending = array_filter(
            (array) Session::get(self::SESSION_KEY, []),
            fn (mixed $entry): bool => is_array($entry) && ($entry['expires'] ?? 0) > now()->getTimestamp(),
        );
        unset($pending[$key]);

        while (count($pending) >= self::MAX_PENDING) {
            array_shift($pending);
        }

        $pending[$key] = ['challenge' => $challenge['challenge'], 'expires' => now()->addMinutes(config('lifetimes.passkey_challenge_minutes'))->getTimestamp()];
        Session::put(self::SESSION_KEY, $pending);

        AuditEvent::record($audited, 'passkey_confirmation.requested', $user);

        return [
            'challenge' => $challenge['challenge'],
            'rpId' => $challenge['relying_party_id'],
            'allowCredentials' => array_map(fn (string $id): array => ['type' => 'public-key', 'id' => $id], $allowed),
            'userVerification' => 'required',
            'timeout' => 120000,
        ];
    }

    /**
     * The assertion in $credential (as the browser's AuthenticationResponseJSON), checked for form
     * and ownership, for the action named $key. The session's challenge for it is used up whatever
     * happens.
     *
     * @return array{credential_id: string, authenticator_data: string, client_data_json: string, signature: string}
     */
    public function assertion(User $user, string $key, mixed $credential, Model $audited): array
    {
        $pending = (array) Session::get(self::SESSION_KEY, []);
        $entry = $pending[$key] ?? null;
        unset($pending[$key]);
        Session::put(self::SESSION_KEY, $pending);

        if (! is_array($entry) || ($entry['expires'] ?? 0) <= now()->getTimestamp()) {
            $this->refuse($user, $audited, 'no_challenge', __('The confirmation has expired. Start it again.'));
        }

        $id = is_array($credential) ? ($credential['id'] ?? null) : null;
        $response = is_array($credential) ? ($credential['response'] ?? null) : null;

        $parts = [
            'credential_id' => [$id, 1023],
            'authenticator_data' => [is_array($response) ? ($response['authenticatorData'] ?? null) : null, 1024],
            'client_data_json' => [is_array($response) ? ($response['clientDataJSON'] ?? null) : null, 1024],
            'signature' => [is_array($response) ? ($response['signature'] ?? null) : null, 1024],
        ];

        foreach ($parts as [$value, $limit]) {
            $bytes = is_string($value) ? Base64Url::decode($value) : null;

            if ($bytes === null || $bytes === '' || strlen($bytes) > $limit) {
                $this->refuse($user, $audited, 'malformed', __('The passkey answer is not valid.'));
            }
        }

        $assertion = [
            'credential_id' => (string) $parts['credential_id'][0],
            'authenticator_data' => (string) $parts['authenticator_data'][0],
            'client_data_json' => (string) $parts['client_data_json'][0],
            'signature' => (string) $parts['signature'][0],
        ];

        if (! $user->passkeys()->where('credential_id', $assertion['credential_id'])->exists()) {
            $this->refuse($user, $audited, 'not_your_passkey', __('That passkey is not one of yours.'));
        }

        return $assertion;
    }

    /**
     * Records a refusal by the signer (or a signer that did not answer) and turns it into a
     * validation error for the page.
     */
    public function refused(User $user, Model $audited, OperationSignRefusedException|OperationSignerUnavailableException $exception): never
    {
        $reason = $exception instanceof OperationSignRefusedException ? $exception->reason : 'signer_unreachable';

        $this->refuse($user, $audited, $reason, $exception instanceof OperationSignRefusedException
            ? __('The operation signer refused the confirmation (:reason).', ['reason' => $reason])
            : __('The operation signer is not reachable. Try again once it runs.'));
    }

    /**
     * The base64url credential IDs of $user's passkeys that are on the signer's list.
     *
     * @return list<string>
     */
    public function acceptedCredentials(User $user): array
    {
        try {
            $listed = array_column($this->signer->passkeys(), 'credential_id');
        } catch (OperationSignerUnavailableException) {
            throw ValidationException::withMessages(['passkey' => __('The operation signer is not reachable. Try again once it runs.')]);
        }

        $accepted = [];

        foreach ($user->passkeys()->pluck('credential_id') as $id) {
            if (is_string($id) && in_array(bin2hex((string) Base64Url::decode($id)), $listed, true)) {
                $accepted[] = $id;
            }
        }

        return $accepted;
    }

    private function refuse(User $user, Model $audited, string $reason, string $message): never
    {
        AuditEvent::record($audited, 'passkey_confirmation.refused', $user, null, ['reason' => $reason]);

        throw ValidationException::withMessages(['passkey' => $message]);
    }
}
