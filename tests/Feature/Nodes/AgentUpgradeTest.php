<?php

use App\Enums\ProvisioningStatus;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeAgentUpgrade;
use App\Models\ProvisioningOperation;
use App\Services\AgentUpgrade\AgentRelease;
use App\Services\AgentUpgrade\ReleaseManifest;

/**
 * Writes a release signed with a fresh release key into a temporary directory, pins that key, and
 * points the panel at both. $spoil may change the files after signing.
 *
 * @param  (callable(string $dir): void)|null  $spoil
 * @return array{dir: string, secret: string, manifest: ReleaseManifest}
 */
function signedRelease(string $version = '1.0.90', ?callable $spoil = null, bool $pin = true): array
{
    $dir = sys_get_temp_dir().'/lesta-release-'.bin2hex(random_bytes(6));
    mkdir($dir);

    $pair = sodium_crypto_sign_keypair();
    $public = bin2hex(sodium_crypto_sign_publickey($pair));
    $secret = sodium_crypto_sign_secretkey($pair);
    $binary = 'the agent binary '.$version;

    file_put_contents($dir.'/lesta-agent-linux-amd64', $binary);
    $manifest = new ReleaseManifest('agent', $version, 'linux-amd64', str_repeat('ab', 20), 'lesta-agent-linux-amd64', strlen($binary), hash('sha256', $binary), [$public]);
    file_put_contents($dir.'/lesta-agent-linux-amd64.manifest', $manifest->encode());
    file_put_contents($dir.'/lesta-agent-linux-amd64.manifest.sig', sodium_crypto_sign_detached($manifest->encode(), $secret));
    file_put_contents($dir.'/release-keys', $pin ? $public."\n" : '');

    if ($spoil !== null) {
        $spoil($dir);
    }

    config(['provisioning.agent_release' => ['dir' => $dir, 'keys' => $dir.'/release-keys']]);

    return ['dir' => $dir, 'secret' => $secret, 'manifest' => $manifest];
}

/**
 * @return array{version: string, sha256: string}
 */
function releaseInput(): array
{
    $release = AgentRelease::current();

    return ['version' => $release->version(), 'sha256' => $release->sha256()];
}

function upgradeOperation(NodeAgentUpgrade $upgrade): ProvisioningOperation
{
    return ProvisioningOperation::query()->where('provisionable_id', $upgrade->id)->where('provisionable_type', $upgrade->getMorphClass())->sole();
}

test('the release manifest vectors parse and verify exactly as the agent does', function () {
    $vectors = json_decode((string) file_get_contents(base_path('docs/protocol/release-manifest-vectors.json')), true);
    $pinned = [(string) hex2bin($vectors['public_key'])];

    foreach ($vectors['cases'] as $case) {
        try {
            $manifest = ReleaseManifest::verify($case['manifest'], (string) base64_decode($case['signature'], true), $pinned);
            $accepted = $manifest->component === $vectors['expect']['component'] && $manifest->version === $vectors['expect']['version']
                && $manifest->target === $vectors['expect']['target'] && $manifest->file === $vectors['expect']['file'];
        } catch (InvalidArgumentException) {
            $accepted = false;
        }

        expect($accepted)->toBe($case['valid'], $case['name']);
    }
});

test('a release keys file is read only in its exact form', function () {
    $a = str_repeat('a', 64);

    expect(ReleaseManifest::readKeys($a."\n"))->toHaveCount(1)
        ->and(ReleaseManifest::readKeys(''))->toBe([])
        ->and(ReleaseManifest::readKeys($a))->toBe([])
        ->and(ReleaseManifest::readKeys($a."\n".$a."\n"))->toBe([])
        ->and(ReleaseManifest::readKeys(strtoupper($a)."\n"))->toBe([]);
});

test('a release is offered only when it is signed by a pinned key and the binary matches', function (callable $spoil, bool $pin) {
    signedRelease('1.0.90', $spoil, $pin);

    expect(AgentRelease::current())->toBeNull()
        ->and(AgentRelease::inspect())->toBeString();
})->with([
    'no release key pinned' => [fn (string $dir) => null, false],
    'no signature' => [fn (string $dir) => unlink($dir.'/lesta-agent-linux-amd64.manifest.sig'), true],
    'manifest changed after signing' => [fn (string $dir) => file_put_contents($dir.'/lesta-agent-linux-amd64.manifest', str_replace('version=1.0.90', 'version=1.0.91', (string) file_get_contents($dir.'/lesta-agent-linux-amd64.manifest'))), true],
    'binary one byte longer' => [fn (string $dir) => file_put_contents($dir.'/lesta-agent-linux-amd64', 'x', FILE_APPEND), true],
    'signed by another key' => [fn (string $dir) => file_put_contents($dir.'/release-keys', str_repeat('c', 64)."\n"), true],
]);

test('an upgrade records an operation that names the release, not a signature, with a one-time download', function () {
    signedRelease();
    $node = Node::factory()->create(['agent_version' => '1.0.1']);
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)->post(route('nodes.agent-upgrade.store', $node), releaseInput())->assertRedirect()->assertSessionHasNoErrors();

    $upgrade = NodeAgentUpgrade::query()->sole();
    $operation = upgradeOperation($upgrade);

    expect($operation->capability)->toBe('node.agent-upgrade.v1')
        ->and($operation->operation->value)->toBe('update')
        ->and(array_keys($operation->payload))->toBe(['version', 'release_url', 'download_token'])
        ->and($operation->payload['version'])->toBe('1.0.90')
        ->and($operation->payload['release_url'])->toBe(url('agent/v1/agent-release'))
        ->and(NodeAgentUpgrade::hashToken($operation->payload['download_token']))->toBe($upgrade->token_hash)
        ->and($upgrade->from_version)->toBe('1.0.1')
        ->and($upgrade->sha256)->toBe(AgentRelease::current()->sha256())
        ->and(AuditEvent::where('action', 'node.agent_upgrade')->exists())->toBeTrue();
});

test('a release that changed since the dialog opened is refused', function () {
    signedRelease();
    $node = Node::factory()->create(['agent_version' => '1.0.1']);
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)->post(route('nodes.agent-upgrade.store', $node), ['version' => '1.0.89', 'sha256' => str_repeat('0', 64)])->assertSessionHasErrors('upgrade');

    expect(NodeAgentUpgrade::count())->toBe(0);
});

test('without a signed release, on the release already or with an upgrade under way a node is not upgradeable', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;

    signedRelease('1.0.90', null, false);
    $unsigned = Node::factory()->create(['agent_version' => '1.0.1']);
    $this->actingAs($admin)->getJson(route('nodes.agent-upgrade.show', $unsigned))->assertJsonPath('upgradeable', false)->assertJsonPath('release', null);
    $this->actingAs($admin)->post(route('nodes.agent-upgrade.store', $unsigned), ['version' => '1.0.90', 'sha256' => str_repeat('0', 64)])->assertSessionHasErrors('upgrade');

    signedRelease();
    $current = Node::factory()->create(['agent_version' => '1.0.90']);
    $this->actingAs($admin)->post(route('nodes.agent-upgrade.store', $current), releaseInput())->assertSessionHasErrors('upgrade');

    $busy = Node::factory()->create(['agent_version' => '1.0.1']);
    $this->actingAs($admin)->post(route('nodes.agent-upgrade.store', $busy), releaseInput())->assertSessionHasNoErrors();
    ProvisioningOperation::query()->where('node_id', $busy->id)->update(['status' => ProvisioningStatus::Pending]);
    $this->actingAs($admin)->post(route('nodes.agent-upgrade.store', $busy), releaseInput())->assertSessionHasErrors('upgrade');

    expect(NodeAgentUpgrade::count())->toBe(1);
});

test('someone who may not manage the node cannot upgrade it or see the release', function () {
    signedRelease();
    $node = Node::factory()->create(['agent_version' => '1.0.1']);
    $member = Membership::factory()->member()->create()->user;

    $this->actingAs($member)->post(route('nodes.agent-upgrade.store', $node), releaseInput())->assertForbidden();
    $this->actingAs($member)->getJson(route('nodes.agent-upgrade.show', $node))->assertForbidden();
});

test('the upgrade dialog shows the release version, commit and sha256', function () {
    signedRelease();
    $node = Node::factory()->create(['agent_version' => '1.0.1']);
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)->getJson(route('nodes.agent-upgrade.show', $node))
        ->assertOk()
        ->assertJsonPath('current_version', '1.0.1')
        ->assertJsonPath('release.version', '1.0.90')
        ->assertJsonPath('release.commit', str_repeat('ab', 20))
        ->assertJsonPath('release.sha256', AgentRelease::current()->sha256())
        ->assertJsonPath('upgradeable', true);
});

test('the node downloads manifest, signature and binary with its one-time token only while it is valid', function () {
    $release = signedRelease();
    $node = Node::factory()->create(['agent_version' => '1.0.1']);
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $this->actingAs($admin)->post(route('nodes.agent-upgrade.store', $node), releaseInput());

    $upgrade = NodeAgentUpgrade::query()->sole();
    $token = upgradeOperation($upgrade)->payload['download_token'];

    $this->get(route('agent.agent-release', ['file' => 'binary']))->assertNotFound();
    $this->withToken(str_repeat('a', 64))->get(route('agent.agent-release', ['file' => 'binary']))->assertNotFound();
    $this->withToken($token)->get('agent/v1/agent-release/other')->assertNotFound();

    $manifest = $this->withToken($token)->get(route('agent.agent-release', ['file' => 'manifest']))->assertOk();
    expect(file_get_contents($manifest->baseResponse->getFile()->getPathname()))->toBe($release['manifest']->encode())
        ->and($upgrade->refresh()->downloaded_at)->toBeNull();

    $signature = $this->withToken($token)->get(route('agent.agent-release', ['file' => 'manifest.sig']))->assertOk();
    expect(strlen((string) file_get_contents($signature->baseResponse->getFile()->getPathname())))->toBe(64);

    $binary = $this->withToken($token)->get(route('agent.agent-release', ['file' => 'binary']))->assertOk();
    expect(hash_file('sha256', $binary->baseResponse->getFile()->getPathname()))->toBe($upgrade->sha256)
        ->and($upgrade->refresh()->downloaded_at)->not->toBeNull();

    $this->travel(config('provisioning.confirmation_deadline_minutes') + 61)->minutes();
    $this->withToken($token)->get(route('agent.agent-release', ['file' => 'binary']))->assertNotFound();
});

test('a release replaced after the upgrade was requested is not served', function () {
    signedRelease();
    $node = Node::factory()->create(['agent_version' => '1.0.1']);
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $this->actingAs($admin)->post(route('nodes.agent-upgrade.store', $node), releaseInput());
    $token = upgradeOperation(NodeAgentUpgrade::query()->sole())->payload['download_token'];

    signedRelease('1.0.91');

    $this->withToken($token)->get(route('agent.agent-release', ['file' => 'manifest']))->assertNotFound();
});

test('the node page lists its latest upgrades with who asked and how they ended', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $node = Node::factory()->create();

    NodeAgentUpgrade::factory()->for($node)->create(['user_id' => $admin->id, 'from_version' => '1.0.1', 'to_version' => '1.0.90']);
    NodeAgentUpgrade::factory()->for(Node::factory())->create(['to_version' => '9.9.9']);

    $this->actingAs($admin)->get(route('nodes.edit', $node))
        ->assertInertia(fn ($page) => $page
            ->has('upgradeHistory', 1)
            ->where('upgradeHistory.0.from_version', '1.0.1')
            ->where('upgradeHistory.0.to_version', '1.0.90')
            ->where('upgradeHistory.0.requested_by', $admin->name)
            ->where('upgradeHistory.0.status', 'pending')
            ->missing('upgradeKeys'));
});
