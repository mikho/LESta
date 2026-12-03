<?php

namespace App\Services\Provisioning;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Exceptions\OperationSignRefusedException;
use App\Models\Node;
use App\Models\ProvisioningOperation;

/**
 * Talks to lesta-signer over its unix socket: one request per connection, each message a 4-byte
 * big-endian length and that many bytes of JSON (agent/internal/signer/server.go).
 */
final class UnixSocketOperationSigner implements OperationSigner
{
    /** The signer answers within its own five-second connection limit. */
    private const int TIMEOUT_SECONDS = 6;

    private const int MAX_RESPONSE_BYTES = 9 * 1024 * 1024;

    public function __construct(private readonly string $socketPath) {}

    public function sign(ProvisioningOperation $operation, Node $node): array
    {
        $payload = $operation->payload ?? [];

        $response = $this->call([
            'request' => 'sign_operation',
            'node_id' => $node->uuid,
            'capability' => $operation->capability,
            'operation' => $operation->operation->value,
            'resource_id' => $operation->resource_id,
            'desired_state_version' => $operation->desired_state_version,
            'idempotency_key' => $operation->idempotency_key,
            'correlation_id' => $operation->correlation_id,
            'deadline' => $operation->deadline?->utc()->format('Y-m-d\TH:i:s\Z'),
            // An empty payload is still a JSON object, never [].
            'payload' => $payload === [] ? new \stdClass : $payload,
        ]);

        $signed = $response['signed_operation'] ?? null;
        $operationId = $response['operation_id'] ?? null;
        $expiresAt = $response['expires_at'] ?? null;

        if (! is_array($signed) || ! is_string($signed['signed'] ?? null) || ! is_int($signed['key_id'] ?? null) || ! is_string($signed['signature'] ?? null)
            || ! is_string($operationId) || preg_match('/^[0-9a-f]{32}$/', $operationId) !== 1 || ! is_string($expiresAt)) {
            throw new OperationSignerUnavailableException('The operation signer answered without a signed operation.');
        }

        return ['signed' => $signed['signed'], 'key_id' => $signed['key_id'], 'signature' => $signed['signature'], 'operation_id' => $operationId, 'expires_at' => $expiresAt];
    }

    public function publicKeys(): string
    {
        $keys = $this->call(['request' => 'public_keys'])['keys'] ?? null;

        if (! is_array($keys) || $keys === []) {
            throw new OperationSignerUnavailableException('The operation signer answered without keys.');
        }

        $pinned = [];

        foreach ($keys as $key) {
            if (! is_array($key) || ! is_int($key['key_id'] ?? null) || ! is_string($key['public_key'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $key['public_key']) !== 1) {
                throw new OperationSignerUnavailableException('The operation signer answered with a malformed key.');
            }

            $pinned[] = $key['key_id'].':'.$key['public_key'];
        }

        return implode(',', $pinned);
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function call(array $request): array
    {
        $body = json_encode($request, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $socket = @stream_socket_client('unix://'.$this->socketPath, $errorCode, $errorMessage, self::TIMEOUT_SECONDS);

        if ($socket === false) {
            throw new OperationSignerUnavailableException("The operation signer is not reachable at {$this->socketPath}: {$errorMessage}");
        }

        try {
            stream_set_timeout($socket, self::TIMEOUT_SECONDS);

            if (fwrite($socket, pack('N', strlen($body)).$body) === false) {
                throw new OperationSignerUnavailableException('Sending to the operation signer failed.');
            }

            $header = unpack('N', $this->read($socket, 4));
            $length = is_array($header) && is_int($header[1] ?? null) ? $header[1] : 0;

            if ($length < 1 || $length > self::MAX_RESPONSE_BYTES) {
                throw new OperationSignerUnavailableException('The operation signer answered with a malformed frame.');
            }

            $response = json_decode($this->read($socket, $length), true);
        } finally {
            fclose($socket);
        }

        if (! is_array($response)) {
            throw new OperationSignerUnavailableException('The operation signer answered with malformed JSON.');
        }

        if (is_string($response['error'] ?? null) && $response['error'] !== '') {
            throw new OperationSignRefusedException($response['error'], is_string($response['message'] ?? null) ? $response['message'] : $response['error']);
        }

        return $response;
    }

    /**
     * @param  resource  $socket
     * @param  positive-int  $length
     */
    private function read($socket, int $length): string
    {
        $data = '';

        while (($missing = $length - strlen($data)) > 0) {
            $chunk = fread($socket, $missing);

            if ($chunk === false || $chunk === '') {
                throw new OperationSignerUnavailableException('The operation signer closed the connection without an answer.');
            }

            $data .= $chunk;
        }

        return $data;
    }
}
