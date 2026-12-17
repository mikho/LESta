<?php

use AcmePhp\Core\AcmeClient;
use AcmePhp\Core\Exception\Protocol\ChallengeTimedOutException;
use AcmePhp\Core\Protocol\AuthorizationChallenge;
use AcmePhp\Core\Protocol\CertificateOrder;
use AcmePhp\Ssl\Certificate;
use AcmePhp\Ssl\CertificateRequest;
use AcmePhp\Ssl\CertificateResponse;
use App\Actions\Acme\EnsuresAcmeAccountExists;
use App\Contracts\Provisioner;
use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Enums\SslMode;
use App\Jobs\IssueAcmeCertificate;
use App\Jobs\UpdateWebCapabilityCertificate;
use App\Models\AcmeAccount;
use App\Models\IpAllocation;
use App\Models\Node;
use App\Models\ProvisioningOperation;
use App\Models\WebDomain;
use App\Services\Acme\AcmeClientFactory;
use App\Services\Provisioning\DaemonProvisioner;
use App\Services\Provisioning\ProvisioningResult;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\MockInterface;

/*
|--------------------------------------------------------------------------
| An order never waits inside a worker
|--------------------------------------------------------------------------
|
| Each run does one step and puts the job back in the queue while the node or
| the certificate authority has not answered. The authority is a mock here and
| the provisioner is the production one, which never answers at once.
|
*/

beforeEach(function () {
    RateLimiter::clear('acme-issuance');

    $node = Node::factory()->create();
    $this->webDomain = WebDomain::factory()->for($node)->for(IpAllocation::factory()->for($node))->create([
        'domain' => 'order.example.test',
        'ssl_mode' => SslMode::LetsEncrypt,
        'certificate_issued_at' => null,
    ]);
    RateLimiter::clear('acme-issuance:account:'.$this->webDomain->account_id);

    $this->challenge = new AuthorizationChallenge('order.example.test', 'pending', 'http-01', 'https://ca.test/chall/1', 'token-1', 'token-1.thumbprint');
    $this->client = Mockery::mock(AcmeClient::class);
    $this->client->shouldReceive('requestOrder')->andReturn(new CertificateOrder(['order.example.test' => [$this->challenge]], 'https://ca.test/order/1', 'pending'));

    $account = AcmeAccount::factory()->create();
    $this->mock(EnsuresAcmeAccountExists::class, fn (MockInterface $mock) => $mock->shouldReceive('handle')->andReturn($account));
    $this->mock(AcmeClientFactory::class, fn (MockInterface $mock) => $mock->shouldReceive('forAccount')->andReturn($this->client));

    // One run of the job, as the queue worker would make it.
    $this->run = function (): IssueAcmeCertificate {
        $job = (new IssueAcmeCertificate($this->webDomain))->withFakeQueueInteractions();
        $job->handle(app(EnsuresAcmeAccountExists::class), app(AcmeClientFactory::class), new DaemonProvisioner);

        return $job;
    };

    $this->challengeOperations = fn (ProvisioningVerb $verb) => ProvisioningOperation::query()
        ->where('provisionable_id', $this->webDomain->id)
        ->where('capability', 'tls.acme.v1')
        ->where('operation', $verb)
        ->get();

    // Takes the order through to the finalize request, the authority answering with $certificateFor's certificate.
    $this->finalizeWith = function (Closure $certificateFor): void {
        ($this->run)();
        ($this->challengeOperations)(ProvisioningVerb::Create)->sole()->update(['status' => ProvisioningStatus::Applied, 'completed_at' => now()]);
        $this->client->shouldReceive('challengeAuthorization')->andReturn([]);
        $this->client->shouldReceive('reloadOrder')->andReturn(new CertificateOrder([], 'https://ca.test/order/1', 'ready'));
        $this->client->shouldReceive('finalizeOrder')->andReturnUsing(fn (CertificateOrder $order, CertificateRequest $csr) => new CertificateResponse($csr, new Certificate($certificateFor($csr->getKeyPair()->getPrivateKey()->getPEM()))));
    };
});

/** A self-signed certificate for order.example.test made with the given private key. */
function selfSignedCertificateFor(string $privateKeyPem): string
{
    $key = openssl_pkey_get_private($privateKeyPem);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['CN' => 'order.example.test'], $key), null, $key, 90), $pem);

    return $pem;
}

test('a run that waits for the node goes back in the queue and keeps the order encrypted on the domain', function () {
    $job = ($this->run)();

    $job->assertReleased(delay: 2);

    $webDomain = $this->webDomain->fresh();
    expect($webDomain->acme_order_state['phase'])->toBe('staging')
        ->and($webDomain->last_certificate_error)->toBeNull()
        ->and(($this->challengeOperations)(ProvisioningVerb::Create))->toHaveCount(1)
        ->and($webDomain->toArray())->not->toHaveKey('acme_order_state')
        ->and(DB::table('web_domains')->where('id', $webDomain->id)->value('acme_order_state'))->not->toContain('token-1');
});

test('while the authority validates the job goes back in the queue, and past the timeout the order fails and its challenge is removed', function () {
    ($this->run)();
    ($this->challengeOperations)(ProvisioningVerb::Create)->sole()->update(['status' => ProvisioningStatus::Applied, 'completed_at' => now()]);
    $this->client->shouldReceive('challengeAuthorization')->once()->andThrow(new ChallengeTimedOutException(['status' => 'pending']));
    $this->client->shouldReceive('reloadAuthorization')->andReturn($this->challenge);

    $validating = ($this->run)();

    $validating->assertReleased(delay: 3);
    expect($this->webDomain->fresh()->acme_order_state['phase'])->toBe('validating');

    $this->travel((int) config('acme.challenge_timeout') + 1)->seconds();
    $late = ($this->run)();

    $late->assertNotReleased();
    $webDomain = $this->webDomain->fresh();
    expect($webDomain->last_certificate_error)->toContain('did not validate the challenge within')
        ->and($webDomain->acme_order_state)->toBeNull()
        ->and(($this->challengeOperations)(ProvisioningVerb::Delete))->toHaveCount(1);
});

test('a job the queue gives up ends its order and removes the challenge', function () {
    $job = ($this->run)();

    $job->failed(new RuntimeException('killed at its timeout'));

    $webDomain = $this->webDomain->fresh();
    expect($webDomain->acme_order_state)->toBeNull()
        ->and($webDomain->last_certificate_error)->toContain('killed at its timeout')
        ->and(($this->challengeOperations)(ProvisioningVerb::Delete))->toHaveCount(1);
});

test('a domain taken off Let\'s Encrypt during an order drops the order', function () {
    ($this->run)();
    $this->webDomain->update(['ssl_mode' => SslMode::None]);

    $job = ($this->run)();

    $job->assertNotReleased();
    $webDomain = $this->webDomain->fresh();
    expect($webDomain->acme_order_state)->toBeNull()
        ->and($webDomain->last_certificate_error)->toBeNull()
        ->and(($this->challengeOperations)(ProvisioningVerb::Delete))->toHaveCount(1);
});

test('a second job for the domain is refused for as long as the first may live', function () {
    $lock = new UniqueLock(Cache::store());

    expect($lock->acquire(new IssueAcmeCertificate($this->webDomain)))->toBeTrue();

    $this->travel(6)->hours();

    expect($lock->acquire(new IssueAcmeCertificate($this->webDomain)))->toBeFalse();
});

test('a run while another run moves the order goes back in the queue and touches nothing', function () {
    Cache::lock('acme-order-run:'.$this->webDomain->id, 60)->get();

    $job = ($this->run)();

    $job->assertReleased(delay: 2);
    expect($this->webDomain->fresh()->acme_order_state)->toBeNull()
        ->and(ProvisioningOperation::query()->count())->toBe(0);
});

test('the order is recorded as staged before the node is asked to stage the challenge', function () {
    $provisioner = new class implements Provisioner
    {
        /** @var array<string, mixed>|null */
        public ?array $stateWhenAsked = null;

        public function apply(ProvisioningOperation $operation): ?ProvisioningResult
        {
            $this->stateWhenAsked = WebDomain::query()->findOrFail($operation->provisionable_id)->acme_order_state;

            return null;
        }
    };

    (new IssueAcmeCertificate($this->webDomain))->withFakeQueueInteractions()
        ->handle(app(EnsuresAcmeAccountExists::class), app(AcmeClientFactory::class), $provisioner);

    expect($provisioner->stateWhenAsked)->toMatchArray(['phase' => 'stage', 'staged' => true]);
});

test('a certificate that is not for the order\'s key is never installed', function () {
    $otherKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($otherKey, $otherKeyPem);
    ($this->finalizeWith)(fn (string $orderKeyPem): string => selfSignedCertificateFor($otherKeyPem));

    $job = ($this->run)();

    $job->assertNotReleased();
    $webDomain = $this->webDomain->fresh();
    expect($webDomain->last_certificate_error)->toContain('does not match the key')
        ->and($webDomain->certificate_issued_at)->toBeNull()
        ->and($webDomain->acme_order_state)->toBeNull()
        ->and(($this->challengeOperations)(ProvisioningVerb::Update))->toHaveCount(0)
        ->and(($this->challengeOperations)(ProvisioningVerb::Delete))->toHaveCount(1);
});

test('the install is waited for until its operation\'s deadline', function () {
    Bus::fake([UpdateWebCapabilityCertificate::class]);
    ($this->finalizeWith)(fn (string $orderKeyPem): string => selfSignedCertificateFor($orderKeyPem));

    ($this->run)()->assertReleased(delay: 2);
    expect($this->webDomain->fresh()->acme_order_state['phase'])->toBe('installing');

    $this->travel((int) config('acme.operation_timeout') + 30)->seconds();
    ($this->run)()->assertReleased(delay: 2);

    ($this->challengeOperations)(ProvisioningVerb::Update)->sole()->update(['status' => ProvisioningStatus::Applied, 'completed_at' => now()]);
    ($this->run)()->assertNotReleased();

    $webDomain = $this->webDomain->fresh();
    expect($webDomain->certificate_issued_at)->not->toBeNull()
        ->and($webDomain->last_certificate_error)->toBeNull()
        ->and($webDomain->acme_order_state)->toBeNull();
});
