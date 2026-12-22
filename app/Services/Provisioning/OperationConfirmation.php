<?php

namespace App\Services\Provisioning;

/**
 * Which operations the operation signer signs only with an administrator's passkey confirmation.
 * The signer decides (agent/internal/catalog/confirm.go); this copy only tells the panel which
 * operations to hold until an administrator confirms them. Both are tested against
 * docs/protocol/confirmation-vectors.json.
 */
final class OperationConfirmation
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function needed(string $capability, string $operation, array $payload): bool
    {
        return match ($capability) {
            'node.service-uninstall.v1', 'node.operation-keys.v1' => true,
            // Installing a release; the observe that confirms a finished upgrade needs none.
            'node.agent-upgrade.v1' => $operation !== 'observe',
            // Opening port 22; closing takes access away. A case variant of "open" counts as opening (audit A-05).
            'node.ssh-access.v1' => ($payload['open'] ?? true) !== false || self::hasCaseVariantOf($payload, 'open'),
            // A whole-node restore; an account's own restore names the account.
            'backup.encrypted-artifacts.v1' => $operation === 'restore' && ($payload['account'] ?? null) === null,
            'web.nginx.v1', 'dns.bind9.v1', 'web.apache.v1', 'web.php-fpm.v1', 'tls.acme.v1',
            'node.service-control.v1', 'database.tenant.v1', 'scheduler.account-cron.v1',
            'system.account-identity.v1', 'mail.smtp-imap.v1', 'metrics.usage.v1', 'files.manager.v1' => false,
            default => true,
        };
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private static function hasCaseVariantOf(array $payload, string $key): bool
    {
        foreach (array_keys($payload) as $candidate) {
            if (is_string($candidate) && $candidate !== $key && strcasecmp($candidate, $key) === 0) {
                return true;
            }
        }

        return false;
    }
}
