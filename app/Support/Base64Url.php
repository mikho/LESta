<?php

namespace App\Support;

/**
 * Base64url without padding, as WebAuthn and the operation signer use it.
 */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * The bytes $encoded holds, or null when it is not base64url without padding.
     */
    public static function decode(string $encoded): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*\z/', $encoded) !== 1 || strlen($encoded) % 4 === 1) {
            return null;
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $decoded === false || self::encode($decoded) !== $encoded ? null : $decoded;
    }
}
