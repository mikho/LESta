<?php

use App\Models\Account;
use App\Models\AccountNodeIdentity;
use App\Models\ApiToken;
use App\Models\IpAllocation;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\OperationHandout;
use App\Models\Package;
use App\Models\ProvisioningOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Browser Tests
|--------------------------------------------------------------------------
|
| Browser tests (tests/Browser/) require Playwright: run
| `npm install playwright && npx playwright install` locally, then opt them
| into a test run (e.g. `vendor/bin/pest tests/Browser`). They are not part
| of the default test suite in phpunit.xml, see the Phase 2 plan's own note
| about CI needing a browser-binary setup step first.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Browser');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * An account owner whose account can place resources on one node, with an API token holding
 * $abilities: the setup every API write test shares.
 *
 * @param  list<string>  $abilities
 * @param  list<string>  $capabilities  the node's capabilities
 * @param  array<string, int>  $limits  the account package's limits
 * @return array{0: Account, 1: ApiToken, 2: array<string, string>, 3: Node}
 */
function apiWriteOwner(array $abilities, array $capabilities, array $limits): array
{
    $package = Package::factory();

    foreach ($limits as $resource => $limit) {
        $package = $package->withLimit($resource, $limit);
    }

    $account = Account::factory()->for($package)->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $node = Node::factory()->create();

    foreach ($capabilities as $capability) {
        NodeCapability::factory()->for($node)->create(['capability' => $capability]);
    }

    IpAllocation::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($account)->for($node)->create(['system_username' => 'lesta-t'.$account->id]);

    $plaintext = ApiToken::PREFIX.'write'.fake()->unique()->numerify('########');
    $token = ApiToken::factory()->for($owner)->withPlaintext($plaintext)->create(['abilities' => $abilities]);

    return [$account, $token, ['Authorization' => 'Bearer '.$plaintext], $node];
}

/**
 * The envelope inside each signed operation a test panel handed out. The fake signer
 * (FakeOperationSigner) wraps the envelope it describes in base64 without a real signature.
 *
 * @param  list<array{signed: string, key_id: int, signature: string}>  $signedOperations
 * @return list<array<string, mixed>>
 */
function signedEnvelopes(array $signedOperations): array
{
    return array_map(
        fn (array $signed): array => json_decode(base64_decode($signed['signed']), true, flags: JSON_THROW_ON_ERROR),
        $signedOperations,
    );
}

/**
 * A result key pair for tests: the seed is 32 bytes of $byte (agent/internal/applier's tests use 9s).
 */
function resultKeyPair(string $byte = "\x09"): string
{
    return sodium_crypto_sign_seed_keypair(str_repeat($byte, SODIUM_CRYPTO_SIGN_SEEDBYTES));
}

/**
 * A result for $operation as its node's applier signs it: the operation is first recorded as
 * handed out (unless $overrides names an operation_id), and the node gets the public half of
 * $keyPair as its result key when it has none.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{signed: string, signature: string}
 */
function signedResult(ProvisioningOperation $operation, array $overrides = [], ?string $keyPair = null): array
{
    $keyPair ??= resultKeyPair();
    $node = Node::query()->findOrFail($operation->node_id);

    if ($node->result_public_key === null) {
        $node->forceFill(['result_public_key' => bin2hex(sodium_crypto_sign_publickey($keyPair))])->save();
    }

    if (! array_key_exists('operation_id', $overrides)) {
        $overrides['operation_id'] = OperationHandout::create([
            'operation_id' => bin2hex(random_bytes(16)),
            'provisioning_operation_id' => $operation->id,
            'node_id' => $node->id,
            'expires_at' => now()->addMinutes(5),
        ])->operation_id;
    }

    $envelope = json_encode(array_merge([
        'protocol_version' => '2',
        'capability' => $operation->capability,
        'resource_id' => $operation->resource_id,
        'idempotency_key' => $operation->idempotency_key,
        'correlation_id' => $operation->correlation_id,
        'node_id' => $node->uuid,
        'status' => 'applied',
        'observed_state_version' => $operation->desired_state_version,
        'observed_state_digest' => 'sha256:'.hash('sha256', 'result'),
        'generation_id' => 'generation-1',
        'errors' => [],
        'completed_at' => now()->utc()->format('Y-m-d\\TH:i:s\\Z'),
    ], $overrides), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    return [
        'signed' => base64_encode($envelope),
        'signature' => base64_encode(sodium_crypto_sign_detached("lesta/result/v1\0".$envelope, sodium_crypto_sign_secretkey($keyPair))),
    ];
}
