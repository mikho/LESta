<?php

namespace App\Services\AgentUpgrade;

use InvalidArgumentException;

/**
 * The signed agent release this control plane carries: agent/dist/lesta-agent-linux-amd64, its
 * manifest and the manifest's signature by an offline release key (build-agent-release.sh and
 * sign-agent-release.sh). It is offered only when the signature verifies against a key in
 * .install/pins/release-keys and the binary has the manifest's size and sha256, so the panel never
 * offers a release the node would refuse. The node checks all of it again; the panel only serves.
 */
final readonly class AgentRelease
{
    public const string ARTIFACT = 'lesta-agent-linux-amd64';

    public function __construct(
        public ReleaseManifest $manifest,
        public string $binaryPath,
        public string $manifestPath,
        public string $signaturePath,
    ) {}

    public static function current(): ?self
    {
        $release = self::inspect();

        return $release instanceof self ? $release : null;
    }

    /**
     * The release, or why there is none.
     */
    public static function inspect(): self|string
    {
        $dir = rtrim((string) config('provisioning.agent_release.dir'), '/');
        $binary = $dir.'/'.self::ARTIFACT;
        $manifestPath = $binary.'.manifest';
        $signaturePath = $manifestPath.'.sig';

        if (! is_file($binary) || ! is_file($manifestPath) || ! is_file($signaturePath)) {
            return __('This control plane carries no signed agent release. Build and sign one as the admin guide describes.');
        }

        $keys = ReleaseManifest::readKeys((string) @file_get_contents((string) config('provisioning.agent_release.keys')));

        if ($keys === []) {
            return __('.install/pins/release-keys lists no release key, so no release can be verified.');
        }

        try {
            $manifest = ReleaseManifest::verify((string) file_get_contents($manifestPath), (string) file_get_contents($signaturePath), $keys);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        if ($manifest->component !== 'agent' || $manifest->target !== 'linux-amd64' || $manifest->file !== self::ARTIFACT
            || filesize($binary) !== $manifest->size || hash_file('sha256', $binary) !== $manifest->sha256) {
            return __('The agent binary is not the one its signed manifest describes.');
        }

        return new self($manifest, $binary, $manifestPath, $signaturePath);
    }

    public function version(): string
    {
        return $this->manifest->version;
    }

    public function sha256(): string
    {
        return $this->manifest->sha256;
    }
}
