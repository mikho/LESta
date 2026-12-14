<?php

use App\Actions\Provisioning\SignsOperationsForNode;
use App\Contracts\OperationSigner;
use App\Enums\ProvisioningStatus;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeAdminGrant;
use App\Models\OperationHandout;
use App\Models\ProvisioningOperation;
use App\Models\User;
use App\Services\Provisioning\OperationConfirmation;
use App\Services\Provisioning\SignerPasskey;
use App\Support\Base64Url;
use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\UnsignedIntegerObject;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passkeys\Passkey;

/**
 * A COSE key as a browser registers it: kty, alg and the key's own parameters.
 *
 * @param  array<int, int|string>  $parameters
 */
function coseKey(int $kty, int $alg, array $parameters): string
{
    $integer = fn (int $value) => $value < 0 ? NegativeIntegerObject::create($value) : UnsignedIntegerObject::create($value);

    $map = MapObject::create()->add($integer(1), $integer($kty))->add($integer(3), $integer($alg));

    foreach ($parameters as $label => $value) {
        $map->add($integer($label), is_int($value) ? $integer($value) : ByteStringObject::create($value));
    }

    return (string) $map;
}

/**
 * An ES256 passkey of $user, as laravel/passkeys stores one.
 */
function es256Passkey(User $user, ?string $credentialId = null): Passkey
{
    $details = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']));

    return $user->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => Base64Url::encode($credentialId ?? random_bytes(16)),
        'credential' => ['credentialPublicKey' => Base64Url::encode(coseKey(2, -7, [-1 => 1, -2 => str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT), -3 => str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)]))],
    ]);
}

/**
 * An assertion as @laravel/passkeys' verify() posts it; the fake signer checks only whose it is.
 *
 * @return array{credential: array<string, mixed>}
 */
function passkeyAnswer(Passkey $passkey): array
{
    return ['credential' => [
        'id' => $passkey->credential_id,
        'rawId' => $passkey->credential_id,
        'type' => 'public-key',
        'response' => [
            'authenticatorData' => Base64Url::encode(random_bytes(37)),
            'clientDataJSON' => Base64Url::encode('{"type":"webauthn.get"}'),
            'signature' => Base64Url::encode(random_bytes(70)),
        ],
    ]];
}

beforeEach(function () {
    // As in production: the operation waits Dispatched for the node, which the fake provisioner
    // would complete at once.
    config(['provisioning.driver' => 'daemon']);
    session(['auth.password_confirmed_at' => time()]);
});

function confirmationSigner(): OperationSigner
{
    return app(OperationSigner::class);
}

/**
 * A provider admin with a passkey the signer accepts, and an ssh-open operation waiting for them.
 *
 * @return array{User, Passkey, Node, ProvisioningOperation}
 */
function awaitingSshOpen(): array
{
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $passkey = es256Passkey($admin);
    confirmationSigner()->listPasskey($passkey->credential_id);
    $node = Node::factory()->create();

    test()->actingAs($admin)->put(route('nodes.ssh-access.update', $node), ['open' => true])->assertRedirect();

    return [$admin, $passkey, $node, ProvisioningOperation::query()->where('capability', 'node.ssh-access.v1')->sole()];
}

test('the panel and the signer agree on which operations need a confirmation', function () {
    $vectors = json_decode(file_get_contents(base_path('docs/protocol/confirmation-vectors.json')), true, flags: JSON_THROW_ON_ERROR);

    foreach ($vectors['cases'] as $case) {
        expect(OperationConfirmation::needed($case['capability'], $case['operation'], $case['payload']))
            ->toBe($case['needs_confirmation'], json_encode($case));
    }
});

test('an operation that needs a confirmation waits, flashes the confirmation, and is never sent to the signer unconfirmed', function () {
    [, , $node, $operation] = awaitingSshOpen();

    expect($operation->confirmation_required)->toBeTrue()
        ->and($operation->awaitsConfirmation())->toBeTrue()
        ->and(session('inertia.flash_data')['confirmOperation'] ?? null)->toBe(['key' => $operation->idempotency_key, 'capability' => 'node.ssh-access.v1', 'operation' => 'update']);

    $handedOut = app(SignsOperationsForNode::class)->handle($node, [$operation->fresh()]);

    expect($handedOut)->toBe(['signed' => [], 'unsigned' => []])
        ->and(confirmationSigner()->signed)->toBe([]);
});

test('closing ssh needs no confirmation', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $node = Node::factory()->create();

    $this->actingAs($admin)->put(route('nodes.ssh-access.update', $node), ['open' => false])->assertRedirect();

    expect(ProvisioningOperation::query()->sole()->confirmation_required)->toBeFalse();
});

test('an operation that needs a confirmation has its deadline before the queue dispatches it, so it can be confirmed at once', function () {
    Queue::fake();
    $this->freezeSecond();

    [, , , $operation] = awaitingSshOpen();

    expect($operation->status)->toBe(ProvisioningStatus::Pending)
        ->and($operation->deadline?->equalTo(now()->addMinutes(config('provisioning.confirmation_deadline_minutes'))))->toBeTrue();

    $this->getJson(route('operations.confirmation.options', $operation))->assertOk();
});

test('a provider admin confirms with a passkey the signer accepts, and the node gets that signature', function () {
    [$admin, $passkey, $node, $operation] = awaitingSshOpen();

    $options = $this->getJson(route('operations.confirmation.options', $operation))->assertOk()->json('options');

    expect($options['allowCredentials'])->toBe([['type' => 'public-key', 'id' => $passkey->credential_id]])
        ->and($options['userVerification'])->toBe('required')
        ->and($options['challenge'])->toBeString();

    $this->postJson(route('operations.confirmation.store', $operation), passkeyAnswer($passkey))
        ->assertOk()
        ->assertJson(['redirect' => route('nodes.edit', $node)]);

    $handout = OperationHandout::query()->where('provisioning_operation_id', $operation->id)->sole();

    expect($handout->signed)->not->toBeNull()
        ->and($handout->confirmed_by)->toBe(SignerPasskey::name($passkey))
        ->and($handout->confirmed_by_user_id)->toBe($admin->id)
        ->and($handout->delivered_at)->toBeNull()
        ->and($operation->fresh()->awaitsConfirmation())->toBeFalse()
        ->and(AuditEvent::where('action', 'operation.confirmed')->where('auditable_id', $operation->id)->exists())->toBeTrue();

    $handedOut = app(SignsOperationsForNode::class)->handle($node, [$operation->fresh()])['signed'];

    expect($handedOut)->toBe([$handout->signed])
        ->and(signedEnvelopes($handedOut)[0]['idempotency_key'])->toBe($operation->idempotency_key)
        ->and($handout->fresh()->delivered_at)->not->toBeNull();

    $this->getJson(route('operations.confirmation.options', $operation))->assertUnprocessable()->assertJsonValidationErrors('passkey');
});

test('an answer without a challenge from this session is refused, and a challenge answers once', function () {
    [, $passkey, , $operation] = awaitingSshOpen();

    $this->postJson(route('operations.confirmation.store', $operation), passkeyAnswer($passkey))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('passkey');

    expect(AuditEvent::where('action', 'passkey_confirmation.refused')->sole()->metadata)->toBe(['reason' => 'no_challenge']);

    $this->getJson(route('operations.confirmation.options', $operation))->assertOk();
    confirmationSigner()->passkeys = [];

    // The signer refuses this one, and the challenge is used up all the same.
    $this->postJson(route('operations.confirmation.store', $operation), passkeyAnswer($passkey))->assertUnprocessable();
    confirmationSigner()->listPasskey($passkey->credential_id);
    $this->postJson(route('operations.confirmation.store', $operation), passkeyAnswer($passkey))->assertUnprocessable();

    expect(OperationHandout::query()->exists())->toBeFalse()
        ->and(AuditEvent::where('action', 'passkey_confirmation.refused')->pluck('metadata')->pluck('reason')->all())
        ->toBe(['no_challenge', 'confirmation_invalid', 'no_challenge']);
});

test('another user\'s passkey cannot answer', function () {
    [, , , $operation] = awaitingSshOpen();
    $other = es256Passkey(User::factory()->create());
    confirmationSigner()->listPasskey($other->credential_id);

    $this->getJson(route('operations.confirmation.options', $operation))->assertOk();
    $this->postJson(route('operations.confirmation.store', $operation), passkeyAnswer($other))->assertUnprocessable();

    expect(AuditEvent::where('action', 'passkey_confirmation.refused')->sole()->metadata)->toBe(['reason' => 'not_your_passkey'])
        ->and(confirmationSigner()->confirmations)->toBe([]);
});

test('an answer that is not base64url or too large is refused before the signer sees it', function (string $part, string $value) {
    [, $passkey, , $operation] = awaitingSshOpen();
    $answer = passkeyAnswer($passkey);

    if ($part === 'id') {
        $answer['credential']['id'] = $value;
    } else {
        $answer['credential']['response'][$part] = $value;
    }

    $this->getJson(route('operations.confirmation.options', $operation))->assertOk();
    $this->postJson(route('operations.confirmation.store', $operation), $answer)->assertUnprocessable();

    expect(AuditEvent::where('action', 'passkey_confirmation.refused')->sole()->metadata)->toBe(['reason' => 'malformed'])
        ->and(confirmationSigner()->confirmations)->toBe([]);
})->with([
    'padded id' => ['id', 'AAAA='],
    'standard base64' => ['signature', 'ab+/'],
    'oversized client data' => ['clientDataJSON', Base64Url::encode(str_repeat('a', 1025))],
    'empty authenticator data' => ['authenticatorData', ''],
]);

test('without a passkey the signer accepts there is nothing to confirm with', function () {
    [, , , $operation] = awaitingSshOpen();
    confirmationSigner()->passkeys = [];

    $this->getJson(route('operations.confirmation.options', $operation))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['passkey' => 'Security page']);
});

test('only a provider admin who may update the node confirms', function () {
    [, , $node, $operation] = awaitingSshOpen();

    $grantee = User::factory()->create();
    NodeAdminGrant::factory()->create(['node_id' => $node->id, 'user_id' => $grantee->id]);
    expect($grantee->can('update', $node))->toBeTrue();
    $owner = Membership::factory()->owner()->create()->user;

    foreach ([$grantee, $owner] as $user) {
        $passkey = es256Passkey($user);
        confirmationSigner()->listPasskey($passkey->credential_id);

        $this->actingAs($user)->getJson(route('operations.confirmation.options', $operation))->assertForbidden();
        $this->actingAs($user)->postJson(route('operations.confirmation.store', $operation), passkeyAnswer($passkey))->assertForbidden();
    }

    expect(OperationHandout::query()->exists())->toBeFalse();
});

test('the node page lists what waits for a confirmation, for provider admins', function () {
    [$admin, , $node, $operation] = awaitingSshOpen();

    $this->actingAs($admin)->get(route('nodes.edit', $node))
        ->assertInertia(fn (Assert $page) => $page
            ->where('awaitingConfirmation.0.key', $operation->idempotency_key)
            ->where('awaitingConfirmation.0.capability', 'node.ssh-access.v1')
            ->has('awaitingConfirmation', 1));
});

test('an unconfirmed operation fails after the confirmation deadline', function () {
    [, , , $operation] = awaitingSshOpen();

    expect($operation->fresh()->deadline->diffInMinutes(now(), true))->toBeGreaterThan(29);
});

test('a passkey is added to the signer and removed again, each confirmed with one it accepts', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $first = es256Passkey($admin);
    $second = es256Passkey($admin);
    confirmationSigner()->listPasskey($first->credential_id);

    $this->actingAs($admin)->getJson(route('signer-passkeys.options', [$second, 'add']))->assertOk();
    $this->postJson(route('signer-passkeys.store', [$second, 'add']), passkeyAnswer($first))->assertOk();

    expect(array_column(confirmationSigner()->passkeys, 'name'))->toBe([SignerPasskey::name($first), SignerPasskey::name($second)])
        ->and(AuditEvent::where('action', 'signer_passkey.added')->sole()->metadata)
        ->toBe(['name' => SignerPasskey::name($second), 'confirmed_with' => SignerPasskey::name($first)]);

    $this->actingAs($admin)->get(route('security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canManageSignerPasskeys', true)
            ->where('signerReachable', true)
            ->where('passkeys.0.on_signer', true)
            ->where('passkeys.1.on_signer', true));

    // Deleting a passkey the signer still accepts is refused.
    $this->delete(route('passkey.destroy', $first))->assertSessionHasErrors('passkey');
    expect($first->fresh())->not->toBeNull();

    $this->getJson(route('signer-passkeys.options', [$first, 'remove']))->assertOk();
    $this->postJson(route('signer-passkeys.store', [$first, 'remove']), passkeyAnswer($second))->assertOk();

    expect(array_column(confirmationSigner()->passkeys, 'name'))->toBe([SignerPasskey::name($second)]);

    $this->delete(route('passkey.destroy', $first))->assertSessionHasNoErrors();
    expect($first->fresh())->toBeNull();
});

test('a passkey cannot be deleted while the signer is not reachable', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $passkey = es256Passkey($admin);
    confirmationSigner()->unavailable = true;

    $this->actingAs($admin)->delete(route('passkey.destroy', $passkey))->assertSessionHasErrors('passkey');

    expect($passkey->fresh())->not->toBeNull();
});

test('only a provider admin changes the signer\'s passkeys, and only their own', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $listed = es256Passkey($admin);
    confirmationSigner()->listPasskey($listed->credential_id);
    $someoneElses = es256Passkey(Membership::factory()->providerAdmin()->create()->user);
    $member = Membership::factory()->owner()->create()->user;
    $own = es256Passkey($member);

    $this->actingAs($admin)->getJson(route('signer-passkeys.options', [$someoneElses, 'add']))->assertForbidden();
    $this->actingAs($member)->getJson(route('signer-passkeys.options', [$own, 'add']))->assertForbidden();
});

test('the signer\'s raw form is taken out of ES256, EdDSA and RS256 keys', function () {
    $user = User::factory()->create();
    $ec = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']));
    $rsa = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]));
    $ed = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());

    $make = fn (string $cose): Passkey => $user->passkeys()->make([
        'name' => 'Key',
        'credential_id' => Base64Url::encode("\x01\x02\x03"),
        'credential' => ['credentialPublicKey' => Base64Url::encode($cose)],
    ]);

    expect(SignerPasskey::from($make(coseKey(2, -7, [-1 => 1, -2 => str_pad($ec['ec']['x'], 32, "\0", STR_PAD_LEFT), -3 => str_pad($ec['ec']['y'], 32, "\0", STR_PAD_LEFT)]))))
        ->toBe(['credential_id' => '010203', 'algorithm' => -7, 'public_key' => '04'.bin2hex(str_pad($ec['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['ec']['y'], 32, "\0", STR_PAD_LEFT))])
        ->and(SignerPasskey::from($make(coseKey(1, -8, [-1 => 6, -2 => $ed]))))
        ->toBe(['credential_id' => '010203', 'algorithm' => -8, 'public_key' => bin2hex($ed)])
        ->and(SignerPasskey::from($make(coseKey(3, -257, [-1 => $rsa['rsa']['n'], -2 => $rsa['rsa']['e']]))))
        ->toBe(['credential_id' => '010203', 'algorithm' => -257, 'public_key' => bin2hex(ltrim($rsa['rsa']['n'], "\0")), 'exponent' => '010001'])
        ->and(fn () => SignerPasskey::from($make(coseKey(2, -35, [-1 => 2, -2 => str_repeat("\1", 48), -3 => str_repeat("\1", 48)]))))
        ->toThrow(InvalidArgumentException::class);
});

test('lesta:passkey:export prints the file lesta-signer passkey add reads', function () {
    $user = User::factory()->create(['email' => 'admin@example.test']);
    $passkey = es256Passkey($user, "\xAA\xBB");
    $form = SignerPasskey::from($passkey);

    $this->artisan('lesta:passkey:export', ['passkey' => (string) $passkey->id])
        ->expectsOutput('credential_id=aabb')
        ->expectsOutput('algorithm=-7')
        ->expectsOutput('public_key='.$form['public_key'])
        ->assertSuccessful();

    $this->artisan('lesta:passkey:export')->expectsOutputToContain('admin@example.test')->assertSuccessful();
    $this->artisan('lesta:passkey:export', ['passkey' => '999999'])->assertFailed();
});
