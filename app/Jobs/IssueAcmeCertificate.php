<?php

namespace App\Jobs;

use AcmePhp\Core\AcmeClient;
use AcmePhp\Core\Challenge\Dns\DnsDataExtractor;
use AcmePhp\Core\Challenge\Http\HttpDataExtractor;
use AcmePhp\Core\Exception\Protocol\CertificateRequestFailedException;
use AcmePhp\Core\Exception\Protocol\ChallengeTimedOutException;
use AcmePhp\Core\Protocol\AuthorizationChallenge;
use AcmePhp\Core\Protocol\CertificateOrder;
use AcmePhp\Ssl\Certificate;
use AcmePhp\Ssl\CertificateRequest;
use AcmePhp\Ssl\CertificateResponse;
use AcmePhp\Ssl\DistinguishedName;
use AcmePhp\Ssl\Generator\KeyPairGenerator;
use AcmePhp\Ssl\KeyPair;
use AcmePhp\Ssl\PrivateKey;
use App\Actions\Acme\EnsuresAcmeAccountExists;
use App\Actions\Provisioning\ResolvesDnsCapableNode;
use App\Contracts\Provisioner;
use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Enums\SslMode;
use App\Models\AcmeAccount;
use App\Models\DnsZone;
use App\Models\ProvisioningOperation;
use App\Models\WebDomain;
use App\Services\Acme\AcmeClientFactory;
use App\Services\Provisioning\ProvisioningResult;
use App\Services\Provisioning\RequestDigest;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * The real ACME v2 protocol client (via acmephp/core), run as a queued job
 * because a real challenge/validation round trip is a multi-step,
 * multi-minute process the strictly one-shot node protocol cannot itself
 * wait on (see internal/capability/acme's own package doc comment on the Go
 * side). This job has normal DB access and takes the order one step a run
 * (see $timeout): it never waits inside a worker. The Go tls.acme.v1
 * capability it drives never renders a template, never invokes an external
 * binary, and never health-checks anything -- it only ever writes (or, for a
 * challenge, removes) plain files under its own owned root.
 *
 * The ACME *account* key that signs every request this job makes to the CA
 * never appears anywhere this job touches a queue: it lives only in
 * AcmeAccount::$account_key, encrypted at rest, reconstructed fresh by
 * AcmeClientFactory each time this job runs. A domain's own issued
 * certificate/private key is a different thing entirely -- it must reach the
 * node's disk in cleartext for nginx to terminate TLS, so it travels through
 * a normal ProvisioningOperation payload like any other desired-state field.
 */
class IssueAcmeCertificate implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const string PHASE_ORDER = 'order';

    private const string PHASE_STAGE = 'stage';

    private const string PHASE_STAGING = 'staging';

    private const string PHASE_VALIDATING = 'validating';

    private const string PHASE_FINALIZE = 'finalize';

    private const string PHASE_FINALIZING = 'finalizing';

    private const string PHASE_INSTALLING = 'installing';

    /** Seconds before the next look at an operation the node has not reported yet (its fast lane runs every two). */
    private const int NODE_POLL_SECONDS = 2;

    /** Seconds before the certificate authority is asked again. */
    private const int AUTHORITY_POLL_SECONDS = 3;

    /** Hours a job lives (retryUntil), released and run again, before the queue gives it up. */
    private const int LIFETIME_HOURS = 6;

    /**
     * One run never waits: it does the next step of the order and, when the node or the
     * certificate authority has not answered yet, puts the job back in the queue (release) and
     * looks again a few seconds later. A run is a handful of requests, so it holds its worker for
     * seconds. Where the order stands is kept on the domain (acme_order_state, encrypted).
     */
    public int $timeout = 120;

    /**
     * Every release() counts as an attempt, and an order is released many times, so the limit is
     * a time (retryUntil), not a count. A failed order is retried by the renewal schedule's own
     * backoff (isInBackoffWindow), never by the queue, so one exception or one timeout ends the job.
     */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /**
     * One job a domain at a time: a domain saved twenty times is still one order. The lock is
     * kept across release() and freed when the job ends, or by itself after this many seconds if
     * the job was lost. It outlives the job (LIFETIME_HOURS and one run more): a lock that ran
     * out while the job still waited for the hourly budget let a second job take the same order.
     */
    public int $uniqueFor = self::LIFETIME_HOURS * 3600 + 600;

    private Provisioner $provisioner;

    /**
     * @param  bool  $preferDns01  Explicit opt-in only: DNS-01 is never selected just because a
     *                             matching DnsZone happens to exist. There is deliberately no
     *                             auto-detection heuristic (see WebDomain::resolveDnsZone()'s own
     *                             doc comment for the same "no evidence yet" reasoning).
     */
    public function __construct(
        public WebDomain $webDomain,
        public bool $preferDns01 = false,
    ) {
        // Its own queue when one is configured (acme.queue).
        $this->onQueue(config('acme.queue'));
    }

    public function uniqueId(): string
    {
        return (string) $this->webDomain->getKey();
    }

    /**
     * A job that waits for room in the hourly budget is released for up to an hour at a time;
     * after this it gives up and failed() ends the order.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(self::LIFETIME_HOURS);
    }

    public function handle(EnsuresAcmeAccountExists $ensuresAcmeAccountExists, AcmeClientFactory $clientFactory, Provisioner $provisioner): void
    {
        // Two runs never move one order at once, even when a second job for the domain exists
        // (the unique lock lost, or a job dispatched by hand): the other run waits its turn and
        // then reads where the order stands.
        $runLock = Cache::lock('acme-order-run:'.$this->webDomain->getKey(), $this->timeout + 30);

        if (! $runLock->get()) {
            $this->release(self::NODE_POLL_SECONDS);

            return;
        }

        try {
            $this->runStep($ensuresAcmeAccountExists, $clientFactory, $provisioner);
        } finally {
            $runLock->release();
        }
    }

    private function runStep(EnsuresAcmeAccountExists $ensuresAcmeAccountExists, AcmeClientFactory $clientFactory, Provisioner $provisioner): void
    {
        $this->provisioner = $provisioner;

        $webDomain = $this->webDomain->fresh();
        if ($webDomain === null) {
            return;
        }

        $state = $webDomain->acme_order_state;

        // Renamed while an order was under way: that order and its certificate are for the old
        // name, so they end here and the new name gets an order of its own below. Orders placed
        // before the name was kept in the state are taken to be for the current name.
        if ($state !== null && ($state['domain'] ?? $webDomain->domain) !== $webDomain->domain) {
            $this->endOrder($webDomain, $state);
            $webDomain->refresh();
            $state = null;
        }

        if ($webDomain->ssl_mode !== SslMode::LetsEncrypt) {
            // Switched away from Let's Encrypt while an order was under way: the order is dropped.
            if ($state !== null) {
                $this->endOrder($webDomain, $state);
            }

            return;
        }

        if ($state === null) {
            // Everything that costs nothing first, so a job that has no order to place never uses
            // up the hourly budget every other domain shares.
            if ($this->isInBackoffWindow($webDomain) || $this->hasFreshCertificate($webDomain)) {
                return;
            }

            // Out of budget: wait for it, in the queue, and try again. Nothing is recorded on the
            // domain, the order is only late.
            $wait = $this->secondsUntilWithinRateLimits($webDomain);

            if ($wait > 0) {
                $this->release($wait);

                return;
            }

            $state = ['phase' => self::PHASE_ORDER];
        }

        try {
            // Account setup lives inside this same try block: a registration failure (network
            // error, CA rejection) must be recorded as last_certificate_error and left for the
            // next scheduled attempt like any other failure, never left to fail the job outright.
            $account = $ensuresAcmeAccountExists->handle();
            $client = $clientFactory->forAccount($account);

            do {
                $wait = $this->advance($webDomain, $state, $client, $account);

                if ($state === null) {
                    return;
                }

                $webDomain->forceFill(['acme_order_state' => $state])->save();
            } while ($wait === 0);

            $this->release($wait);
        } catch (Throwable $e) {
            $webDomain->forceFill([
                'last_certificate_error' => Str::limit($e->getMessage(), 500, ''),
                'certificate_retry_at' => self::retryAt(),
            ])->save();

            report($e);

            $this->endOrder($webDomain, $state);
        }
    }

    /**
     * The queue gave the job up (killed at its timeout, or past retryUntil): the order ends here,
     * with its challenge removed, and the renewal schedule places a new one later.
     */
    public function failed(?Throwable $exception): void
    {
        $webDomain = $this->webDomain->fresh();
        $state = $webDomain?->acme_order_state;

        if ($webDomain === null || $state === null) {
            return;
        }

        $this->provisioner = app(Provisioner::class);

        $webDomain->forceFill([
            'last_certificate_error' => Str::limit('The certificate order was given up: '.($exception?->getMessage() ?? 'the job failed'), 500, ''),
            'certificate_retry_at' => self::retryAt(),
        ])->save();

        $this->endOrder($webDomain, $state);
    }

    /**
     * Does the next step of the order and says how long to wait before the one after it: 0 to go
     * on at once, otherwise the seconds to stay in the queue. Sets $state to null when the
     * certificate is installed and the order is over.
     *
     * @param  array<string, mixed>|null  $state
     */
    private function advance(WebDomain $webDomain, ?array &$state, AcmeClient $client, AcmeAccount $account): int
    {
        switch ($state['phase']) {
            case self::PHASE_ORDER:
                $dnsZone = $this->preferDns01 ? $webDomain->resolveDnsZone() : null;

                $order = $client->requestOrder([$webDomain->domain]);
                $challenge = $this->selectChallenge($order->getAuthorizationChallenges($webDomain->domain), $dnsZone !== null);

                // Deliberately this one order from here to finalizeOrder(), never the
                // requestAuthorization()/requestCertificate() convenience pair: that pair makes a
                // second order, which does not inherit this one's validated authorization
                // (confirmed against a real Pebble instance).
                // Saved (as staged) before the node is asked to stage the challenge: a run that
                // stopped in between would otherwise leave a challenge on the node that no state
                // names, and that nothing removes. Removing one that never landed is harmless.
                $state = [
                    'phase' => self::PHASE_STAGE,
                    'domain' => $webDomain->domain,
                    'order' => $order->getOrderEndpoint(),
                    'challenge' => $challenge->toArray(),
                    'dns_zone_id' => $dnsZone?->getKey(),
                    'authority' => (string) parse_url($account->directory_url, PHP_URL_HOST),
                    'staged' => true,
                ];

                return 0;

            case self::PHASE_STAGE:
                $challenge = AuthorizationChallenge::fromArray($state['challenge']);
                $dnsZone = $state['dns_zone_id'] !== null ? DnsZone::query()->whereKey((int) $state['dns_zone_id'])->firstOrFail() : null;

                $state['operation_id'] = $dnsZone !== null
                    ? $this->stageDns01($dnsZone, $challenge)
                    : $this->stageHttp01($webDomain, $challenge);
                $state['phase'] = self::PHASE_STAGING;
                $state['wait_until'] = $this->secondsFromNow('acme.operation_timeout', 60);

                return 0;

            case self::PHASE_STAGING:
                $result = $this->operationResult($state);

                if ($result === null) {
                    return self::NODE_POLL_SECONDS;
                }

                if (! $this->isSuccessResult($result)) {
                    throw new \RuntimeException(($state['dns_zone_id'] !== null ? 'Failed to stage the DNS-01 ephemeral TXT record: ' : 'Failed to stage the HTTP-01 challenge via tls.acme.v1: ').$this->describeErrors($result));
                }

                try {
                    // With no time to wait this asks the authority to validate and looks once.
                    $client->challengeAuthorization(AuthorizationChallenge::fromArray($state['challenge']), 0);
                } catch (ChallengeTimedOutException) {
                    $state['phase'] = self::PHASE_VALIDATING;
                    $state['wait_until'] = $this->secondsFromNow('acme.challenge_timeout', 90);

                    return self::AUTHORITY_POLL_SECONDS;
                }

                $state['phase'] = self::PHASE_FINALIZE;

                return 0;

            case self::PHASE_VALIDATING:
                $challenge = AuthorizationChallenge::fromArray($state['challenge']);
                $status = $client->reloadAuthorization($challenge)->getStatus();

                if (in_array($status, ['pending', 'processing'], true)) {
                    if (now()->getTimestamp() > $state['wait_until']) {
                        throw new \RuntimeException('The certificate authority did not validate the challenge within '.config('acme.challenge_timeout', 90).' seconds.');
                    }

                    return self::AUTHORITY_POLL_SECONDS;
                }

                if ($status !== 'valid') {
                    // Asked this way the library throws with the authority's own reason.
                    $client->challengeAuthorization($challenge, 0);

                    throw new \RuntimeException("The certificate authority refused the challenge (status {$status}).");
                }

                $state['phase'] = self::PHASE_FINALIZE;

                return 0;

            case self::PHASE_FINALIZE:
                // The key is stored before the request that names it is sent: a run that died
                // after sending would otherwise meet a certificate for a key it no longer has.
                $state['private_key'] = (new KeyPairGenerator)->generateKeyPair()->getPrivateKey()->getPEM();
                $state['phase'] = self::PHASE_FINALIZING;
                $state['wait_until'] = $this->secondsFromNow('acme.order_timeout', 90);

                return 0;

            case self::PHASE_FINALIZING:
                $order = new CertificateOrder([], $state['order']);
                $status = $client->reloadOrder($order)->getStatus();

                if ($status === 'invalid') {
                    throw new \RuntimeException('The certificate authority refused the order.');
                }

                // "processing" means the request was sent and the certificate is being made;
                // sending it again would be refused. Any other status: send it, or collect.
                if ($status !== 'processing') {
                    $privateKey = new PrivateKey($state['private_key']);
                    $csr = new CertificateRequest(new DistinguishedName($webDomain->domain), new KeyPair($privateKey->getPublicKey(), $privateKey));

                    try {
                        $response = $client->finalizeOrder($order, $csr, 0);
                    } catch (CertificateRequestFailedException) {
                        $response = null;
                    }

                    if ($response !== null) {
                        // The certificate must be for the key the node gets with it. They differ
                        // only if another run finalized this order with a key of its own.
                        if (! openssl_x509_check_private_key($response->getCertificate()->getPEM(), $state['private_key'])) {
                            throw new \RuntimeException('The issued certificate does not match the key this order made; it was not installed.');
                        }

                        $state['operation_id'] = $this->installCertificate($webDomain, $response);
                        $state['expires_at'] = $this->certificateExpiry($response->getCertificate())->getTimestamp();
                        $state['phase'] = self::PHASE_INSTALLING;
                        // The node may apply the install until the operation's own deadline, and
                        // past it the operation is failed; waiting less would record a failure for
                        // a certificate the node then installs.
                        $deadline = ProvisioningOperation::query()->whereKey($state['operation_id'])->firstOrFail()->deadline;
                        $state['wait_until'] = $deadline !== null ? $deadline->getTimestamp() : $this->secondsFromNow('acme.operation_timeout', 60);
                        unset($state['private_key']);

                        return 0;
                    }
                }

                if (now()->getTimestamp() > $state['wait_until']) {
                    throw new \RuntimeException('The certificate authority did not issue the certificate within '.config('acme.order_timeout', 90).' seconds.');
                }

                return self::AUTHORITY_POLL_SECONDS;

            case self::PHASE_INSTALLING:
                $result = $this->operationResult($state);

                if ($result === null) {
                    return self::NODE_POLL_SECONDS;
                }

                if (! $this->isSuccessResult($result)) {
                    throw new \RuntimeException('Failed to install the issued certificate via tls.acme.v1: '.$this->describeErrors($result));
                }

                $webDomain->forceFill([
                    'certificate_authority' => $state['authority'],
                    'certificate_issued_at' => now(),
                    'certificate_expires_at' => Carbon::createFromTimestamp($state['expires_at']),
                    'last_certificate_error' => null,
                    'certificate_retry_at' => null,
                ])->save();

                // Deliberately its own try/catch, never allowed to reach handle()'s catch: the
                // certificate is already issued and installed by this point. Telling the web
                // server is its own retried job (see UpdateWebCapabilityCertificate), which
                // records an "issued, but not served" error if it never succeeds; the same error
                // is recorded here if it can't even be dispatched.
                try {
                    UpdateWebCapabilityCertificate::dispatch($webDomain);
                } catch (Throwable $webCapabilityDispatchError) {
                    $webDomain->forceFill([
                        'last_certificate_error' => Str::limit(UpdateWebCapabilityCertificate::ERROR_PREFIX.$webCapabilityDispatchError->getMessage(), 500, ''),
                        'certificate_retry_at' => self::retryAt(),
                    ])->save();

                    report($webCapabilityDispatchError);
                }

                $this->endOrder($webDomain, $state);
                $state = null;

                return 0;
        }

        throw new \RuntimeException('The certificate order is in a state this version does not know.');
    }

    /**
     * Ends an order, finished or failed: asks the node to remove the challenge (the file, or the
     * TXT record by sending the zone as dns_records holds it) and forgets where the order stood.
     * The removal is not waited for, and its failure never escapes: the order's own outcome is
     * already recorded.
     *
     * @param  array<string, mixed>|null  $state
     */
    private function endOrder(WebDomain $webDomain, ?array $state): void
    {
        try {
            if ($state['staged'] ?? false) {
                $dnsZone = ($state['dns_zone_id'] ?? null) !== null ? DnsZone::query()->whereKey((int) $state['dns_zone_id'])->first() : null;

                if ($dnsZone !== null) {
                    $this->startOperation($dnsZone, app(ResolvesDnsCapableNode::class)->resolveFor($dnsZone->node), ProvisioningVerb::Update, $dnsZone->toProvisioningPayload(), $dnsZone->desired_state_version);
                } elseif (($state['dns_zone_id'] ?? null) === null) {
                    $challenge = AuthorizationChallenge::fromArray($state['challenge']);

                    $this->startOperation($webDomain, 'tls.acme.v1', ProvisioningVerb::Delete, [
                        'kind' => 'http01_challenge',
                        'token' => $challenge->getToken(),
                        'key_authorization' => (new HttpDataExtractor)->getCheckContent($challenge),
                    ], $webDomain->desired_state_version);
                }
            }
        } catch (Throwable $cleanupError) {
            report($cleanupError);
        }

        $webDomain->forceFill(['acme_order_state' => null])->save();
    }

    private function secondsFromNow(string $configKey, int $default): int
    {
        return now()->addSeconds((int) config($configKey, $default))->getTimestamp();
    }

    /**
     * The ADR's "per-account and per-node rate limits": issuance attempts an hour for one account
     * (so one customer cannot use up everyone's) and across every domain. Counts this attempt
     * against both and returns 0, or returns the seconds until the fuller of the two has room.
     */
    private function secondsUntilWithinRateLimits(WebDomain $webDomain): int
    {
        $limits = [
            'acme-issuance:account:'.$webDomain->account_id => (int) config('acme.rate_limit_per_account_per_hour', 5),
            'acme-issuance' => (int) config('acme.rate_limit_per_hour', 20),
        ];

        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(60, RateLimiter::availableIn($key));
            }
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, 3600);
        }

        return 0;
    }

    /**
     * A certificate that is not yet inside the renewal window. A second job for a domain that
     * just got its certificate (a save while the first was running) has nothing to do.
     */
    private function hasFreshCertificate(WebDomain $webDomain): bool
    {
        return $webDomain->certificate_issued_at !== null
            && $webDomain->last_certificate_error === null
            && $webDomain->certificate_expires_at !== null
            && $webDomain->certificate_expires_at->gt(now()->addDays((int) config('acme.renew_within_days', 30)));
    }

    /**
     * Bounds retries for a single domain: a domain whose most recent issuance attempt failed is
     * left alone until its certificate_retry_at, set retry_after_hours after the failure. Not
     * updated_at, which any other save of the domain moves.
     */
    private function isInBackoffWindow(WebDomain $webDomain): bool
    {
        return $webDomain->last_certificate_error !== null
            && $webDomain->certificate_retry_at !== null
            && $webDomain->certificate_retry_at->isFuture();
    }

    /**
     * When a domain whose order just failed may be tried again.
     */
    public static function retryAt(): CarbonInterface
    {
        return now()->addHours((int) config('acme.retry_after_hours', 6));
    }

    /**
     * @param  AuthorizationChallenge[]  $challenges
     */
    private function selectChallenge(array $challenges, bool $useDns01): AuthorizationChallenge
    {
        $wanted = $useDns01 ? 'dns-01' : 'http-01';

        foreach ($challenges as $challenge) {
            if ($challenge->getType() === $wanted) {
                return $challenge;
            }
        }

        throw new \RuntimeException("The Certificate Authority did not offer a {$wanted} challenge for this authorization.");
    }

    /**
     * Stages an HTTP-01 challenge: a tls.acme.v1 `create` operation on the domain's own node.
     * Returns the operation to wait for.
     */
    private function stageHttp01(WebDomain $webDomain, AuthorizationChallenge $challenge): int
    {
        return $this->startOperation($webDomain, 'tls.acme.v1', ProvisioningVerb::Create, [
            'kind' => 'http01_challenge',
            'token' => $challenge->getToken(),
            'key_authorization' => (new HttpDataExtractor)->getCheckContent($challenge),
        ], $webDomain->desired_state_version);
    }

    /**
     * Stages a DNS-01 challenge. The `_acme-challenge` TXT value is ephemeral, system-owned
     * metadata: it never becomes a persisted DnsRecord row a tenant could see or edit. The zone's
     * own toProvisioningPayload() is sent with the challenge record added; endOrder() sends the
     * zone again without it, as dns_records itself holds it. Returns the operation to wait for.
     */
    private function stageDns01(DnsZone $dnsZone, AuthorizationChallenge $challenge): int
    {
        $payload = $dnsZone->toProvisioningPayload();
        $payload['records'][] = [
            'name' => '_acme-challenge',
            'type' => 'TXT',
            'priority' => null,
            'value' => (new DnsDataExtractor)->getRecordValue($challenge),
            'suspended' => false,
        ];

        return $this->startOperation($dnsZone, app(ResolvesDnsCapableNode::class)->resolveFor($dnsZone->node), ProvisioningVerb::Update, $payload, $dnsZone->desired_state_version);
    }

    /**
     * Sends the issued certificate and its key to the node. Returns the operation to wait for.
     */
    private function installCertificate(WebDomain $webDomain, CertificateResponse $response): int
    {
        $certificate = $response->getCertificate();

        $fullChainPem = $certificate->getPEM();
        foreach ($certificate->getIssuerChain() as $issuer) {
            $fullChainPem .= $issuer->getPEM();
        }

        return $this->startOperation($webDomain, 'tls.acme.v1', ProvisioningVerb::Update, [
            'kind' => 'certificate',
            'domain' => $webDomain->domain,
            'full_chain_pem' => $fullChainPem,
            'private_key_pem' => $response->getCertificateRequest()->getKeyPair()->getPrivateKey()->getPEM(),
        ], $webDomain->desired_state_version);
    }

    private function certificateExpiry(Certificate $certificate): Carbon
    {
        $parsed = openssl_x509_parse($certificate->getPEM());

        if ($parsed === false || ! isset($parsed['validTo_time_t'])) {
            throw new \RuntimeException('Failed to parse the issued certificate to determine its expiry.');
        }

        return Carbon::createFromTimestamp($parsed['validTo_time_t']);
    }

    /**
     * Records one operation this job needs on a node, committed with its node and Dispatched, and
     * returns its id. A provisioner that answers at once (the fake one) has its result saved
     * here; the real one never does: the node takes the operation through its fast lane
     * (ProvisioningOperation::FAST_LANE, every two seconds) and reports back over
     * agent/v1/operation-results, which operationResult() reads on a later run.
     *
     * @param  array<string, mixed>  $payload
     */
    private function startOperation(Model $provisionable, string $capability, ProvisioningVerb $operation, array $payload, int $desiredStateVersion): int
    {
        $row = DB::transaction(function () use ($provisionable, $capability, $operation, $payload, $desiredStateVersion): ProvisioningOperation {
            $resourceId = $provisionable->uuid; // @phpstan-ignore property.notFound

            $row = ProvisioningOperation::create([
                'provisionable_type' => $provisionable->getMorphClass(),
                'provisionable_id' => $provisionable->getKey(),
                'node_id' => $provisionable->getAttribute('node_id'),
                'resource_id' => $resourceId,
                'capability' => $capability,
                'operation' => $operation,
                'status' => ProvisioningStatus::Pending,
                'desired_state_version' => $desiredStateVersion,
                'payload' => $payload,
                'correlation_id' => (string) Str::uuid(),
                'idempotency_key' => (string) Str::uuid(),
                'issued_at' => now(),
                'request_digest' => RequestDigest::for($capability, $operation->value, $resourceId, $desiredStateVersion, $payload),
            ]);

            $row->forceFill([
                'status' => ProvisioningStatus::Dispatched,
                'dispatched_at' => now(),
                'attempts' => 1,
                'deadline' => now()->addMinutes((int) config('provisioning.dispatch_deadline_minutes', 5)),
            ])->save();

            return $row;
        });

        $result = $this->provisioner->apply($row);

        if ($result !== null) {
            $row->forceFill([
                'status' => $result->status,
                'observed_state_version' => $result->observedStateVersion,
                'observed_state_digest' => $result->observedStateDigest,
                'generation_id' => $result->generationId,
                'errors' => $result->errors,
                'completed_at' => $result->completedAt,
            ])->save();
        }

        return (int) $row->getKey();
    }

    /**
     * The result of the operation the order waits on, or null while the node has not reported it.
     * Past the order's own wait (acme.operation_timeout) that is an error.
     *
     * @param  array<string, mixed>  $state
     */
    private function operationResult(array $state): ?ProvisioningResult
    {
        $row = ProvisioningOperation::query()->whereKey((int) $state['operation_id'])->firstOrFail();

        if (in_array($row->status, [ProvisioningStatus::Pending, ProvisioningStatus::Dispatched], true)) {
            if (now()->getTimestamp() > $state['wait_until']) {
                $waited = $state['phase'] === self::PHASE_INSTALLING ? 'by its deadline' : 'within '.config('acme.operation_timeout', 60).' seconds';

                throw new \RuntimeException("The node did not apply the {$row->capability} {$row->operation->value} {$waited}.");
            }

            return null;
        }

        return new ProvisioningResult(
            $row->status,
            $row->observed_state_version,
            $row->observed_state_digest,
            $row->generation_id,
            $row->errors ?? [],
            $row->completed_at ?? now(),
        );
    }

    private function isSuccessResult(ProvisioningResult $result): bool
    {
        return in_array($result->status, [ProvisioningStatus::Applied, ProvisioningStatus::AlreadyApplied], true);
    }

    private function describeErrors(ProvisioningResult $result): string
    {
        if ($result->errors === []) {
            return "status={$result->status->value}";
        }

        return implode('; ', array_map(fn (array $e): string => $e['code'].': '.$e['message'], $result->errors));
    }
}
