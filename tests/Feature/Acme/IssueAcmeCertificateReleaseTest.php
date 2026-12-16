<?php

use AcmePhp\Core\AcmeClient;
use AcmePhp\Core\Exception\Protocol\ChallengeTimedOutException;
use AcmePhp\Core\Protocol\AuthorizationChallenge;
use AcmePhp\Core\Protocol\CertificateOrder;
use App\Actions\Acme\EnsuresAcmeAccountExists;
use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Enums\SslMode;
use App\Jobs\IssueAcmeCertificate;
use App\Models\AcmeAccount;
use App\Models\IpAllocation;
use App\Models\Node;
use App\Models\ProvisioningOperation;
use App\Models\WebDomain;
use App\Services\Acme\AcmeClientFactory;
use App\Services\Provisioning\DaemonProvisioner;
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
});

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
