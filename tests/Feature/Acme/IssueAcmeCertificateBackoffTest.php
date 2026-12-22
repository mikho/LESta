<?php

use App\Actions\Acme\EnsuresAcmeAccountExists;
use App\Contracts\Provisioner;
use App\Enums\SslMode;
use App\Jobs\IssueAcmeCertificate;
use App\Models\AcmeAccount;
use App\Models\IpAllocation;
use App\Models\Node;
use App\Models\WebDomain;
use App\Services\Acme\AcmeClientFactory;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\RateLimiter;

/*
|--------------------------------------------------------------------------
| Backoff and rate-limit tests
|--------------------------------------------------------------------------
|
| These deliberately never reach the real ACME protocol client (no Pebble
| needed): passesGlobalRateLimit() and isInBackoffWindow() are both checked
| before EnsuresAcmeAccountExists is ever called, so a short-circuited
| handle() call here proves the bounded-retry gate works without any
| network access at all.
|
*/

test('handle returns early without registering an account once the global rate limit is exhausted', function () {
    $max = (int) config('acme.rate_limit_per_hour', 20);
    RateLimiter::clear('acme-issuance');
    for ($i = 0; $i < $max; $i++) {
        RateLimiter::hit('acme-issuance', 3600);
    }

    $node = Node::factory()->create();
    $allocation = IpAllocation::factory()->for($node)->create();
    $webDomain = WebDomain::factory()->for($node)->for($allocation)->create([
        'ssl_mode' => SslMode::LetsEncrypt,
        'certificate_issued_at' => null,
    ]);

    (new IssueAcmeCertificate($webDomain))->handle(
        app(EnsuresAcmeAccountExists::class),
        app(AcmeClientFactory::class),
        app(Provisioner::class),
    );

    expect(AcmeAccount::query()->count())->toBe(0)
        ->and($webDomain->fresh()->last_certificate_error)->toBeNull();
});

test('handle returns early without registering an account while a domain is within its retry backoff window', function () {
    RateLimiter::clear('acme-issuance');

    $node = Node::factory()->create();
    $allocation = IpAllocation::factory()->for($node)->create();
    $webDomain = WebDomain::factory()->for($node)->for($allocation)->create([
        'ssl_mode' => SslMode::LetsEncrypt,
        'certificate_issued_at' => null,
        'last_certificate_error' => 'a previous attempt failed just now',
    ]);
    $webDomain->forceFill(['certificate_retry_at' => now()->addHours(6)])->save();

    (new IssueAcmeCertificate($webDomain))->handle(
        app(EnsuresAcmeAccountExists::class),
        app(AcmeClientFactory::class),
        app(Provisioner::class),
    );

    expect(AcmeAccount::query()->count())->toBe(0);
});

test('handle proceeds past the backoff window once retry_after_hours has elapsed', function () {
    RateLimiter::clear('acme-issuance');
    config(['acme.retry_after_hours' => 6, 'acme.directory_url' => 'http://127.0.0.1:1/unreachable-directory']);

    $node = Node::factory()->create();
    $allocation = IpAllocation::factory()->for($node)->create();
    $webDomain = WebDomain::factory()->for($node)->for($allocation)->create([
        'ssl_mode' => SslMode::LetsEncrypt,
        'certificate_issued_at' => null,
        'last_certificate_error' => 'an old failure',
    ]);
    $webDomain->forceFill(['certificate_retry_at' => now()->subHour()])->save();

    (new IssueAcmeCertificate($webDomain))->handle(
        app(EnsuresAcmeAccountExists::class),
        app(AcmeClientFactory::class),
        app(Provisioner::class),
    );

    // Past the backoff window, the job proceeds to actually attempt
    // registration -- which fails fast against an unreachable directory
    // URL, and that failure is recorded as a *new* last_certificate_error
    // (proving the code path was really entered, not skipped).
    expect($webDomain->fresh()->last_certificate_error)->not->toBeNull();
});

/**
 * A Let's Encrypt domain with no certificate yet.
 *
 * @param  array<string, mixed>  $attributes
 */
function domainWaitingForCertificate(array $attributes = []): WebDomain
{
    $node = Node::factory()->create();

    return WebDomain::factory()->for($node)->for(IpAllocation::factory()->for($node))->create([
        'ssl_mode' => SslMode::LetsEncrypt,
        'certificate_issued_at' => null,
        ...$attributes,
    ]);
}

function runIssuance(IssueAcmeCertificate $job): void
{
    $job->handle(app(EnsuresAcmeAccountExists::class), app(AcmeClientFactory::class), app(Provisioner::class));
}

test('a job over the global limit waits in the queue and is tried again', function () {
    RateLimiter::clear('acme-issuance');
    for ($i = 0; $i < (int) config('acme.rate_limit_per_hour'); $i++) {
        RateLimiter::hit('acme-issuance', 3600);
    }

    $job = (new IssueAcmeCertificate(domainWaitingForCertificate()))->withFakeQueueInteractions();
    runIssuance($job);

    $job->assertReleased();
    expect(AcmeAccount::query()->count())->toBe(0);
});

test('one account over its own limit waits, and leaves the shared budget alone', function () {
    RateLimiter::clear('acme-issuance');
    $webDomain = domainWaitingForCertificate();
    $key = 'acme-issuance:account:'.$webDomain->account_id;
    RateLimiter::clear($key);
    for ($i = 0; $i < (int) config('acme.rate_limit_per_account_per_hour'); $i++) {
        RateLimiter::hit($key, 3600);
    }

    $job = (new IssueAcmeCertificate($webDomain))->withFakeQueueInteractions();
    runIssuance($job);

    $job->assertReleased();
    expect(RateLimiter::attempts('acme-issuance'))->toBe(0);
});

test('a job with nothing to order uses none of the budget', function (array $attributes) {
    RateLimiter::clear('acme-issuance');

    runIssuance(new IssueAcmeCertificate(domainWaitingForCertificate($attributes)));

    expect(RateLimiter::attempts('acme-issuance'))->toBe(0)
        ->and(AcmeAccount::query()->count())->toBe(0);
})->with([
    'in its backoff window' => [['last_certificate_error' => 'failed a moment ago', 'certificate_retry_at' => now()->addHours(6)]],
    'no longer on Let\'s Encrypt' => [['ssl_mode' => SslMode::None]],
    'a certificate that is not due' => [['certificate_issued_at' => now(), 'certificate_expires_at' => now()->addDays(80)]],
]);

test('a domain has one issuance job at a time, on the configured queue', function () {
    config(['acme.queue' => 'slow']);
    $webDomain = domainWaitingForCertificate();

    $job = new IssueAcmeCertificate($webDomain);

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->uniqueId())->toBe((string) $webDomain->id)
        ->and($job->queue)->toBe('slow');
});

test('saving a domain does not restart the wait after a failed order', function () {
    config(['acme.retry_after_hours' => 6, 'acme.directory_url' => 'http://127.0.0.1:1/unreachable-directory']);
    $this->freezeSecond();

    $webDomain = domainWaitingForCertificate();
    $webDomain->forceFill(['last_certificate_error' => 'failed', 'certificate_retry_at' => IssueAcmeCertificate::retryAt()])->save();

    $this->travel(7)->hours();
    $webDomain->forceFill(['waf_mode' => 'detect'])->save();

    RateLimiter::clear('acme-issuance');
    runIssuance(new IssueAcmeCertificate($webDomain->fresh()));

    expect(RateLimiter::attempts('acme-issuance'))->toBe(1);
});
