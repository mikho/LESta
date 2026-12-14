<?php

namespace App\Services\AgentUpgrade;

use InvalidArgumentException;

/**
 * A signed agent release's manifest (agent/internal/release in the agent): fixed lines in a fixed
 * order, accepted only when the bytes are exactly the canonical text for their own fields. The node
 * decides whether to install a release; the panel reads the same manifest to show the release and
 * to refuse early one the node would refuse. Tested against docs/protocol/release-manifest-vectors.json.
 */
final readonly class ReleaseManifest
{
    public const string MAGIC = 'lesta-release-v1';

    public const int MAX_BYTES = 4096;

    public const int MAX_BINARY_BYTES = 64 * 1024 * 1024;

    public const string VERSION_PATTERN = '/^(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})$/D';

    private const array FIELDS = ['component', 'version', 'target', 'commit', 'file', 'size', 'sha256', 'release_keys'];

    /**
     * @param  list<string>  $releaseKeys
     */
    public function __construct(
        public string $component,
        public string $version,
        public string $target,
        public string $commit,
        public string $file,
        public int $size,
        public string $sha256,
        public array $releaseKeys,
    ) {}

    /**
     * @throws InvalidArgumentException when $raw is not a canonical manifest
     */
    public static function parse(string $raw): self
    {
        if (strlen($raw) > self::MAX_BYTES || ! str_ends_with($raw, "\n")) {
            throw new InvalidArgumentException('The manifest is larger than 4096 bytes or does not end with a line feed.');
        }

        $lines = explode("\n", substr($raw, 0, -1));

        if (count($lines) !== count(self::FIELDS) + 1 || $lines[0] !== self::MAGIC) {
            throw new InvalidArgumentException('The manifest must be lesta-release-v1 followed by exactly 8 lines.');
        }

        $values = [];

        foreach (self::FIELDS as $index => $name) {
            if (! str_starts_with($lines[$index + 1], $name.'=')) {
                throw new InvalidArgumentException("Line {$index} of the manifest must be {$name}=.");
            }

            $values[$name] = substr($lines[$index + 1], strlen($name) + 1);
        }

        $word = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';
        $keys = explode(',', $values['release_keys']);

        $valid = preg_match($word, $values['component']) === 1
            && preg_match(self::VERSION_PATTERN, $values['version']) === 1
            && preg_match($word, $values['target']) === 1
            && preg_match('/^[0-9a-f]{40}$/D', $values['commit']) === 1
            && preg_match($word, $values['file']) === 1
            && preg_match('/^[1-9][0-9]{0,8}$/D', $values['size']) === 1
            && (int) $values['size'] <= self::MAX_BINARY_BYTES
            && preg_match('/^[0-9a-f]{64}$/D', $values['sha256']) === 1
            && self::validKeys($keys);

        if (! $valid) {
            throw new InvalidArgumentException('The manifest has a field that is not valid.');
        }

        $manifest = new self($values['component'], $values['version'], $values['target'], $values['commit'], $values['file'], (int) $values['size'], $values['sha256'], $keys);

        if ($manifest->encode() !== $raw) {
            throw new InvalidArgumentException('The manifest is not in its canonical form.');
        }

        return $manifest;
    }

    /**
     * The manifest when $signature is a raw Ed25519 signature over $raw by one of $pinned (raw
     * 32-byte public keys).
     *
     * @param  list<string>  $pinned
     *
     * @throws InvalidArgumentException when it is not
     */
    public static function verify(string $raw, string $signature, array $pinned): self
    {
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new InvalidArgumentException('The manifest signature must be 64 bytes.');
        }

        $manifest = self::parse($raw);

        foreach ($pinned as $key) {
            if (strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && sodium_crypto_sign_verify_detached($signature, $raw, $key)) {
                return $manifest;
            }
        }

        throw new InvalidArgumentException('The manifest is not signed by a release key in .install/pins/release-keys.');
    }

    /**
     * A release keys file: 1 to 4 distinct lines of 64 lowercase hex digits, as raw keys. Empty
     * when the file lists none or is not in that form.
     *
     * @return list<string>
     */
    public static function readKeys(string $content): array
    {
        if (! str_ends_with($content, "\n")) {
            return [];
        }

        $keys = explode("\n", substr($content, 0, -1));

        return self::validKeys($keys) ? array_map(fn (string $key): string => (string) hex2bin($key), $keys) : [];
    }

    public function encode(): string
    {
        return implode("\n", [
            self::MAGIC,
            'component='.$this->component,
            'version='.$this->version,
            'target='.$this->target,
            'commit='.$this->commit,
            'file='.$this->file,
            'size='.$this->size,
            'sha256='.$this->sha256,
            'release_keys='.implode(',', $this->releaseKeys),
        ])."\n";
    }

    /**
     * @param  list<string>  $keys
     */
    private static function validKeys(array $keys): bool
    {
        if ($keys === [] || count($keys) > 4 || count(array_unique($keys)) !== count($keys)) {
            return false;
        }

        foreach ($keys as $key) {
            if (preg_match('/^[0-9a-f]{64}$/D', $key) !== 1) {
                return false;
            }
        }

        return true;
    }
}
