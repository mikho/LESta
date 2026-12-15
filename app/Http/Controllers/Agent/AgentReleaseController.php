<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\NodeAgentUpgrade;
use App\Services\AgentUpgrade\AgentRelease;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Hands the signed agent release (manifest, manifest.sig, binary) to the node an upgrade was
 * requested for (see UpgradeNodeAgent). The one-time token in the Authorization header (so it stays
 * out of access logs) is the only credential, and it works while the token is valid and the release
 * is still the one the upgrade was requested for. The node verifies the signature, size and sha256
 * itself before installing anything.
 */
class AgentReleaseController extends Controller
{
    public function show(Request $request, string $file): BinaryFileResponse
    {
        $token = (string) $request->bearerToken();

        abort_if(preg_match('/^[0-9a-f]{64}\z/', $token) !== 1, 404);

        $upgrade = NodeAgentUpgrade::query()
            ->where('token_hash', NodeAgentUpgrade::hashToken($token))
            ->where('expires_at', '>', now())
            ->first();

        $release = AgentRelease::current();

        abort_if($upgrade === null || $release === null || $release->sha256() !== $upgrade->sha256 || $release->version() !== $upgrade->to_version, 404);

        $path = match ($file) {
            'manifest' => $release->manifestPath,
            'manifest.sig' => $release->signaturePath,
            default => $release->binaryPath,
        };

        if ($file === 'binary') {
            $upgrade->forceFill(['downloaded_at' => now()])->save();
        }

        return response()->file($path, ['Content-Type' => 'application/octet-stream']);
    }
}
