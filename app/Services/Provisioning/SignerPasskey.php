<?php

namespace App\Services\Provisioning;

use App\Support\Base64Url;
use CBOR\Decoder;
use CBOR\Normalizable;
use CBOR\StringStream;
use Cose\Key\Ec2Key;
use Cose\Key\Key;
use Cose\Key\OkpKey;
use Cose\Key\RsaKey;
use InvalidArgumentException;
use Laravel\Passkeys\Passkey;
use Throwable;

/**
 * A panel passkey in the form the operation signer lists it (agent/internal/signer/passkeys.go):
 * the credential ID and the raw public key in hex, which the panel takes out of the COSE key the
 * browser registered. The signer has no CBOR parser and checks only the raw form.
 */
final class SignerPasskey
{
    /**
     * @return array{credential_id: string, algorithm: int, public_key: string, exponent?: string}
     *
     * @throws InvalidArgumentException when the passkey's key is not ES256 on P-256, EdDSA on Ed25519 or RS256
     */
    public static function from(Passkey $passkey): array
    {
        $credentialId = Base64Url::decode($passkey->credential_id);
        $cose = is_string($passkey->credential['credentialPublicKey'] ?? null) ? Base64Url::decode($passkey->credential['credentialPublicKey']) : null;

        if ($credentialId === null || $credentialId === '' || $cose === null) {
            throw new InvalidArgumentException('The passkey has no readable credential ID or public key.');
        }

        try {
            $decoded = Decoder::create()->decode(StringStream::create($cose));

            if (! $decoded instanceof Normalizable) {
                throw new InvalidArgumentException('The COSE key is not a CBOR map.');
            }

            $data = $decoded->normalize();

            if (! is_array($data)) {
                throw new InvalidArgumentException('The COSE key is not a CBOR map.');
            }

            $key = Key::createFromData($data);
            $algorithm = $key->alg();
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('The passkey\'s public key does not decode: '.$exception->getMessage());
        }

        $base = ['credential_id' => bin2hex($credentialId), 'algorithm' => $algorithm];

        return match (true) {
            $algorithm === -7 && $key instanceof Ec2Key && $key->curveId() === Ec2Key::CURVE_P256 => $base + ['public_key' => bin2hex("\x04".$key->x().$key->y())],
            $algorithm === -8 && $key instanceof OkpKey && $key->curveId() === OkpKey::CURVE_ED25519 => $base + ['public_key' => bin2hex($key->x())],
            $algorithm === -257 && $key instanceof RsaKey => $base + ['public_key' => bin2hex(ltrim($key->n(), "\0")), 'exponent' => bin2hex(ltrim($key->e(), "\0"))],
            default => throw new InvalidArgumentException("The signer takes ES256, EdDSA and RS256 passkeys; this one is algorithm {$algorithm}."),
        };
    }

    /**
     * The file "lesta-signer passkey add" reads: one key=value line each.
     */
    public static function exportText(Passkey $passkey): string
    {
        $lines = [];

        foreach (self::from($passkey) as $key => $value) {
            $lines[] = $key.'='.$value;
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * The name the signer gives the passkey: the first 16 bytes of SHA-256 of its credential ID.
     */
    public static function name(Passkey $passkey): string
    {
        return substr(hash('sha256', (string) Base64Url::decode($passkey->credential_id)), 0, 32);
    }
}
